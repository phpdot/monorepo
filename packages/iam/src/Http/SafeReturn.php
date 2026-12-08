<?php

declare(strict_types=1);

/**
 * Decides whether an address a person asked to be sent on to stays inside this site, so a crafted sign-in link cannot send them to a look-alike after they sign in.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Http;

final class SafeReturn
{
    public const string PARAMETER = 'return';

    /**
     * The address when it is a plain path inside this site, null for anything else: another
     * host, a scheme, "//host", a backslash, a query, or more than 400 characters.
     */
    public static function inside(mixed $path): string|null
    {
        return is_string($path) && preg_match('#^/(?![/\\\\])[A-Za-z0-9/_.~-]{0,400}$#D', $path) === 1 ? $path : null;
    }
}
