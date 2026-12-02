<?php

namespace App\Console\Commands;

use App\Support\Espaces;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

/**
 * Applique les migrations à la base de CHAQUE espace (HisDocs, puis Perstidoc et
 * AG Doc quand leur base est renseignée). À lancer à chaque déploiement à la
 * place de « php artisan migrate » seul.
 */
class MigrerEspaces extends Command
{
    protected $signature = 'espaces:migrer';

    protected $description = "Applique les migrations à la base de chaque espace";

    public function handle(): int
    {
        $echec = false;
        Espaces::pourChacun(function (int $id) use (&$echec) {
            $code = Espaces::code();
            $this->info("Migrations — espace {$code}");
            if (Artisan::call('migrate', ['--force' => true], $this->output) !== 0) {
                $echec = true;
            }
        });

        return $echec ? self::FAILURE : self::SUCCESS;
    }
}
