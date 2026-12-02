<?php

namespace App\Http\Controllers;

use App\Models\Utilisateurs;
use App\Services\PortailSso;
use Illuminate\Http\Request;

/**
 * Portail : la liste des installations et la connexion unique d'un Super
 * Administrateur (voir App\Services\PortailSso et config/portail.php).
 */
class PortailController extends Controller
{
    public function __construct(private PortailSso $sso) {}

    /** Les installations que ce Super Administrateur peut ouvrir. */
    public function applications()
    {
        $u = auth('api')->user();
        if (!$this->sso->actif() || !$u?->estSuperAdministrateur()) {
            return response()->json(['message' => 'Réservé au Super Administrateur.'], 403);
        }

        return response()->json(['applications' => $this->sso->applications()]);
    }

    /** L'adresse à ouvrir pour entrer dans l'installation choisie, sans nouveau mot de passe. */
    public function jeton(Request $request)
    {
        $u = auth('api')->user();
        if (!$this->sso->actif() || !$u?->estSuperAdministrateur()) {
            return response()->json(['message' => 'Réservé au Super Administrateur.'], 403);
        }
        $v = $request->validate(['application' => 'required|string|max:60']);
        $app = $this->sso->application($v['application']);
        if (!$app) {
            return response()->json(['message' => 'Application inconnue.'], 404);
        }
        // Ici même : pas besoin de jeton, la session est déjà ouverte.
        if ($app['actuelle']) {
            return response()->json(['url' => $app['url'] . '/']);
        }

        return response()->json(['url' => $app['url'] . '/#portail=' . $this->sso->emettre($u, $app['id'])]);
    }

    /** Appelé par l'installation d'arrivée : ouvre la session du Super Administrateur du jeton. */
    public function echanger(Request $request)
    {
        $v = $request->validate(['jeton' => 'required|string|max:1000']);
        $mail = $this->sso->verifier($v['jeton']);
        // Même message pour toutes les causes : on ne dit rien de plus à un inconnu.
        $refus = response()->json(['message' => "Connexion impossible : ce compte n'existe pas ici ou le lien a expiré."], 401);
        if (!$mail) {
            return $refus;
        }
        $utilisateur = Utilisateurs::whereRaw('LOWER(mail) = ?', [$mail])->first();
        // Réservé au Super Administrateur : un employé ne passe jamais par ce chemin.
        if (!$utilisateur || !$utilisateur->estSuperAdministrateur()) {
            return $refus;
        }
        $token = auth('api')->login($utilisateur);

        return response()->json([
            'token' => $token,
            'token_type' => 'bearer',
            'message' => 'Connexion réussie',
            'expires_in' => \Tymon\JWTAuth\Facades\JWTAuth::factory()->getTTL() * 60,
        ]);
    }
}
