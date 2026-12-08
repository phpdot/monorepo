<?php

declare(strict_types=1);

/**
 * An envelope sealed for an event has a fresh id; a publication made pending has one too.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Tests\Unit\Event;

use PHPdot\Contracts\Event\Envelope;
use PHPdot\Contracts\Event\Publication;
use PHPdot\Contracts\Event\PublicationStatus;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EnvelopeTest extends TestCase
{
    #[Test]
    public function sealingGivesEachEventItsOwnId(): void
    {
        $first = Envelope::seal('2026-12-08T10:00:00+00:00', 'w1', 'u1', '00-trace-span-01');
        $second = Envelope::seal('2026-12-08T10:00:00+00:00', null, null, '00-trace-span-01');

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $first->event_id);
        self::assertNotSame($first->event_id, $second->event_id);
        self::assertSame(['2026-12-08T10:00:00+00:00', 'w1', 'u1', '00-trace-span-01'], [$first->occurred_at, $first->workspace_id, $first->actor_id, $first->traceparent]);
        self::assertNull($second->workspace_id);
        self::assertNull($second->actor_id);
    }

    #[Test]
    public function aNewPublicationIsPendingWithItsOwnId(): void
    {
        $first = Publication::pending('e1', 'App\\Event', 'App\\Listener', '{}', priority: 7, delay: 60);
        $second = Publication::pending('e1', 'App\\Event', 'App\\Other', '{}');

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $first->id);
        self::assertNotSame($first->id, $second->id);
        self::assertSame(PublicationStatus::Pending, $first->status);
        self::assertSame([0, 7, 60], [$first->attempts, $first->priority, $first->delay]);
        self::assertSame([0, 0], [$second->priority, $second->delay]);
        self::assertNull($first->availableAt);
    }
}
