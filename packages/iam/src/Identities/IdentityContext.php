<?php

declare(strict_types=1);

/**
 * Per-request holder of the current identity and request details. Scoped: one
 * instance per request, so mutations made by the authenticator/middleware are
 * visible to everything else in that request and leak nowhere else.
 *
 * Written by the authentication middleware (the resolved identity) and the
 * framework's request bootstrap (the request details); read by the authorizer,
 * the views, and anything else that needs "the current actor".
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Identities;

use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Container\ContextAncestryInterface;
use PHPdot\Contracts\Container\ContextProviderInterface;
use PHPdot\Iam\Exception\NoIdentityException;
use PHPdot\Iam\Identities\Contract\Context\RequestDetailsInterface;
use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;
use PHPdot\Iam\Identities\Types\GuestIdentity;

#[Scoped(inherit: true)]
final class IdentityContext
{
    /** The key, in the execution unit's own context, of the actor the unit is running as. */
    public const string ACTING = 'phpdot.iam.acting_as';

    private null|IdentityInterface $current = null;

    private null|IdentityInterface $acting = null;

    private null|RequestDetailsInterface $request = null;

    /**
     * @param ContextProviderInterface|null $contexts The context of each execution unit; without one the process runs one piece of work at a time
     */
    public function __construct(
        private readonly ContextProviderInterface|null $contexts = null,
    ) {}

    public function current(): null|IdentityInterface
    {
        return $this->acting() ?? $this->current;
    }

    /**
     * Who is running this code.
     *
     * @throws NoIdentityException When the entry point set nobody: a bug, never "no one"
     */
    public function identity(): IdentityInterface
    {
        return $this->current() ?? throw NoIdentityException::unset();
    }

    /**
     * Whether someone real is running this code: anyone but the guest.
     *
     * @throws NoIdentityException When the entry point set nobody
     */
    public function authenticated(): bool
    {
        return !$this->identity() instanceof GuestIdentity;
    }

    /**
     * Run the work as that identity, then as whoever was running before.
     *
     * The identity is kept in the current execution unit's own context, so two
     * units of one worker running at once never see each other's; a unit started
     * by the work sees it too.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function actAs(IdentityInterface $identity, callable $work): mixed
    {
        if ($this->contexts === null) {
            $before = $this->acting;
            $this->acting = $identity;

            try {
                return $work();
            } finally {
                $this->acting = $before;
            }
        }

        $context = $this->contexts->getContext();
        $before = $context->get(self::ACTING);
        $context->set(self::ACTING, $identity);

        try {
            return $work();
        } finally {
            if ($before === null) {
                $context->unset(self::ACTING);
            } else {
                $context->set(self::ACTING, $before);
            }
        }
    }

    private function acting(): null|IdentityInterface
    {
        if ($this->contexts === null) {
            return $this->acting;
        }

        $context = $this->contexts->getContext();
        $own = $context->get(self::ACTING);

        if ($own instanceof IdentityInterface) {
            return $own;
        }

        $inherited = $this->contexts instanceof ContextAncestryInterface ? $this->contexts->inherited(self::ACTING) : null;

        if ($inherited instanceof IdentityInterface) {
            $context->set(self::ACTING, $inherited);

            return $inherited;
        }

        return null;
    }

    public function setCurrent(null|IdentityInterface $identity): void
    {
        $this->current = $identity;
    }

    public function request(): null|RequestDetailsInterface
    {
        return $this->request;
    }

    public function setRequest(null|RequestDetailsInterface $request): void
    {
        $this->request = $request;
    }
}
