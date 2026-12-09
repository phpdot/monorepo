<?php

declare(strict_types=1);

/**
 * A machine holding an API key of its own. A token that acts for a person is that person's
 * identity, never this one.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Identities\Types;

use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;

final readonly class ClientIdentity implements IdentityInterface
{
    public const string TYPE = 'client';

    public function __construct(
        private int|string $id,
    ) {}

    public function id(): int|string
    {
        return $this->id;
    }

    public function type(): string
    {
        return self::TYPE;
    }
}
