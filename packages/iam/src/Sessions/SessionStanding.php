<?php

declare(strict_types=1);

/**
 * Answers the realtime standing check from the registry: a socket whose session has ended is to be closed.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Sessions;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Realtime\SocketStandingInterface;
use PHPdot\Iam\Sessions\Contract\SessionRegistryInterface;

#[Scoped]
#[Binds(SocketStandingInterface::class)]
final readonly class SessionStanding implements SocketStandingInterface
{
    public const string ATTRIBUTE = 'session';

    public function __construct(
        private SessionRegistryInterface $registry,
    ) {}

    /**
     * Each identity names its session in the "session" attribute; all are asked about in one
     * question. An identity that names none is not judged.
     */
    public function revoked(array $identities): array
    {
        $bySession = [];

        foreach ($identities as $identity) {
            $session = $identity->attribute(self::ATTRIBUTE);

            if (is_string($session) && $session !== '') {
                $bySession[$session][] = $identity->id;
            }
        }

        $revoked = [];

        foreach ($this->registry->ended(array_map(strval(...), array_keys($bySession))) as $session) {
            foreach ($bySession[$session] ?? [] as $id) {
                $revoked[$id] = true;
            }
        }

        return array_map(strval(...), array_keys($revoked));
    }
}
