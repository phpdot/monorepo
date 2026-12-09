<?php

declare(strict_types=1);

/**
 * The calls made to a provider's own endpoints.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Contract;

use PHPdot\OAuth2\Client\Transport\Answer;
use SensitiveParameter;

interface TransportInterface
{
    /**
     * Posts a form and reads the JSON that comes back, whatever its status.
     *
     * @param array<string, string> $fields
     *
     * @return Answer|null Null when the provider could not be reached or did not answer in JSON
     */
    public function post(string $url, #[SensitiveParameter] array $fields): Answer|null;
}
