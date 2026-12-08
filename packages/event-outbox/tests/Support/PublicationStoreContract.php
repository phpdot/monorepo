<?php

declare(strict_types=1);

/**
 * What every publication store must do, whatever it keeps its publications in.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Tests\Support;

use PHPdot\Contracts\Event\PermanentFailure;
use PHPdot\Contracts\Event\Publication;
use PHPdot\Contracts\Event\PublicationStatus;
use PHPdot\Contracts\Event\PublicationStoreInterface;
use PHPdot\EventOutbox\Config\EventOutboxConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

abstract class PublicationStoreContract extends TestCase
{
    protected PublicationStoreInterface $store;

    abstract protected function createStore(EventOutboxConfig $config): PublicationStoreInterface;

    /**
     * Let that many seconds pass, as the store's clock sees it.
     */
    abstract protected function elapse(int $seconds): void;

    abstract protected function find(string $id): Publication|null;

    protected function setUp(): void
    {
        $this->store = $this->createStore(new EventOutboxConfig(queuedLeaseSeconds: 60, processingLeaseSeconds: 300, backoffSeconds: [60, 300]));
    }

    #[Test]
    public function whatIsRecordedWaitsAsPendingWithItsPayload(): void
    {
        $publication = $this->recorded('e1', 'SendMail', payload: '{"order":"o1"}', priority: 4);
        $kept = $this->find($publication->id);

        self::assertNotNull($kept);
        self::assertSame(PublicationStatus::Pending, $kept->status);
        self::assertSame(['e1', 'App\\OrderShipped', 'SendMail', '{"order":"o1"}', 0, 4], [$kept->eventId, $kept->eventType, $kept->listener, $kept->payload, $kept->attempts, $kept->priority]);
        self::assertNotNull($kept->createdAt);
        self::assertNull($kept->completedAt);
        self::assertSame(['pending' => 1], $this->store->counts());
    }

    #[Test]
    public function anEventAndListenerAreRecordedOnce(): void
    {
        $first = $this->recorded('e1', 'SendMail', payload: 'first');
        $this->store->record([Publication::pending('e1', 'App\\OrderShipped', 'SendMail', 'second')]);
        $this->recorded('e1', 'Audit');
        $this->recorded('e2', 'SendMail');

        self::assertSame(['pending' => 3], $this->store->counts());
        self::assertSame('first', $this->find($first->id)?->payload);
    }

    #[Test]
    public function claimingQueuesWhatIsDueHighestPriorityFirstAndOnlyOnce(): void
    {
        $low = $this->recorded('e1', 'Newsletter', priority: 1);
        $high = $this->recorded('e2', 'ResetMail', priority: 9);
        $middle = $this->recorded('e3', 'Welcome', priority: 5);

        $claimed = $this->store->claim(2);

        self::assertSame([$high->id, $middle->id], array_map(static fn(Publication $one): string => $one->id, $claimed));
        self::assertSame([PublicationStatus::Queued, PublicationStatus::Queued], array_map(static fn(Publication $one): PublicationStatus => $one->status, $claimed));
        self::assertSame([9, 5], array_map(static fn(Publication $one): int => $one->priority, $claimed));
        self::assertSame([$low->id], array_map(static fn(Publication $one): string => $one->id, $this->store->claim(10)));
        self::assertSame([], $this->store->claim(10));
        self::assertSame([], $this->store->claim(0));
    }

    #[Test]
    public function aDelayedPublicationIsNotDueUntilItsDelayHasPassed(): void
    {
        $delayed = $this->recorded('e1', 'Welcome', delay: 3600);

        self::assertSame([], $this->store->claim(10));

        $this->elapse(3599);
        self::assertSame([], $this->store->claim(10));

        $this->elapse(2);
        self::assertSame([$delayed->id], array_map(static fn(Publication $one): string => $one->id, $this->store->claim(10)));
    }

    #[Test]
    public function onlyAQueuedPublicationCanBeStartedAndOnlyOnce(): void
    {
        $publication = $this->recorded('e1', 'SendMail', payload: '{"order":"o1"}');

        self::assertNull($this->store->start($publication->id), 'pending is not startable: the relay has not queued it');
        self::assertNull($this->store->start('no-such-id'));

        $this->store->claim(10);
        $started = $this->store->start($publication->id);

        self::assertNotNull($started);
        self::assertSame([PublicationStatus::Processing, 1, '{"order":"o1"}'], [$started->status, $started->attempts, $started->payload]);
        self::assertNull($this->store->start($publication->id), 'a second delivery of the same id starts nothing');
    }

    #[Test]
    public function completingClearsThePayloadAndEndsThePublication(): void
    {
        $publication = $this->started('e1', 'SendMail');

        $this->store->complete($publication->id);
        $done = $this->find($publication->id);

        self::assertNotNull($done);
        self::assertSame([PublicationStatus::Completed, '', 1], [$done->status, $done->payload, $done->attempts]);
        self::assertNotNull($done->completedAt);
        self::assertNull($done->leaseUntil);

        $this->elapse(86400);
        self::assertSame([], $this->store->claim(10));
        self::assertNull($this->store->start($publication->id));
        self::assertSame([], $this->store->stuck());
    }

    #[Test]
    public function aFailedAttemptWaitsLongerEachTimeBeforeItIsDueAgain(): void
    {
        $publication = $this->started('e1', 'SendMail');

        $this->store->fail($publication->id, new RuntimeException('smtp down'));
        $waiting = $this->find($publication->id);

        self::assertNotNull($waiting);
        self::assertSame([PublicationStatus::Pending, 1], [$waiting->status, $waiting->attempts]);
        self::assertSame('RuntimeException: smtp down', $waiting->lastError);
        self::assertNotSame('', $waiting->payload, 'the payload is kept for the next attempt');

        $this->elapse(59);
        self::assertSame([], $this->store->claim(10));
        $this->elapse(2);
        self::assertCount(1, $this->store->claim(10));

        self::assertSame(2, $this->store->start($publication->id)?->attempts);
        $this->store->fail($publication->id, new RuntimeException('smtp still down'));

        $this->elapse(299);
        self::assertSame([], $this->store->claim(10));
        $this->elapse(2);
        self::assertCount(1, $this->store->claim(10));
    }

    #[Test]
    public function aPermanentFailureIsNeverDueAgainUntilItIsRetriedByHand(): void
    {
        $publication = $this->started('e1', 'SendMail');

        $this->store->fail($publication->id, new PermanentFailure('no such address'), permanent: true);
        $this->elapse(86400);

        self::assertSame([], $this->store->claim(10));
        self::assertSame([$publication->id], array_map(static fn(Publication $one): string => $one->id, $this->store->failed()));
        self::assertSame(PermanentFailure::class . ': no such address', $this->store->failed()[0]->lastError);
        self::assertSame(['failed' => 1], $this->store->counts());

        self::assertFalse($this->store->retry('no-such-id'));
        self::assertTrue($this->store->retry($publication->id));
        self::assertFalse($this->store->retry($publication->id), 'it is no longer failed');

        $retried = $this->find($publication->id);

        self::assertNotNull($retried);
        self::assertSame([PublicationStatus::Pending, 0], [$retried->status, $retried->attempts]);
        self::assertNull($retried->lastError);
        self::assertSame([], $this->store->failed());
        self::assertCount(1, $this->store->claim(10));
    }

    #[Test]
    public function aQueuedPublicationNoWorkerTookIsQueuedAgainWhenItsLeaseRunsOut(): void
    {
        $publication = $this->recorded('e1', 'SendMail');
        $this->store->claim(10);

        $this->elapse(59);
        self::assertSame([], $this->store->claim(10));
        self::assertSame([], $this->store->stuck());

        $this->elapse(2);
        self::assertSame([$publication->id], array_map(static fn(Publication $one): string => $one->id, $this->store->stuck()));
        self::assertSame([$publication->id], array_map(static fn(Publication $one): string => $one->id, $this->store->claim(10)));
        self::assertSame([], $this->store->stuck());
    }

    #[Test]
    public function aRunWhoseWorkerDiedIsQueuedAgainAndKeepsItsAttempts(): void
    {
        $publication = $this->started('e1', 'SendMail');

        $this->elapse(299);
        self::assertSame([], $this->store->claim(10));

        $this->elapse(2);
        $again = $this->store->claim(10);

        self::assertSame([$publication->id], array_map(static fn(Publication $one): string => $one->id, $again));
        self::assertSame(1, $again[0]->attempts);
        self::assertSame(2, $this->store->start($publication->id)?->attempts);
    }

    #[Test]
    public function completingOrFailingAPublicationThatIsNotRunningChangesNothing(): void
    {
        $pending = $this->recorded('e1', 'SendMail', payload: 'kept');

        $this->store->complete($pending->id);
        $this->store->fail($pending->id, new RuntimeException('late'), permanent: true);
        $this->store->complete('no-such-id');

        self::assertSame([PublicationStatus::Pending, 'kept'], [$this->find($pending->id)?->status, $this->find($pending->id)?->payload]);
    }

    #[Test]
    public function pruningDeletesOnlyWhatCompletedLongEnoughAgo(): void
    {
        $old = $this->started('e1', 'SendMail');
        $this->store->complete($old->id);
        $this->elapse(7200);

        $recent = $this->started('e2', 'SendMail');
        $this->store->complete($recent->id);
        $failed = $this->started('e3', 'SendMail');
        $this->store->fail($failed->id, new RuntimeException('x'), permanent: true);
        $pending = $this->recorded('e4', 'SendMail');

        self::assertSame(1, $this->store->prune(3600));
        self::assertNull($this->find($old->id));
        self::assertNotNull($this->find($recent->id));
        self::assertNotNull($this->find($failed->id));
        self::assertNotNull($this->find($pending->id));
        self::assertSame(0, $this->store->prune(3600));
    }

    #[Test]
    public function theLastErrorIsBoundedAndSurvivesBrokenText(): void
    {
        $publication = $this->started('e1', 'SendMail');

        $this->store->fail($publication->id, new RuntimeException(str_repeat('é', 5000) . "\xC3\x28"), permanent: true);
        $error = (string) $this->find($publication->id)?->lastError;

        self::assertLessThanOrEqual(2000, strlen($error));
        self::assertTrue(mb_check_encoding($error, 'UTF-8'));
        self::assertStringStartsWith('RuntimeException: ééé', $error);
    }

    #[Test]
    public function countsSayHowManyStandAtEachStatus(): void
    {
        $this->recorded('e1', 'A');
        $this->recorded('e2', 'A');
        $this->store->claim(1);
        $done = $this->started('e3', 'A');
        $this->store->complete($done->id);

        $counts = $this->store->counts();
        ksort($counts);

        self::assertSame(['completed' => 1, 'pending' => 1, 'queued' => 1], $counts);
    }

    protected function recorded(string $eventId, string $listener, string $payload = '{}', int $priority = 0, int $delay = 0): Publication
    {
        $publication = Publication::pending($eventId, 'App\\OrderShipped', $listener, $payload, $priority, $delay);
        $this->store->record([$publication]);

        return $publication;
    }

    protected function started(string $eventId, string $listener): Publication
    {
        $publication = $this->recorded($eventId, $listener, '{"order":"o1"}', priority: 10);
        $this->store->claim(1);

        return $this->store->start($publication->id) ?? self::fail('The publication did not start.');
    }
}
