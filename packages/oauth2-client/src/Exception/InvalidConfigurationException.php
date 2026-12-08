<?php

declare(strict_types=1);

/**
 * A provider definition or a setting cannot be used. Its message never carries a secret.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Exception;

final class InvalidConfigurationException extends OAuth2ClientException
{
    public static function for(string $what, string $why): self
    {
        return new self("{$what}: {$why}.");
    }
}
