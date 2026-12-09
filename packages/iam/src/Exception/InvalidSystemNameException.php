<?php

declare(strict_types=1);

/**
 * A system identity was given a name no process may carry.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Exception;

final class InvalidSystemNameException extends IamException
{
    public static function for(string $name): self
    {
        return new self(sprintf('System identity [%s]: a name is lower-case words joined by ".", "-", "_" or ":".', $name));
    }
}
