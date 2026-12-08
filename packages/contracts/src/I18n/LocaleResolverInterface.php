<?php

declare(strict_types=1);

/**
 * One source of the language a request wants: a user's setting, a cookie, the path, a header.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\I18n;

use Psr\Http\Message\ServerRequestInterface;

interface LocaleResolverInterface
{
    /**
     * What this source found, as it found it ('ar', 'ar-JO', 'fr_FR'), or null when it found nothing.
     * It neither normalises the value nor checks that the language is supported.
     */
    public function resolve(ServerRequestInterface $request): string|null;
}
