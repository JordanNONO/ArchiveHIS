<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Trois espaces (HisDocs, Perstidoc, AG Doc) dans UNE seule base de données.
 *
 * Chaque donnée porte l'espace auquel elle appartient ; le serveur ne montre
 * que celles de l'espace choisi à la connexion (voir App\Support\Espaces et le
 * trait AppartientAEspace).
 *
 * Tout ce qui existe aujourd'hui est rattaché à HisDocs (id 1) : rien n'est
 * supprimé ni déplacé. Les comptes des Super Administrateurs n'ont PAS
 * d'espace (NULL) : ils sont valables pour les trois et choisissent à la
 * connexion.
 *
 * Les rôles, permissions et services métier restent communs : ce sont des
 * définitions, pas des données.
 *
 * Les valeurs uniques (clé de compteur, numéro de ligne, mois de fluctuation…)
 * deviennent uniques PAR ESPACE.
 */
return new class extends Migration
{
    /** Tables dont chaque ligne appartient à un espace. */
    private const TABLES = [
        'document_archives', 'categorie_documents', 'type_documents', 'bureaux',
        'appels_telephoniques', 'cheques', 'courrier_compteurs',
        'telephonie_appareils', 'telephonie_lignes', 'telephonie_detentions', 'telephonie_incidents', 'telephonie_remises',
        'fluctuations_rh', 'fluctuations_rh_mois', 'formations', 'pai_dossiers',
        'annonces_paie', 'contacts_salaries_paie', 'envois_bulletins_paie',
        'parametres_application', 'conversations', 'folder_exports', 'suivis_delais', 'affectations', 'etapes_workflow',
        // Dépendances des données ci-dessus : cloisonnées aussi, pour qu'aucun total ne mélange les espaces.
        'historique_statuts', 'consultations', 'shares', 'document_versions', 'document_pieces_jointes', 'relances_traitement', 'messages', 'pai_objectifs', 'favorites',
    ];

    /** Comptes et fiches : l'espace peut rester vide (Super Administrateur, valable partout). */
    private const TABLES_AVEC_COMPTES_GLOBAUX = ['utilisateurs', 'personnels'];

    /** [table, colonne unique actuelle] → devient unique avec l'espace. */
    private const UNICITES = [
        ['courrier_compteurs', 'cle'],
        ['parametres_application', 'cle'],
        ['telephonie_lignes', 'numero'],
        ['telephonie_appareils', 'imei'],
        ['contacts_salaries_paie', 'cle'],
        ['fluctuations_rh_mois', 'mois'],
        ['pai_dossiers', 'hissap_client_id'],
        ['categorie_documents', 'code'],
    ];

    public function up(): void
    {
        Schema::create('espaces', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('nom', 80);
            $table->string('sous_titre', 120)->nullable();
            $table->string('sigle', 6);
            $table->string('couleur', 9)->default('#1B365D');
            $table->boolean('actif')->default(true);
            $table->timestamps();
        });
        DB::table('espaces')->insert([
            ['id' => 1, 'code' => 'his', 'nom' => 'HisDocs', 'sous_titre' => 'Hetep Iaout Services', 'sigle' => 'HIS', 'couleur' => '#2B7BC4', 'actif' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'code' => 'perstidoc', 'nom' => 'Perstidoc', 'sous_titre' => 'Espace Perstidoc', 'sigle' => 'PER', 'couleur' => '#1F8A77', 'actif' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'code' => 'agdoc', 'nom' => 'AG Doc', 'sous_titre' => 'Espace AG Doc', 'sigle' => 'AG', 'couleur' => '#C47F1E', 'actif' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        foreach (array_merge(self::TABLES, self::TABLES_AVEC_COMPTES_GLOBAUX) as $nom) {
            if (!Schema::hasTable($nom) || Schema::hasColumn($nom, 'espace_id')) {
                continue;
            }
            Schema::table($nom, function (Blueprint $table) {
                $table->unsignedBigInteger('espace_id')->nullable()->index();
            });
        }

        // Tout l'existant appartient à HisDocs.
        foreach (self::TABLES as $nom) {
            if (Schema::hasTable($nom)) {
                DB::table($nom)->whereNull('espace_id')->update(['espace_id' => 1]);
            }
        }
        $superAdmins = DB::table('role_user')
            ->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->where('roles.nom', 'Super Administrateur')
            ->pluck('role_user.utilisateur_id')->all();
        DB::table('utilisateurs')->whereNotIn('id', $superAdmins ?: [0])->update(['espace_id' => 1]);
        DB::table('personnels')
            ->where(fn ($q) => $q->whereNotIn('utilisateur_id', $superAdmins ?: [0])->orWhereNull('utilisateur_id'))
            ->update(['espace_id' => 1]);

        // Les valeurs uniques deviennent uniques par espace.
        foreach (self::UNICITES as [$nom, $colonne]) {
            if (!Schema::hasTable($nom) || !Schema::hasColumn($nom, $colonne)) {
                continue;
            }
            foreach (Schema::getIndexes($nom) as $index) {
                if (!empty($index['unique']) && empty($index['primary']) && $index['columns'] === [$colonne]) {
                    Schema::table($nom, fn (Blueprint $table) => $table->dropUnique($index['name']));
                }
            }
            Schema::table($nom, fn (Blueprint $table) => $table->unique(['espace_id', $colonne], "{$nom}_espace_{$colonne}_unique"));
        }
    }

    public function down(): void
    {
        foreach (self::UNICITES as [$nom, $colonne]) {
            if (Schema::hasTable($nom)) {
                Schema::table($nom, fn (Blueprint $table) => $table->dropUnique("{$nom}_espace_{$colonne}_unique"));
                Schema::table($nom, fn (Blueprint $table) => $table->unique($colonne));
            }
        }
        foreach (array_merge(self::TABLES, self::TABLES_AVEC_COMPTES_GLOBAUX) as $nom) {
            if (Schema::hasTable($nom) && Schema::hasColumn($nom, 'espace_id')) {
                Schema::table($nom, fn (Blueprint $table) => $table->dropColumn('espace_id'));
            }
        }
        Schema::dropIfExists('espaces');
    }
};
