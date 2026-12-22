<?php

declare(strict_types=1);

/**
 * The events commands, run as a console application over a throwaway SQLite database: an event
 * dispatched in a transaction is relayed, worked, listed when it fails, retried and pruned.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Tests\Integration\Console;

use PHPdot\Container\Context\ArrayContextProvider;
use PHPdot\Contracts\Event\Envelope;
use PHPdot\Contracts\Event\EventSerializerInterface;
use PHPdot\Contracts\Event\PermanentFailure;
use PHPdot\Contracts\Event\PublicationRecorderInterface;
use PHPdot\Contracts\Event\PublicationStoreInterface;
use PHPdot\Contracts\Logs\WriterInterface;
use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Migration\Migration;
use PHPdot\Database\Migration\MigrationFiles;
use PHPdot\Database\Migration\MigrationWriter;
use PHPdot\Event\EventDispatcher;
use PHPdot\Event\EventSerializer;
use PHPdot\Event\ListenerProvider;
use PHPdot\EventOutbox\Cli\FailedCommand;
use PHPdot\EventOutbox\Cli\MigrationCommand;
use PHPdot\EventOutbox\Cli\MonitorCommand;
use PHPdot\EventOutbox\Cli\PruneCommand;
use PHPdot\EventOutbox\Cli\RelayCommand;
use PHPdot\EventOutbox\Cli\RetryCommand;
use PHPdot\EventOutbox\Cli\WorkCommand;
use PHPdot\EventOutbox\Config\EventOutboxConfig;
use PHPdot\EventOutbox\Relay;
use PHPdot\EventOutbox\Store\DatabasePublicationStore;
use PHPdot\EventOutbox\Store\OutboxMigration;
use PHPdot\EventOutbox\Tests\Support\AccountChanged;
use PHPdot\EventOutbox\Tests\Support\ArrayTransport;
use PHPdot\EventOutbox\Tests\Support\CountingListener;
use PHPdot\EventOutbox\Tests\Support\Services;
use PHPdot\EventOutbox\Tests\Support\TemporaryProject;
use PHPdot\EventOutbox\Worker;
use PHPdot\Logs\CoreTracer;
use PHPdot\Logs\ScopeManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class CommandsTest extends TestCase
{
    private DatabaseConnection $connection;

    private DatabasePublicationStore $store;

    private ArrayTransport $transport;

    private CountingListener $listener;

    private EventDispatcher $dispatcher;

    private Application $app;

    private TemporaryProject $project;

    protected function setUp(): void
    {
        $config = new EventOutboxConfig(backoffSeconds: [0]);
        $serializer = new EventSerializer(null);
        $listeners = new ListenerProvider();
        $listeners->addListener(AccountChanged::class, CountingListener::class, async: true, attempts: 2);

        $this->connection = new DatabaseConnection(new SqliteConfig(database: ':memory:'));
        $this->project = new TemporaryProject();
        $this->store = new DatabasePublicationStore($this->connection, $config);
        $this->transport = new ArrayTransport();
        $this->listener = new CountingListener();

        $services = new Services([
            CountingListener::class => $this->listener,
            PublicationStoreInterface::class => $this->store,
            PublicationRecorderInterface::class => $this->store,
            EventSerializerInterface::class => $serializer,
        ]);

        $writer = new class implements WriterInterface {
            public function write(array $record): void {}
        };

        $this->dispatcher = new EventDispatcher($listeners, $services, new CoreTracer(new ScopeManager(new ArrayContextProvider()), $writer));

        $this->app = new Application('events test', '0.1.0');
        $this->app->setAutoExit(false);
        $this->app->addCommands([
            new MigrationCommand(new MigrationWriter($this->project), $config),
            new RelayCommand(new Relay($this->store, $this->transport, $config), $config),
            new WorkCommand($this->transport, new Worker($this->store, $serializer, $listeners, $services)),
            new FailedCommand($this->store),
            new RetryCommand($this->store),
            new PruneCommand($this->store, $config),
            new MonitorCommand($this->store),
        ]);

        self::assertSame(0, $this->console('events:migration')[0]);
        self::assertFalse($this->connection->schema()->hasTable($config->table), 'the command never touches the database');

        [$exit, $said] = $this->console('events:migration');
        $written = new MigrationFiles()->under($this->project->get('database') . '/migrations');
        $file = (string) reset($written);

        self::assertSame(0, $exit);
        self::assertCount(1, $written, 'a second run writes nothing');
        self::assertStringContainsString('Already there: ' . $file, $said);
        self::assertStringEndsWith('_' . OutboxMigration::NAME . '.php', $file);
        self::assertSame(OutboxMigration::source($config), file_get_contents($file));

        $migration = require $file;
        self::assertInstanceOf(Migration::class, $migration);
        $migration->up($this->connection->schema());
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    #[Test]
    public function anEventDispatchedInACommittedTransactionReachesItsListenerOnce(): void
    {
        $this->connection->transaction(fn(): object => $this->dispatcher->dispatch($this->changed('user-1')));

        self::assertSame(0, $this->listener->calls, 'never during the request');
        self::assertSame([0, "Relayed 1.\n"], $this->trimmed('events:relay'));
        self::assertSame(0, $this->console('events:work')[0]);
        self::assertSame(1, $this->listener->calls);
        self::assertSame([0, "Relayed 0.\n"], $this->trimmed('events:relay'));
        self::assertSame(0, $this->console('events:monitor')[0]);
        self::assertSame(['completed' => 1], $this->store->counts());
    }

    #[Test]
    public function anEventDispatchedInATransactionThatRollsBackNeverReachesItsListener(): void
    {
        try {
            $this->connection->transaction(function (): never {
                $this->dispatcher->dispatch($this->changed('user-1'));

                throw new RuntimeException('the password change failed');
            });
        } catch (RuntimeException) {
            self::assertSame([0, "Relayed 0.\n"], $this->trimmed('events:relay'));
        }

        $this->console('events:work');

        self::assertSame(0, $this->listener->calls);
        self::assertSame([], $this->store->counts());
    }

    #[Test]
    public function aFailedPublicationIsListedThenRetriedAndPruned(): void
    {
        $this->listener->fails = new PermanentFailure('no such address');
        $this->dispatcher->dispatch($this->changed('user-1'));
        $this->console('events:relay');
        $this->console('events:work');

        [$exit, $listing] = $this->console('events:failed');
        $id = $this->store->failed()[0]->id;

        self::assertSame(0, $exit);
        self::assertStringContainsString($id, $listing);
        self::assertStringContainsString('no such address', $listing);
        self::assertSame(1, $this->console('events:monitor')[0], 'a failed publication makes the monitor exit 1');

        self::assertSame(1, $this->console('events:retry')[0]);
        self::assertSame(1, $this->console('events:retry no-such-id')[0]);
        self::assertSame(0, $this->console("events:retry {$id}")[0]);

        $this->listener->fails = null;
        $this->console('events:relay');
        $this->console('events:work');

        self::assertSame(2, $this->listener->calls);
        self::assertStringContainsString('No failed publications.', $this->console('events:failed')[1]);
        self::assertStringContainsString('Pruned 0 completed (30-day retention).', $this->console('events:prune')[1]);
        self::assertStringContainsString('Pruned 1 completed (0-day retention).', $this->console('events:prune --days=0')[1]);
        self::assertSame([], $this->store->counts());
    }

    #[Test]
    public function retryAllBringsBackEveryFailedPublication(): void
    {
        $this->listener->fails = new PermanentFailure('no such address');

        foreach (['user-1', 'user-2', 'user-3'] as $user) {
            $this->dispatcher->dispatch($this->changed($user));
        }

        $this->console('events:relay');
        $this->console('events:work');

        self::assertSame(['failed' => 3], $this->store->counts());
        self::assertStringContainsString('Retrying 3.', $this->console('events:retry --all')[1]);
        self::assertSame(['pending' => 3], $this->store->counts());
    }

    #[Test]
    public function aNumberThatIsNotOneIsRefused(): void
    {
        self::assertSame(1, $this->console('events:prune --days=soon')[0]);
        self::assertSame(1, $this->console('events:failed --limit=0')[0]);
        self::assertSame(1, $this->console('events:relay --interval=-5')[0]);
    }

    #[Test]
    public function aRelayPassThatFailsIsReportedAndLosesNothing(): void
    {
        $this->dispatcher->dispatch($this->changed('user-1'));
        $this->transport->refuseAfter = 0;

        [$exit, $said] = $this->console('events:relay');

        self::assertSame(1, $exit);
        self::assertStringContainsString('pass failed: broker unreachable', $said);
        self::assertSame(['queued' => 1], $this->store->counts());
    }

    private function changed(string $user): AccountChanged
    {
        return new AccountChanged(Envelope::seal('2026-12-08 10:00:00+00', null, $user, '00-trace'), $user);
    }

    /**
     * @return array{int, string}
     */
    private function console(string $commandLine): array
    {
        $output = new BufferedOutput();
        $exit = $this->app->run(new StringInput($commandLine), $output);

        return [$exit, $output->fetch()];
    }

    #[Test]
    public function relayingMakesOnePassUnlessToldToWatch(): void
    {
        $options = array_keys($this->app->find('events:relay')->getDefinition()->getOptions());

        self::assertContains('watch', $options);
        self::assertNotContains('once', $options);
        self::assertSame(1, $this->console('events:relay --once')[0], 'the old flag is refused, not silently ignored');
    }

    /**
     * @return array{int, string}
     */
    private function trimmed(string $commandLine): array
    {
        [$exit, $said] = $this->console($commandLine);

        return [$exit, ltrim(preg_replace('/^[^A-Za-z]*/', '', trim($said)) . "\n")];
    }
}
