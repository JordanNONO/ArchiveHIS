<?php

use App\Http\Middleware\AuthPersonnelMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // /broadcasting/auth doit passer par notre middleware JWT, pas par le groupe
    // 'web' par défaut (session) — cette appli est entièrement stateless, il n'y a
    // pas de table sessions en base.
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        attributes: ['middleware' => [\App\Http\Middleware\EspaceMiddleware::class, AuthPersonnelMiddleware::class]],
    )
    ->withMiddleware(function (Middleware $middleware) {
        //
        // Le serveur de dev React fait office de relais HTTPS (voir config-overrides.js)
        // en avant du backend HTTP — sans ceci, les URL/signatures générées (liens
        // signés, canaux de diffusion) utiliseraient le mauvais hôte/schéma. '*' est
        // sans risque ici : jamais exposé au-delà du réseau local en développement.
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO,
        );
        // L'espace (HisDocs, Perstidoc, AG Doc) est fixé AVANT l'authentification : le compte lui-même est cherché dans cet espace.
        $middleware->api(prepend:[\App\Http\Middleware\EspaceMiddleware::class, AuthPersonnelMiddleware::class]);
        // Accès par partie : refuse à un compte limité ce qui ne lui est pas accordé (voir AccesParPartieMiddleware).
        $middleware->api(append: [\App\Http\Middleware\AccesParPartieMiddleware::class]);
        $middleware->alias([
            'permission' => \App\Http\Middleware\CheckPermissionMiddleware::class,
            'role' => \App\Http\Middleware\CheckRoleMiddleware::class,
            'admin' => \App\Http\Middleware\AdminSeulementMiddleware::class,
        ]);
        $middleware->validateCsrfTokens(
            except: ['/api*']
        );
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Chaque panne imprévue du serveur reçoit un code court, écrit dans le
        // journal ET renvoyé à l'écran (voir App\Support\ReferenceErreur).
        $exceptions->context(function (\Throwable $e) {
            return \App\Support\ReferenceErreur::estPanne($e) ? ['reference' => \App\Support\ReferenceErreur::de($e)] : [];
        });
        // Toute l'API répond en JSON, même quand l'appelant ne l'a pas demandé
        // (Accept: application/json) : sinon un refus de validation (fichier trop
        // lourd, extension non admise, champ manquant) devenait une REDIRECTION
        // (302) vers la page précédente, et la personne ne voyait jamais le motif.
        $exceptions->shouldRenderJsonWhen(fn (Request $request, \Throwable $e) => $request->is('api/*') || $request->expectsJson());
        $exceptions->render(function (\Throwable $e, Request $request) {
            // En développement (debug), on garde la page d'erreur détaillée.
            if (config('app.debug') || !($request->is('api/*') || $request->expectsJson()) || !\App\Support\ReferenceErreur::estPanne($e)) {
                return null;
            }

            return response()->json([
                'message' => 'Le serveur a rencontré un problème.',
                'reference' => \App\Support\ReferenceErreur::de($e),
            ], 500);
        });
    })->create();
