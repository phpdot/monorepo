<?php

declare(strict_types=1);

namespace PHPdot\Event\Tests\Unit\Envelope;

use DateTimeImmutable;
use DateTimeZone;
use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Context\ArrayContextProvider;
use PHPdot\Contracts\Event\EnvelopeFactoryInterface;
use PHPdot\Contracts\Security\CurrentActorInterface;
use PHPdot\Event\Envelope\EnvelopeFactory;
use PHPdot\Logs\CoreTracer;
use PHPdot\Logs\ScopeManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionAttribute;
use ReflectionClass;
use Symfony\Component\Clock\MockClock;

final class EnvelopeFactoryTest extends TestCase
{
    #[Test]
    public function withNobodyToAnswerTheSystemIsActing(): void
    {
        $envelope = new EnvelopeFactory(new MockClock(new DateTimeImmutable('2026-12-13 10:17:43', new DateTimeZone('UTC'))))->seal();

        self::assertSame(['2026-12-13T10:17:43+00:00', null, 'system', ''], [$envelope->occurred_at, $envelope->workspace_id, $envelope->actor_id, $envelope->traceparent]);
        self::assertSame(1, preg_match('/^[0-9a-f]{32}$/', $envelope->event_id));
    }

    #[Test]
    public function theBoundActorAndTheTraceAreSealedIn(): void
    {
        $actor = new class implements CurrentActorInterface {
            public function actor(): string
            {
                return 'user:7';
            }
        };
        $tracer = new CoreTracer(new ScopeManager(new ArrayContextProvider()));

        $envelope = new EnvelopeFactory(new MockClock(), $actor, $tracer)->seal();

        self::assertSame('user:7', $envelope->actor_id);
        self::assertSame($tracer->context()->toTraceparent(), $envelope->traceparent);
    }

    #[Test]
    public function itIsTheOneEnvelopeFactory(): void
    {
        $binds = array_map(
            static fn(ReflectionAttribute $attribute): mixed => $attribute->getArguments()[0] ?? null,
            new ReflectionClass(EnvelopeFactory::class)->getAttributes(Binds::class),
        );

        self::assertSame([EnvelopeFactoryInterface::class], $binds);
    }
}
