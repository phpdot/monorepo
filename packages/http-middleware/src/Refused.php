<?php

declare(strict_types=1);

/**
 * The error codes a request was refused with, carried from the door to the access line.
 *
 * A page that refuses still answers 200, so the status says nothing. The door marks its
 * response with the codes; AccessLogMiddleware writes them as `refused` and takes the mark
 * off again, so it never leaves the server.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware;

use Psr\Http\Message\ResponseInterface;

final class Refused
{
    public const string HEADER = 'X-Refused';

    /**
     * Mark a response with the codes it refuses with.
     *
     * @param ResponseInterface $response The door's answer
     * @param list<string> $codes The error codes, as the error bag gives them
     */
    public static function mark(ResponseInterface $response, array $codes): ResponseInterface
    {
        $codes = self::clean($codes);

        return $codes === [] ? $response : $response->withHeader(self::HEADER, implode(',', $codes));
    }

    /**
     * The codes a response was marked with.
     *
     * @return list<string>
     */
    public static function codes(ResponseInterface $response): array
    {
        return self::clean(explode(',', $response->getHeaderLine(self::HEADER)));
    }

    /**
     * The response without its mark.
     */
    public static function strip(ResponseInterface $response): ResponseInterface
    {
        return $response->hasHeader(self::HEADER) ? $response->withoutHeader(self::HEADER) : $response;
    }

    /**
     * @param array<array-key, mixed> $codes
     *
     * @return list<string>
     */
    private static function clean(array $codes): array
    {
        $clean = [];

        foreach ($codes as $code) {
            $code = is_string($code) ? trim($code) : '';

            if (preg_match('/^[A-Za-z0-9 ._:-]+$/', $code) === 1 && !in_array($code, $clean, true)) {
                $clean[] = $code;
            }
        }

        return $clean;
    }
}
