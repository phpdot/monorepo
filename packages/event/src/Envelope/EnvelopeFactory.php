<?php

declare(strict_types=1);

/**
 * The one envelope factory: every event and queued mail is sealed with now, who is acting and the trace it runs in,
 * with or without iam (without it, the actor is `system`).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Event\Envelope;

use DateTimeInterface;
use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Event\Envelope;
use PHPdot\Contracts\Event\EnvelopeFactoryInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Security\CurrentActorInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

#[Scoped]
#[Binds(EnvelopeFactoryInterface::class)]
final readonly class EnvelopeFactory implements EnvelopeFactoryInterface
{
    /**
     * @param ClockInterface $clock When the event happened
     * @param CurrentActorInterface $actor Who is acting: the bound one (iam's), or the system
     * @param TracerInterface|null $tracer The trace the event belongs to, when a tracer is bound
     */
    public function __construct(
        private ClockInterface $clock = new NativeClock(),
        private CurrentActorInterface $actor = new SystemActor(),
        private TracerInterface|null $tracer = null,
    ) {}

    public function seal(): Envelope
    {
        return Envelope::seal(
            $this->clock->now()->format(DateTimeInterface::ATOM),
            null,
            $this->actor->actor(),
            $this->tracer?->context()->toTraceparent() ?? '',
        );
    }
}
