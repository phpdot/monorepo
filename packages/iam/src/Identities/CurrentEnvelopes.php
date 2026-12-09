<?php

declare(strict_types=1);

/**
 * Seals an event's envelope from who is running and the trace they are running in.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Identities;

use DateTimeInterface;
use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Event\Envelope;
use PHPdot\Contracts\Event\EnvelopeFactoryInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Iam\Exception\NoIdentityException;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;

#[Scoped]
#[Binds(EnvelopeFactoryInterface::class)]
final readonly class CurrentEnvelopes implements EnvelopeFactoryInterface
{
    /**
     * @param IdentityContext $context
     * @param ClockInterface $clock
     * @param ContainerInterface|null $container Asked for a tracer, when one is bound
     */
    public function __construct(
        private IdentityContext $context,
        private ClockInterface $clock,
        private ContainerInterface|null $container,
    ) {}

    /**
     * @throws NoIdentityException When no entry point set an identity
     */
    public function seal(): Envelope
    {
        $tracer = $this->container !== null && $this->container->has(TracerInterface::class) ? $this->container->get(TracerInterface::class) : null;

        return Envelope::seal(
            $this->clock->now()->format(DateTimeInterface::ATOM),
            null,
            Actor::key($this->context->identity()),
            $tracer instanceof TracerInterface ? $tracer->context()->toTraceparent() : '',
        );
    }
}
