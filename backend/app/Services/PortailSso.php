<?php

namespace App\Services;

use App\Models\Utilisateurs;
use Illuminate\Support\Facades\Cache;

/**
 * Connexion unique entre les installations d'un même groupe (voir
 * config/portail.php).
 *
 * L'installation de départ remet un jeton signé (HMAC-SHA256 avec un secret
 * partagé), valable 60 secondes, destiné à UNE installation précise et utilisable
 * UNE seule fois. L'installation d'arrivée vérifie la signature, la
 * destination, la durée et l'unicité, puis ouvre la session du compte portant
 * la même adresse e-mail — à condition que ce soit un Super Administrateur.
 */
class PortailSso
{
    public function actif(): bool
    {
        return config('portail.secret') !== '' && config('portail.id') !== '';
    }

    /** @return array{id:string,nom:string,sigle:string,couleur:string,url:string}[] */
    public function applications(): array
    {
        $liste = [];
        foreach ((array) config('portail.applications') as $a) {
            if (!empty($a['id']) && !empty($a['url']) && !empty($a['nom'])) {
                $liste[] = [
                    'id' => (string) $a['id'],
                    'nom' => (string) $a['nom'],
                    'sigle' => (string) ($a['sigle'] ?? mb_strtoupper(mb_substr($a['nom'], 0, 3))),
                    'couleur' => (string) ($a['couleur'] ?? '#1B365D'),
                    'url' => rtrim((string) $a['url'], '/'),
                    'actuelle' => (string) $a['id'] === config('portail.id'),
                ];
            }
        }

        return $liste;
    }

    public function application(string $id): ?array
    {
        foreach ($this->applications() as $a) {
            if ($a['id'] === $id) {
                return $a;
            }
        }

        return null;
    }

    /** Le jeton destiné à l'installation $idDestination, pour ce compte. */
    public function emettre(Utilisateurs $utilisateur, string $idDestination): string
    {
        $charge = rtrim(strtr(base64_encode(json_encode([
            'mail' => mb_strtolower((string) $utilisateur->mail),
            'dest' => $idDestination,
            'exp' => time() + (int) config('portail.validite'),
            'jti' => bin2hex(random_bytes(16)),
        ])), '+/', '-_'), '=');

        return $charge . '.' . $this->signer($charge);
    }

    /**
     * L'adresse e-mail du jeton s'il est valide pour CETTE installation, sinon
     * null (signature, destination, durée ou jeton déjà utilisé).
     */
    public function verifier(string $jeton): ?string
    {
        if (!$this->actif() || substr_count($jeton, '.') !== 1) {
            return null;
        }
        [$charge, $signature] = explode('.', $jeton);
        if (!hash_equals($this->signer($charge), $signature)) {
            return null;
        }
        $donnees = json_decode((string) base64_decode(strtr($charge, '-_', '+/')), true);
        if (!is_array($donnees) || ($donnees['dest'] ?? null) !== config('portail.id') || ($donnees['exp'] ?? 0) < time() || empty($donnees['mail']) || empty($donnees['jti'])) {
            return null;
        }
        // Cache::add() ne réussit que la première fois : le jeton ne sert qu'une fois.
        if (!Cache::add('portail_jeton_' . $donnees['jti'], 1, (int) config('portail.validite') + 5)) {
            return null;
        }

        return (string) $donnees['mail'];
    }

    private function signer(string $charge): string
    {
        return hash_hmac('sha256', $charge, (string) config('portail.secret'));
    }
}
