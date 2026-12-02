<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * L'espace actif de la requête (HisDocs, Perstidoc ou AG Doc) : tout le
 * cloisonnement des données passe par ici (voir le trait AppartientAEspace).
 *
 * Quand rien n'a été choisi — commande artisan, test — c'est HisDocs (id 1) :
 * le comportement d'avant les espaces.
 */
class Espaces
{
    public const HIS = 1;

    private static ?int $courant = null;

    /** @var array<int,array>|null */
    private static ?array $liste = null;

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
    }

    /** Un code inconnu ou absent laisse HisDocs : le comportement d'avant. */
    public static function activerParCode(?string $code): void
    {
        self::$courant = null;
        foreach (self::tous() as $id => $espace) {
            if ($espace['code'] === $code) {
                self::$courant = $id;

                return;
            }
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

    public static function reinitialiser(): void
    {
        self::$courant = null;
        self::$liste = null;
    }

    /** Exécute $f dans l'espace donné, puis revient à l'espace d'avant. */
    public static function dans(int $id, \Closure $f)
    {
        $avant = self::$courant;
        self::$courant = $id;
        try {
            return $f();
        } finally {
            self::$courant = $avant;
        }
    }

    /**
     * Exécute $f une fois par espace actif (tâches planifiées, nettoyages).
     *
     * @return void
     */
    public static function pourChacun(\Closure $f): void
    {
        foreach (array_keys(self::tous()) as $id) {
            self::dans($id, fn () => $f($id));
        }
    }

    /** @return array<int,array{id:int,code:string,nom:string,sous_titre:?string,sigle:string,couleur:string}> */
    public static function tous(): array
    {
        if (self::$liste === null) {
            try {
                self::$liste = [];
                foreach (DB::table('espaces')->where('actif', true)->orderBy('id')->get() as $e) {
                    self::$liste[(int) $e->id] = [
                        'id' => (int) $e->id, 'code' => $e->code, 'nom' => $e->nom, 'sous_titre' => $e->sous_titre,
                        'sigle' => $e->sigle, 'couleur' => $e->couleur,
                    ];
                }
            } catch (\Throwable) {
                // Table pas encore migrée : un seul espace, HisDocs.
                self::$liste = [self::HIS => ['id' => 1, 'code' => 'his', 'nom' => 'HisDocs', 'sous_titre' => null, 'sigle' => 'HIS', 'couleur' => '#2B7BC4']];
            }
        }

        return self::$liste;
    }
}
