<?php

namespace App\Support;

use Throwable;
use WeakMap;

/**
 * Le code court (ex. « E-3FA9C1 ») d'une panne du serveur.
 *
 * Le même code est écrit dans le journal à côté du détail technique ET renvoyé à
 * l'écran : quand quelqu'un dit « ça ne marche pas » en donnant ce code, on
 * retrouve la ligne exacte du journal d'un simple `grep`, sans avoir à lui faire
 * relancer des commandes.
 */
class ReferenceErreur
{
    /** @var WeakMap<Throwable, string>|null */
    private static ?WeakMap $codes = null;

    /** Le code de cette exception — toujours le même pour la même exception. */
    public static function de(Throwable $e): string
    {
        self::$codes ??= new WeakMap();

        return self::$codes[$e] ??= 'E-' . strtoupper(bin2hex(random_bytes(3)));
    }

    /** Une panne imprévue du serveur (pas un refus normal : validation, droits, page absente…) ? */
    public static function estPanne(Throwable $e): bool
    {
        return !($e instanceof \Illuminate\Validation\ValidationException
            || $e instanceof \Illuminate\Auth\AuthenticationException
            || $e instanceof \Illuminate\Auth\Access\AuthorizationException
            || $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException
            || $e instanceof \Illuminate\Http\Exceptions\HttpResponseException
            || $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface);
    }
}
