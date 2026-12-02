<?php

namespace App\Http\Middleware;

use App\Support\Espaces;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Détermine l'espace (HisDocs, Perstidoc, AG Doc) de la requête, AVANT toute
 * lecture de la base ou de l'utilisateur connecté.
 *
 *  - Connecté : l'espace est celui inscrit DANS le jeton de connexion (signé,
 *    donc non modifiable). L'en-tête X-Espace est alors ignoré : on ne peut pas
 *    passer d'un espace à l'autre en le changeant.
 *  - Pas encore connecté (connexion, inscription, mot de passe oublié) :
 *    l'espace vient de l'en-tête X-Espace, choisi sur la page d'accueil.
 *  - Jeton d'avant les espaces, ou rien : HisDocs, comme avant.
 */
class EspaceMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        Espaces::reinitialiser();

        $code = null;
        if ($request->bearerToken()) {
            try {
                $code = JWTAuth::setRequest($request)->parseToken()->getPayload()->get('espace');
            } catch (\Throwable) {
                // Jeton illisible ou périmé : l'authentification le refusera plus loin.
            }
        }
        // Sans espace dans le jeton (pas de jeton, jeton d'avant les espaces, ou jeton d'un autre
        // service comme celui d'OnlyOffice) : l'espace choisi par l'en-tête ou l'adresse. Sans danger :
        // un compte est de toute façon cherché DANS cet espace, il n'existe pas dans un autre.
        if (!$code) {
            $code = $request->header('X-Espace') ?: $request->query('espace');
        }
        Espaces::activerParCode(is_string($code) ? $code : null);

        return $next($request);
    }
}
