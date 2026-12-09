<?php

declare(strict_types=1);

/**
 * One change message in, the listeners of its table told — in time as a RowChanged, too late as
 * a RowLate, and every message settled with a line saying what became of it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Unit;

use DateTimeImmutable;
use PHPdot\Cdc\ChangeListeners;
use PHPdot\Cdc\Config\CdcConfig;
use PHPdot\Cdc\Drain;
use PHPdot\Cdc\Exception\InvalidConfigurationException;
use PHPdot\Cdc\RowChanged;
use PHPdot\Cdc\RowLate;
use PHPdot\Cdc\Tests\Support\Heard;
use PHPdot\Cdc\Tests\Support\Listeners\BreaksOnDelete;
use PHPdot\Cdc\Tests\Support\Listeners\CountsFolders;
use PHPdot\Cdc\Tests\Support\Listeners\HearsOnlyLate;
use PHPdot\Cdc\Tests\Support\Listeners\TellsPosts;
use PHPdot\Cdc\Tests\Support\Services;
use PHPdot\Cdc\Tests\Support\Written;
use PHPdot\Container\Context\ArrayContextProvider;
use PHPdot\Contracts\Logs\PendingLogInterface;
use PHPdot\Contracts\Logs\TraceKernelInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Logs\CoreTracer;
use PHPdot\Logs\ScopeManager;
use PHPdot\Logs\TraceKernel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class DrainTest extends TestCase
{
    private const string COMMITTED = '2026-12-05T22:13:55.156749Z';

    private Heard $heard;

    /**
     * @var list<array{string, array<string, mixed>}>
     */
    private array $logged = [];

    private DateTimeImmutable $now;

    private Written $written;

    protected function setUp(): void
    {
        $this->written = new Written();
        $this->heard = new Heard();
        $this->logged = [];
        $this->now = new DateTimeImmutable('2026-12-05T22:13:56Z');
    }

    #[Test]
    public function aPostsUpdateBecomesOneRowChanged(): void
    {
        $line = $this->drain()->take($this->message(), $this->now);

        self::assertSame('public.posts update → dispatched', $line);
        self::assertCount(1, $this->heard->changes);

        [$listener, $change] = $this->heard->changes[0];
        self::assertSame(TellsPosts::class, $listener);
        self::assertInstanceOf(RowChanged::class, $change);
        self::assertSame('public.posts', $change->table);
        self::assertSame('update', $change->action);
        self::assertSame('01a23ebe-4718-7c62-9bf1-0a67ff06236b', $change->record['id']);
        self::assertSame('2026-12-05T22:13:55.156749+00:00', $change->committed_at->format('Y-m-d\TH:i:s.uP'));
        self::assertSame([], $change->changes);
    }

    #[Test]
    public function anUpdateCarriesTheOldValuesOfWhatItChanged(): void
    {
        $this->drain()->take($this->message(['changes' => ['post_title' => 'Third post']]), $this->now);

        $change = $this->heard->changes[0][1];
        self::assertInstanceOf(RowChanged::class, $change);
        self::assertSame(['post_title' => 'Third post'], $change->changes);
    }

    #[Test]
    public function onlyAnUpdateCarriesChanges(): void
    {
        $this->drain()->take($this->message(['action' => 'insert', 'changes' => ['post_title' => 'ignored']]), $this->now);
        $this->drain()->take($this->message(['changes' => null]), $this->now);

        [$insert, $update] = [$this->heard->changes[0][1], $this->heard->changes[1][1]];
        self::assertInstanceOf(RowChanged::class, $insert);
        self::assertInstanceOf(RowChanged::class, $update);
        self::assertNull($insert->changes);
        self::assertNull($update->changes);
    }

    #[Test]
    public function aBackfillReadIsSkipped(): void
    {
        $line = $this->drain()->take($this->message(['action' => 'read']), $this->now);

        self::assertSame('public.posts read → backfill, skipped', $line);
        self::assertSame([], $this->heard->changes);
    }

    #[Test]
    public function whatIsNotAChangeIsRefusedWithItsReason(): void
    {
        $drain = $this->drain();

        self::assertSame('malformed: not a change message', $drain->take('not json', $this->now));
        self::assertSame('malformed: not a change message', $drain->take('"a string"', $this->now));
        self::assertSame('malformed: a field is missing', $drain->take($this->message(['record' => null]), $this->now));
        self::assertSame('malformed: a field is missing', $drain->take($this->message(['table' => null]), $this->now));
        self::assertSame('malformed: a field is missing', $drain->take($this->message(['committed_at' => null]), $this->now));
        self::assertSame('public.posts truncate → malformed: unknown action', $drain->take($this->message(['action' => 'truncate']), $this->now));
        self::assertSame('public.posts update → malformed: commit time tomorrow', $drain->take($this->message(['committed_at' => 'tomorrow']), $this->now));
        self::assertSame('public.posts update → malformed: commit time 2026-99-99T00:00:00Z', $drain->take($this->message(['committed_at' => '2026-99-99T00:00:00Z']), $this->now));
        self::assertSame([], $this->heard->changes);
    }

    #[Test]
    public function aChangeToATableNobodyListensToIsSkipped(): void
    {
        $line = $this->drain()->take($this->message(['table' => 'public.comments']), $this->now);

        self::assertSame('public.comments update → no listener, skipped', $line);
        self::assertSame([], $this->heard->changes);
    }

    #[Test]
    public function aListenerThatFailsCostsOnlyItselfAndIsLogged(): void
    {
        $drain = $this->drain();

        $line = $drain->take($this->message(['action' => 'delete']), $this->now);

        self::assertSame('public.posts delete → failed: the listener broke', $line);
        self::assertSame([TellsPosts::class], array_column($this->heard->changes, 0), 'the other listener of the change still heard it');
        self::assertCount(1, $this->logged);
        self::assertSame('cdc.change_lost', $this->logged[0][0]);
        self::assertSame(
            ['table' => 'public.posts', 'action' => 'delete', 'committed_at' => self::COMMITTED, 'listener' => BreaksOnDelete::class, 'exception' => 'RuntimeException', 'message' => 'the listener broke'],
            $this->logged[0][1],
        );

        self::assertSame('public.posts update → dispatched', $drain->take($this->message(), $this->now), 'the next message is taken');
    }

    #[Test]
    public function aChangeIsStillToldAsItWasUpToTheStaleLimit(): void
    {
        $line = $this->drain()->take($this->message(['table' => 'mail.messages']), new DateTimeImmutable('2026-12-05T22:14:55Z'));

        self::assertSame('mail.messages update → dispatched', $line);
        self::assertInstanceOf(RowChanged::class, $this->heard->changes[0][1]);
    }

    #[Test]
    public function aChangeOlderThanTheStaleLimitIsToldAsLateWithoutItsChanges(): void
    {
        $line = $this->drain()->take(
            $this->message(['table' => 'mail.messages', 'changes' => ['flags' => 1]]),
            new DateTimeImmutable('2026-12-05T22:14:56Z'),
        );

        self::assertSame('mail.messages update → stale, committed 2026-12-05T22:13:55.156749Z (61s ago), told as late', $line);

        [$listener, $change] = $this->heard->changes[0];
        self::assertSame(CountsFolders::class, $listener);
        self::assertInstanceOf(RowLate::class, $change);
        self::assertSame('mail.messages', $change->table);
        self::assertSame('01a23ebe-4718-7c62-9bf1-0a67ff06236b', $change->record['id']);
    }

    #[Test]
    public function aLateChangeGoesOnlyToListenersThatAcceptLateChanges(): void
    {
        $line = $this->drain()->take($this->message(), new DateTimeImmutable('2026-12-05T22:20:00Z'));

        self::assertStringEndsWith('told as late', $line);
        self::assertSame([HearsOnlyLate::class], array_column($this->heard->changes, 0));
    }

    #[Test]
    public function aLateChangeNobodyHearsLateIsSkipped(): void
    {
        $line = $this->drain()->take($this->message(['table' => 'mail.folders', 'action' => 'insert']), new DateTimeImmutable('2026-12-05T22:20:00Z'));

        self::assertSame('mail.folders insert → stale (365s), skipped', $line);
        self::assertSame([], $this->heard->changes);
    }

    #[Test]
    public function aRowToldLateIsNotToldAgainWithinTheCoalescingWindow(): void
    {
        $drain = $this->drain();
        $late = ['table' => 'mail.messages'];

        self::assertStringEndsWith('told as late', $drain->take($this->message($late), new DateTimeImmutable('2026-12-05T22:20:00Z')));
        self::assertSame('mail.messages update → stale (379s), told moments ago as it stands', $drain->take($this->message($late), new DateTimeImmutable('2026-12-05T22:20:14Z')));
        self::assertStringEndsWith('told as late', $drain->take($this->message($late), new DateTimeImmutable('2026-12-05T22:20:15Z')));

        self::assertCount(2, $this->heard->changes);
    }

    #[Test]
    public function anotherRowOfTheSameTableIsStillToldLate(): void
    {
        $drain = $this->drain();
        $at = new DateTimeImmutable('2026-12-05T22:20:00Z');

        $drain->take($this->message(['table' => 'mail.messages', 'record' => ['id' => 'a']]), $at);
        $drain->take($this->message(['table' => 'mail.messages', 'record' => ['id' => 'b']]), $at);
        $drain->take($this->message(['table' => 'mail.folders', 'record' => ['id' => 'a']]), $at);

        self::assertCount(3, $this->heard->changes);
    }

    #[Test]
    public function aRowThatJoinsTwoOthersIsKnownByTheIdsItJoins(): void
    {
        $drain = $this->drain();
        $at = new DateTimeImmutable('2026-12-05T22:20:00Z');
        $joins = static fn(string $message, string $tag): array => ['table' => 'mail.messages', 'record' => ['tag_id' => $tag, 'message_id' => $message, 'note' => 'x']];

        $drain->take($this->message($joins('m1', 't1')), $at);
        $again = $drain->take($this->message(['table' => 'mail.messages', 'record' => ['message_id' => 'm1', 'tag_id' => 't1']]), $at);
        $drain->take($this->message($joins('m1', 't2')), $at);

        self::assertStringEndsWith('told moments ago as it stands', $again);
        self::assertCount(2, $this->heard->changes);
    }

    #[Test]
    public function aChangeToldInTimeIsNeverCoalesced(): void
    {
        $drain = $this->drain();

        $drain->take($this->message(), $this->now);
        $drain->take($this->message(), $this->now);

        self::assertCount(2, $this->heard->changes);
    }

    #[Test]
    public function theStaleLimitAndTheWindowComeFromConfiguration(): void
    {
        $drain = $this->drain(new CdcConfig(staleAfterSeconds: 5, coalesceSeconds: 0));
        $at = new DateTimeImmutable('2026-12-05T22:14:01Z');

        $drain->take($this->message(['table' => 'mail.messages']), $at);
        $drain->take($this->message(['table' => 'mail.messages']), $at);

        self::assertCount(2, $this->heard->changes, 'a window of zero tells every late change');
        self::assertInstanceOf(RowLate::class, $this->heard->changes[0][1]);
    }

    #[Test]
    public function aConfigurationTheDrainCannotWorkWithIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        new CdcConfig(staleAfterSeconds: 0);
    }

    #[Test]
    public function rowsToldLateAreForgottenOnceTheirWindowPassedSoTheMapStaysBounded(): void
    {
        $drain = $this->drain();
        $first = new DateTimeImmutable('2026-12-05T22:20:00Z');

        for ($row = 0; $row <= 50001; $row++) {
            $drain->take($this->message(['table' => 'mail.messages', 'record' => ['id' => $row]]), $first);
        }

        $drain->take($this->message(['table' => 'mail.messages', 'record' => ['id' => 'after']]), new DateTimeImmutable('2026-12-05T22:21:00Z'));

        $told = new ReflectionProperty(Drain::class, 'told')->getValue($drain);
        self::assertIsArray($told);
        self::assertCount(1, $told);
    }

    #[Test]
    public function eachChangeToldIsItsOwnUnitOfWorkWithItsOwnTrace(): void
    {
        $drain = $this->traced();

        $drain->take($this->message(), $this->now);
        $drain->take($this->message(), $this->now);

        $spans = $this->records('span');

        self::assertSame(['cdc public.posts update', 'cdc public.posts update'], array_column($spans, 'name'));
        self::assertSame(['ok', 'ok'], array_column($spans, 'status'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $spans[0]['trace_id']);
        self::assertNotSame($spans[0]['trace_id'], $spans[1]['trace_id']);
    }

    #[Test]
    public function aMessageNobodyIsToldAboutOpensNoTrace(): void
    {
        $drain = $this->traced();

        $drain->take('not json', $this->now);
        $drain->take($this->message(['action' => 'read']), $this->now);
        $drain->take($this->message(['table' => 'public.comments']), $this->now);

        self::assertSame([], $this->records('span'));
    }

    #[Test]
    public function aListenerThatFailsIsLoggedInsideTheChangesTraceWhichEndsInError(): void
    {
        $drain = $this->traced();

        $line = $drain->take($this->message(['action' => 'delete']), $this->now);

        $spans = $this->records('span');
        $logs = $this->records('log');

        self::assertSame('public.posts delete → failed: the listener broke', $line);
        self::assertCount(1, $spans);
        self::assertSame('error', $spans[0]['status']);
        self::assertCount(1, $logs);
        self::assertSame($spans[0]['trace_id'], $logs[0]['trace_id']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function records(string $type): array
    {
        return array_values(array_filter($this->written->records, static fn(array $record): bool => $record['type'] === $type));
    }

    private function traced(): Drain
    {
        $scope = new ScopeManager(new ArrayContextProvider());

        return new Drain(
            new ChangeListeners([dirname(__DIR__) . '/Support/Listeners']),
            new Services([
                TellsPosts::class => new TellsPosts($this->heard),
                CountsFolders::class => new CountsFolders($this->heard),
                BreaksOnDelete::class => new BreaksOnDelete(),
                TraceKernelInterface::class => new TraceKernel($scope, $this->written),
            ]),
            new CoreTracer($scope, $this->written),
            new CdcConfig(),
        );
    }

    /**
     * @param array<string, mixed> $replace
     */
    private function message(array $replace = []): string
    {
        return json_encode(array_replace([
            'table' => 'public.posts',
            'action' => 'update',
            'record' => ['id' => '01a23ebe-4718-7c62-9bf1-0a67ff06236b', 'post_title' => 'Fourth post'],
            'changes' => [],
            'committed_at' => self::COMMITTED,
        ], $replace), JSON_THROW_ON_ERROR);
    }

    private function drain(CdcConfig $config = new CdcConfig()): Drain
    {
        $tracer = $this->createStub(TracerInterface::class);
        $tracer->method('channel')->willReturnSelf();
        $tracer->method('error')->willReturnCallback(function (string $message, array $context): PendingLogInterface {
            $this->logged[] = [$message, $context];

            return $this->createStub(PendingLogInterface::class);
        });

        return new Drain(
            new ChangeListeners([dirname(__DIR__) . '/Support/Listeners']),
            new Services([
                TellsPosts::class => new TellsPosts($this->heard),
                CountsFolders::class => new CountsFolders($this->heard),
                HearsOnlyLate::class => new HearsOnlyLate($this->heard),
                BreaksOnDelete::class => new BreaksOnDelete(),
            ]),
            $tracer,
            $config,
        );
    }
}
