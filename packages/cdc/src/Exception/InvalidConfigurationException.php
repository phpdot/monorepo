<?php

declare(strict_types=1);

/**
 * A configuration value the drain cannot work with.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Exception;

final class InvalidConfigurationException extends CdcException
{
    public static function forField(string $field, string $reason): self
    {
        return new self("Invalid cdc configuration '{$field}': {$reason}.");
    }
}
