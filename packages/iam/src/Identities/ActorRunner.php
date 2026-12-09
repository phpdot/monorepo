<?php

declare(strict_types=1);

/**
 * Runs work as the actor an event's envelope names, then as whoever was running before.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Identities;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Security\ActorRunnerInterface;
use PHPdot\Iam\Exception\UnknownActorException;

#[Scoped]
#[Binds(ActorRunnerInterface::class)]
final readonly class ActorRunner implements ActorRunnerInterface
{
    public function __construct(
        private IdentityContext $context,
    ) {}

    /**
     * @throws UnknownActorException When the text names nobody
     */
    public function runAs(string $actor, callable $work): mixed
    {
        return $this->context->actAs(Actor::identity($actor) ?? throw UnknownActorException::for($actor), $work);
    }
}
