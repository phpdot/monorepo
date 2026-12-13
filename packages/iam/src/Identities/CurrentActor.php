<?php

declare(strict_types=1);

/**
 * Who is acting, for every event's envelope: the identity the entry point set, written as Actor::key() (`user:42`).
 * Every entry point sets one, so asking where none is set is a bug and throws.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Identities;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Security\CurrentActorInterface;
use PHPdot\Iam\Exception\NoIdentityException;

#[Scoped]
#[Binds(CurrentActorInterface::class)]
final readonly class CurrentActor implements CurrentActorInterface
{
    public function __construct(
        private IdentityContext $context,
    ) {}

    /**
     * @throws NoIdentityException When no entry point set an identity
     */
    public function actor(): string
    {
        return Actor::key($this->context->identity());
    }
}
