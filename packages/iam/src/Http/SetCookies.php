<?php

declare(strict_types=1);

/**
 * The Set-Cookie headers of a response, by cookie name.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Http;

use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;

final class SetCookies
{
    public static function sets(ResponseInterface $response, string $name): bool
    {
        foreach ($response->getHeader('Set-Cookie') as $header) {
            if (str_starts_with($header, $name . '=')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The response with this header as the only one that sets its cookie.
     */
    public static function with(ResponseInterface $response, #[SensitiveParameter] string $header): ResponseInterface
    {
        $name = explode('=', $header, 2)[0];
        $kept = array_values(array_filter($response->getHeader('Set-Cookie'), static fn(string $one): bool => !str_starts_with($one, $name . '=')));

        return $response->withHeader('Set-Cookie', [...$kept, $header]);
    }
}
