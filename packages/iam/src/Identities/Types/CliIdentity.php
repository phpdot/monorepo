<?php

declare(strict_types=1);

/**
 * The person at the console: a command or a migration run by hand. A daemon or a worker
 * nobody is behind is a SystemIdentity, named after what it runs.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Identities\Types;

use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;

final readonly class CliIdentity implements IdentityInterface
{
    public function id(): string
    {
        return 'cli';
    }

    public function type(): string
    {
        return 'cli';
    }
}
