<?php

declare(strict_types=1);

/**
 * Text that should name an actor names nobody.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Exception;

final class UnknownActorException extends IamException
{
    public static function for(string $actor): self
    {
        return new self(sprintf("Actor [%s] names nobody: expected 'user:<id>', 'client:<id>', 'cli:cli' or 'guest'.", $actor));
    }
}
