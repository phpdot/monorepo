<?php

declare(strict_types=1);

/**
 * The platform's actor format: how an identity is written wherever only text travels — an
 * event's envelope, an audit row, a log line: `user:42`, `client:key-7`, `cli:cli`, `guest`.
 * This class is the one place the format is written and read.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Identities;

use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;
use PHPdot\Iam\Identities\Types\ClientIdentity;
use PHPdot\Iam\Identities\Types\CliIdentity;
use PHPdot\Iam\Identities\Types\GuestIdentity;
use PHPdot\Iam\Identities\Types\UserIdentity;

final class Actor
{
    public static function key(IdentityInterface $identity): string
    {
        $id = $identity->id();

        return $id === null ? $identity->type() : $identity->type() . ':' . $id;
    }

    /**
     * The identity a key was written from, or null when the text names nobody.
     */
    public static function identity(string $key): IdentityInterface|null
    {
        $parts = explode(':', $key, 2);
        $id = $parts[1] ?? null;

        return match (true) {
            $key === 'guest' => new GuestIdentity(),
            $key === 'cli:cli' => new CliIdentity(),
            $id === null || $id === '' => null,
            $parts[0] === 'user' => new UserIdentity($id),
            $parts[0] === ClientIdentity::TYPE => new ClientIdentity($id),
            default => null,
        };
    }
}
