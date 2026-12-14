<?php

declare(strict_types=1);

/**
 * One change message in, the listeners of its table told with a RowChanged, and every message
 * settled with a line saying what became of it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Unit;

use PHPdot\Cdc\ChangeListeners;
use PHPdot\Cdc\Config\CdcConfig;
use PHPdot\Cdc\Drain;
use PHPdot\Cdc\RowChanged;
use PHPdot\Cdc\Tests\Support\Heard;
use PHPdot\Cdc\Tests\Support\Listeners\BreaksOnDelete;
use PHPdot\Cdc\Tests\Support\Listeners\CountsFolders;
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

final class DrainTest extends TestCase
{
    private const string COMMITTED = '2026-12-05T22:13:55.156749Z';

    private Heard $heard;

    /**
     * @var list<array{string, array<string, mixed>}>
     */
    private array $logged = [];

    private Written $written;

    protected function setUp(): void
    {
        $this->written = new Written();
        $this->heard = new Heard();
        $this->logged = [];
    }

    #[Test]
    public function aPostsUpdateBecomesOneRowChanged(): void
    {
        $line = $this->drain()->take($this->message());

        self::assertSame('public.posts update → dispatched', $line);
        self::assertCount(1, $this->heard->changes);

        [$listener, $change] = $this->heard->changes[0];
        self::assertSame(TellsPosts::class, $listener);
        self::assertInstanceOf(RowChanged::class, $change);
        self::assertSame('public.posts', $change->table);
        self::assertSame('update', $change->action);
        self::assertSame('01a23ebe-4718-7c62-9bf1-0a67ff06236b', $change->record['id']);
        self::assertSame('2026-12-05T22:13:55.156749Z', $change->committed_at, 'an instant, as every DTO carries one');
        self::assertSame([], $change->changes);
    }

    #[Test]
    public function anUpdateCarriesTheOldValuesOfWhatItChanged(): void
    {
        $this->drain()->take($this->message(['changes' => ['post_title' => 'Third post']]));

        $change = $this->heard->changes[0][1];
        self::assertInstanceOf(RowChanged::class, $change);
        self::assertSame(['post_title' => 'Third post'], $change->changes);
    }

    #[Test]
    public function onlyAnUpdateCarriesChanges(): void
    {
        $this->drain()->take($this->message(['action' => 'insert', 'changes' => ['post_title' => 'ignored']]));
        $this->drain()->take($this->message(['changes' => null]));

        [$insert, $update] = [$this->heard->changes[0][1], $this->heard->changes[1][1]];
        self::assertInstanceOf(RowChanged::class, $insert);
        self::assertInstanceOf(RowChanged::class, $update);
        self::assertNull($insert->changes);
        self::assertNull($update->changes);
    }

    #[Test]
    public function aBackfillReadIsSkipped(): void
    {
        $line = $this->drain()->take($this->message(['action' => 'read']));

        self::assertSame('public.posts read → backfill, skipped', $line);
        self::assertSame([], $this->heard->changes);
    }

    #[Test]
    public function whatIsNotAChangeIsRefusedWithItsReason(): void
    {
        $drain = $this->drain();

        self::assertSame('malformed: not a change message', $drain->take('not json'));
        self::assertSame('malformed: not a change message', $drain->take('"a string"'));
        self::assertSame('malformed: a field is missing', $drain->take($this->message(['record' => null])));
        self::assertSame('malformed: a field is missing', $drain->take($this->message(['table' => null])));
        self::assertSame('malformed: a field is missing', $drain->take($this->message(['committed_at' => null])));
        self::assertSame('public.posts truncate → malformed: unknown action', $drain->take($this->message(['action' => 'truncate'])));
        self::assertSame('public.posts update → malformed: commit time tomorrow', $drain->take($this->message(['committed_at' => 'tomorrow'])));
        self::assertSame('public.posts update → malformed: commit time 2026-99-99T00:00:00Z', $drain->take($this->message(['committed_at' => '2026-99-99T00:00:00Z'])));
        self::assertSame([], $this->heard->changes);
    }

    #[Test]
    public function aChangeToATableNobodyListensToIsSkipped(): void
    {
        $line = $this->drain()->take($this->message(['table' => 'public.comments']));

        self::assertSame('public.comments update → no listener, skipped', $line);
        self::assertSame([], $this->heard->changes);
    }

    #[Test]
    public function aListenerThatFailsCostsOnlyItselfAndIsLogged(): void
    {
        $drain = $this->drain();

        $line = $drain->take($this->message(['action' => 'delete']));

        self::assertSame('public.posts delete → failed: the listener broke', $line);
        self::assertSame([TellsPosts::class], array_column($this->heard->changes, 0), 'the other listener of the change still heard it');
        self::assertCount(1, $this->logged);
        self::assertSame('cdc.change_lost', $this->logged[0][0]);
        self::assertSame(
            ['table' => 'public.posts', 'action' => 'delete', 'committed_at' => self::COMMITTED, 'listener' => BreaksOnDelete::class, 'exception' => 'RuntimeException', 'message' => 'the listener broke'],
            $this->logged[0][1],
        );

        self::assertSame('public.posts update → dispatched', $drain->take($this->message()), 'the next message is taken');
    }

    #[Test]
    public function aChangeThatArrivesLongAfterItsCommitIsStillToldWithItsChanges(): void
    {
        $line = $this->drain()->take($this->message(['table' => 'mail.messages', 'changes' => ['flags' => 1], 'committed_at' => '2020-01-01T00:00:00Z']));

        self::assertSame('mail.messages update → dispatched', $line);

        [$listener, $change] = $this->heard->changes[0];
        self::assertSame(CountsFolders::class, $listener);
        self::assertSame(['flags' => 1], $change->changes);
        self::assertSame('2020-01-01T00:00:00.000000Z', $change->committed_at);
    }

    #[Test]
    public function theSameRowChangedTwiceIsToldTwice(): void
    {
        $drain = $this->drain();

        $drain->take($this->message());
        $drain->take($this->message());

        self::assertCount(2, $this->heard->changes);
    }

    #[Test]
    public function eachChangeToldIsItsOwnUnitOfWorkWithItsOwnTrace(): void
    {
        $drain = $this->traced();

        $drain->take($this->message());
        $drain->take($this->message());

        $spans = $this->records('span');

        self::assertSame(['cdc public.posts update', 'cdc public.posts update'], array_column($spans, 'name'));
        self::assertSame(['ok', 'ok'], array_column($spans, 'status'));
        self::assertIsString($spans[0]['trace_id']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $spans[0]['trace_id']);
        self::assertNotSame($spans[0]['trace_id'], $spans[1]['trace_id']);
    }

    #[Test]
    public function aMessageNobodyIsToldAboutOpensNoTrace(): void
    {
        $drain = $this->traced();

        $drain->take('not json');
        $drain->take($this->message(['action' => 'read']));
        $drain->take($this->message(['table' => 'public.comments']));

        self::assertSame([], $this->records('span'));
    }

    #[Test]
    public function aListenerThatFailsIsLoggedInsideTheChangesTraceWhichEndsInError(): void
    {
        $drain = $this->traced();

        $line = $drain->take($this->message(['action' => 'delete']));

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
            new ChangeListeners(new CdcConfig([dirname(__DIR__) . '/Support/Listeners'])),
            new Services([
                TellsPosts::class => new TellsPosts($this->heard),
                CountsFolders::class => new CountsFolders($this->heard),
                BreaksOnDelete::class => new BreaksOnDelete(),
                TraceKernelInterface::class => new TraceKernel($scope, $this->written),
            ]),
            new CoreTracer($scope, $this->written),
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

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $message, array $context): PendingLogInterface
    {
        $this->logged[] = [$message, $context];

        return self::createStub(PendingLogInterface::class);
    }

    private function drain(): Drain
    {
        $tracer = self::createStub(TracerInterface::class);
        $tracer->method('channel')->willReturnSelf();
        $tracer->method('error')->willReturnCallback($this->log(...));

        return new Drain(
            new ChangeListeners(new CdcConfig([dirname(__DIR__) . '/Support/Listeners'])),
            new Services([
                TellsPosts::class => new TellsPosts($this->heard),
                CountsFolders::class => new CountsFolders($this->heard),
                BreaksOnDelete::class => new BreaksOnDelete(),
            ]),
            $tracer,
        );
    }
}
