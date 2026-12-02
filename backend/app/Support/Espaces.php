<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * L'espace actif de la requête (HisDocs, Perstidoc ou AG Doc). Chaque espace a
 * SA PROPRE base de données : activer un espace branche la connexion de
 * l'application sur la base de cet espace (voir config/espaces.php). Tout le
 * reste du code — modèles, requêtes, migrations — travaille alors dans cette
 * base, sans rien savoir des autres.
 *
 * Quand rien n'a été choisi — commande artisan, test — c'est HisDocs, la base
 * d'origine : le comportement d'avant les espaces.
 *
 * Ce qui reste commun, dans la base d'origine (connexion « central ») : la file
 * d'attente des tâches, ses échecs et le cache, pour qu'un seul « worker » serve
 * les trois espaces.
 */
class Espaces
{
    public const HIS = 1;

    private static ?int $courant = null;

    /** La base d'origine (HisDocs), retenue avant toute bascule. */
    private static ?string $origine = null;

    public static function courant(): int
    {
        return self::$courant ?? self::HIS;
    }

    public static function code(): string
    {
        return self::tous()[self::courant()]['code'] ?? 'his';
    }

    public static function activerParId(?int $id): void
    {
        self::$courant = ($id && isset(self::tous()[$id])) ? $id : null;
        self::brancher();
    }

    /** Un code inconnu ou absent laisse HisDocs : le comportement d'avant. */
    public static function activerParCode(?string $code): void
    {
        self::$courant = null;
        foreach (self::tous() as $id => $espace) {
            if ($espace['code'] === $code) {
                self::$courant = $id;
                break;
            }
        }
        self::brancher();
    }

    public static function reinitialiser(): void
    {
        self::$courant = null;
        self::brancher();
    }

    /** Exécute $f dans l'espace donné, puis revient à l'espace d'avant. */
    public static function dans(int $id, \Closure $f)
    {
        $avant = self::$courant;
        self::activerParId($id);
        try {
            return $f();
        } finally {
            self::$courant = $avant;
            self::brancher();
        }
    }

    /** Exécute $f une fois par espace (tâches planifiées, migrations, nettoyages). */
    public static function pourChacun(\Closure $f): void
    {
        foreach (array_keys(self::tous()) as $id) {
            self::dans($id, fn () => $f($id));
        }
    }

    /**
     * Ajoute l'espace à une adresse envoyée hors de l'application (e-mail,
     * notification, partage externe, retour d'OnlyOffice) pour qu'elle ouvre le
     * BON espace. HisDocs garde ses adresses inchangées.
     */
    public static function lien(string $url): string
    {
        if (self::courant() === self::HIS) {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . 'espace=' . self::code();
    }

    /**
     * Les espaces disponibles : HisDocs toujours, les autres une fois leur base
     * renseignée dans le .env.
     *
     * @return array<int,array{id:int,code:string,nom:string,sous_titre:?string,sigle:string,couleur:string,database:?string}>
     */
    public static function tous(): array
    {
        $liste = [];
        foreach ((array) config('espaces.liste') as $code => $e) {
            $base = $e['database'] ?? null;
            if ((int) $e['id'] !== self::HIS && ($base === null || $base === '')) {
                continue;
            }
            $liste[(int) $e['id']] = [
                'id' => (int) $e['id'], 'code' => (string) $code, 'nom' => $e['nom'], 'sous_titre' => $e['sous_titre'] ?? null,
                'sigle' => $e['sigle'], 'couleur' => $e['couleur'], 'database' => $base ?: null,
            ];
        }
        if (!isset($liste[self::HIS])) {
            $liste[self::HIS] = ['id' => 1, 'code' => 'his', 'nom' => 'HisDocs', 'sous_titre' => null, 'sigle' => 'HIS', 'couleur' => '#2B7BC4', 'database' => null];
        }
        ksort($liste);

        return $liste;
    }

    /** Les bases (une par espace) : nom de l'espace → base de données. */
    public static function bases(): array
    {
        $defaut = config('database.default');
        self::$origine ??= config("database.connections.{$defaut}.database");
        $bases = [];
        foreach (self::tous() as $id => $e) {
            $bases[$e['code']] = $e['database'] ?? self::$origine;
        }

        return $bases;
    }

    /** Branche la connexion de l'application sur la base de l'espace actif. */
    private static function brancher(): void
    {
        $defaut = config('database.default');
        self::$origine ??= config("database.connections.{$defaut}.database");
        $cible = self::tous()[self::courant()]['database'] ?? null ?: self::$origine;
        if (config("database.connections.{$defaut}.database") !== $cible) {
            config(["database.connections.{$defaut}.database" => $cible]);
            DB::purge($defaut);
        }
    }
}
