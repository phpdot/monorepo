<?php

declare(strict_types=1);

/**
 * What a provider answered: the status and the fields of its JSON.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Transport;

use SensitiveParameter;

final readonly class Answer
{
    /**
     * @param int $status
     * @param array<string, mixed> $fields
     */
    public function __construct(
        public int $status,
        #[SensitiveParameter]
        public array $fields,
    ) {}

    public function text(string $name): string
    {
        $value = $this->fields[$name] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * The provider's error code when it gave one in the usual shape, such as "invalid_grant".
     * Never its free text.
     */
    public function error(): string
    {
        $error = $this->text('error');

        return preg_match('/^[a-z_]{1,40}$/D', $error) === 1 ? $error : '';
    }
}
