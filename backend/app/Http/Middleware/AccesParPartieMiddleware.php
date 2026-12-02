<?php

namespace App\Http\Middleware;

use App\Services\AccesParPartie;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuse à un compte à « accès limité » toute partie de l'application qui ne
 * lui est pas accordée — côté serveur, donc même en tapant l'adresse à la
 * main : masquer le menu ne suffirait pas. Voir App\Services\AccesParPartie.
 *
 * Placé APRÈS AuthPersonnelMiddleware (qui pose l'utilisateur). Les routes
 * publiques (connexion, inscription, partage externe...) n'ont pas
 * d'utilisateur : rien à vérifier. Un compte à accès complet, ou un
 * administrateur, traverse sans la moindre requête supplémentaire.
 */
class AccesParPartieMiddleware
{
    public function __construct(private AccesParPartie $acces)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $utilisateur = auth('api')->user();

        // Le drapeau est lu sur l'utilisateur déjà chargé : aucune requête pour les comptes ordinaires.
        if (!$utilisateur || !$utilisateur->acces_limite) {
            return $next($request);
        }

        $chemin = preg_replace('#^api/#', '', $request->path());
        if (!$this->acces->autorise($utilisateur, $request->method(), $chemin)) {
            return response()->json(['error' => "Cette partie de l'application ne vous est pas ouverte."], 403);
        }

        return $next($request);
    }
}
