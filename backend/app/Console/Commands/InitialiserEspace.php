<?php

namespace App\Console\Commands;

use App\Support\Espaces;
use Database\Seeders\CategorieDocumentSeeder;
use Database\Seeders\EtapeWorkflowSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ServiceMetierSeeder;
use Database\Seeders\TypeDocumentSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prépare la base (vide) d'un nouvel espace : structure, données de départ
 * (rôles, permissions, catégories, types, étapes), puis recopie des comptes des
 * Super Administrateurs de HisDocs — même e-mail, même mot de passe — pour qu'ils
 * administrent aussi cet espace et puissent passer de l'un à l'autre.
 * Sans danger si relancée : un compte déjà présent n'est pas recréé.
 */
class InitialiserEspace extends Command
{
    protected $signature = 'espaces:initialiser {code : perstidoc ou agdoc}';

    protected $description = "Prépare la base d'un nouvel espace (migrations, données de départ, Super Administrateurs)";

    public function handle(): int
    {
        $code = (string) $this->argument('code');
        $espace = collect(Espaces::tous())->firstWhere('code', $code);
        if (!$espace || $espace['id'] === Espaces::HIS) {
            $this->error("Espace « {$code} » inconnu ou non configuré (ESPACE_*_DB du .env). Disponibles : "
                . collect(Espaces::tous())->where('id', '!=', Espaces::HIS)->pluck('code')->implode(', '));

            return self::FAILURE;
        }

        // Les comptes sont lus dans HisDocs avant de basculer.
        $comptes = Espaces::dans(Espaces::HIS, function () {
            $ids = DB::table('role_user')
                ->join('roles', 'roles.id', '=', 'role_user.role_id')
                ->where('roles.nom', 'Super Administrateur')
                ->pluck('role_user.utilisateur_id');

            return DB::table('utilisateurs')->whereIn('id', $ids)->get()->map(fn ($u) => [
                'utilisateur' => (array) $u,
                'personnels' => DB::table('personnels')->where('utilisateur_id', $u->id)->get()->map(fn ($p) => (array) $p)->all(),
                'roles' => DB::table('role_user')->join('roles', 'roles.id', '=', 'role_user.role_id')
                    ->where('role_user.utilisateur_id', $u->id)->pluck('roles.nom')->all(),
            ])->all();
        });

        Espaces::activerParId($espace['id']);
        try {
            $this->info("Structure de la base {$espace['database']}…");
            if (Artisan::call('migrate', ['--force' => true], $this->output) !== 0) {
                return self::FAILURE;
            }

            if (!DB::table('roles')->exists()) {
                $this->info('Données de départ…');
                foreach ([PermissionSeeder::class, ServiceMetierSeeder::class, CategorieDocumentSeeder::class,
                    TypeDocumentSeeder::class, EtapeWorkflowSeeder::class, RoleSeeder::class] as $seeder) {
                    app($seeder)->setContainer(app())->run();
                }
            }

            foreach ($comptes as $c) {
                $u = $c['utilisateur'];
                if (DB::table('utilisateurs')->where('mail', $u['mail'])->exists()) {
                    $this->line("Déjà présent : {$u['mail']}");
                    continue;
                }
                DB::table('utilisateurs')->insert($this->colonnesDe('utilisateurs', $u));
                foreach ($c['personnels'] as $p) {
                    // Les bureaux sont propres à chaque espace : le compte démarre sans bureau.
                    DB::table('personnels')->insert($this->colonnesDe('personnels', array_merge($p, ['bureau_id' => null])));
                }
                foreach ($c['roles'] as $nomRole) {
                    $roleId = DB::table('roles')->where('nom', $nomRole)->value('id');
                    if ($roleId) {
                        DB::table('role_user')->insert(['utilisateur_id' => $u['id'], 'role_id' => $roleId]);
                    }
                }
                $this->info("Super Administrateur copié : {$u['mail']}");
            }
        } finally {
            Espaces::reinitialiser();
        }

        $this->info("Espace {$espace['nom']} prêt.");

        return self::SUCCESS;
    }

    /** Ne garde que les colonnes qui existent dans la base cible (la base d'origine peut en avoir d'anciennes en trop). */
    private function colonnesDe(string $table, array $ligne): array
    {
        return array_intersect_key($ligne, array_flip(Schema::getColumnListing($table)));
    }
}
