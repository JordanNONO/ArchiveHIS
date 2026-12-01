<?php

use App\Services\SalariesPaie;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La clé d'un nom (TelephonieAlertes::cleNom, utilisée par SalariesPaie::cle)
 * retirait les accents avec iconv(//TRANSLIT), dont le résultat dépend de la
 * plateforme : un nom accentué pouvait être coupé en deux mots. Elle est
 * maintenant identique partout (voir cleNom) — mais deux tables gardent des
 * clés calculées avec l'ANCIENNE version :
 *
 *  - contacts_salaries_paie : l'adresse e-mail saisie à la main pour un
 *    salarié sans compte ;
 *  - envois_bulletins_paie.salarie_cle : le suivi « déjà envoyé » d'un
 *    salarié sans compte.
 *
 * Sans cette reprise, un salarié au nom accentué perdrait son adresse saisie
 * et repasserait « à envoyer » pour des mois déjà envoyés. Le nom est gardé à
 * côté de chaque clé, on la recalcule donc simplement à partir de lui. Sans
 * effet sur un nom sans accent (sa clé ne change pas).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('contacts_salaries_paie')) {
            foreach (DB::table('contacts_salaries_paie')->orderBy('id')->get(['id', 'cle', 'nom']) as $contact) {
                $cle = SalariesPaie::cle($contact->nom);
                if ($cle === '' || $cle === $contact->cle) {
                    continue;
                }
                // La nouvelle clé est déjà prise par une autre ligne : on ne
                // fusionne pas deux adresses, on laisse celle-ci telle quelle.
                $prise = DB::table('contacts_salaries_paie')->where('cle', $cle)->where('id', '!=', $contact->id)->exists();
                if (!$prise) {
                    DB::table('contacts_salaries_paie')->where('id', $contact->id)->update(['cle' => $cle]);
                }
            }
        }

        if (Schema::hasTable('envois_bulletins_paie') && Schema::hasColumn('envois_bulletins_paie', 'salarie_cle')) {
            DB::table('envois_bulletins_paie')
                ->whereNotNull('salarie_nom')
                ->orderBy('id')
                ->select('id', 'salarie_cle', 'salarie_nom')
                ->chunkById(500, function ($envois) {
                    foreach ($envois as $envoi) {
                        $cle = SalariesPaie::cle($envoi->salarie_nom);
                        if ($cle !== '' && $cle !== $envoi->salarie_cle) {
                            DB::table('envois_bulletins_paie')->where('id', $envoi->id)->update(['salarie_cle' => $cle]);
                        }
                    }
                });
        }
    }

    public function down(): void
    {
        // Rien à défaire : l'ancienne clé dépendait de la plateforme.
    }
};
