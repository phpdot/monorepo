<?php

declare(strict_types=1);

/**
 * The database registry meets the registry contract on a real database.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Integration\Sessions;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Cli\InstallCommand;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Sessions\Contract\SessionRegistryInterface;
use PHPdot\Iam\Sessions\DatabaseSessionRegistry;
use PHPdot\Iam\Storage\IamSchema;
use PHPdot\Iam\Tests\Support\SessionRegistryContract;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

abstract class DatabaseSessionRegistryTestCase extends SessionRegistryContract
{
    private DatabaseConnection|null $connection = null;

    abstract protected function createConnection(): DatabaseConnection;

    protected function setting(string $name, string $default): string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    protected function registry(): SessionRegistryInterface
    {
        return new DatabaseSessionRegistry($this->database(), $this->clock, self::config());
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            while ($this->connection->transactionLevel() > 0) {
                $this->connection->rollBack();
            }

            new IamSchema($this->connection, self::config())->drop();
        }
    }

    #[Test]
    public function openingJoinsTheCallersTransaction(): void
    {
        $registry = $this->registry();
        $database = $this->database();

        $database->beginTransaction();
        $undone = $registry->open('ada', 'user', self::laptop(), 'token-1', 'password', 3600);
        $database->rollBack();

        self::assertNull($registry->find($undone), 'the caller decided the sign-in did not happen');

        $kept = $database->transaction(static fn(): string => $registry->open('ada', 'user', self::laptop(), 'token-2', 'password', 3600));

        self::assertNotNull($registry->find($kept));
    }

    #[Test]
    public function theInstallCommandCreatesTheTablesAndRunsTwiceHarmlessly(): void
    {
        $database = $this->database();
        $schema = new IamSchema($database, self::config());
        $schema->drop();

        self::assertFalse($schema->installed());

        $app = new Application('iam test', '0.1.0');
        $app->setAutoExit(false);
        $app->addCommands([new InstallCommand($database, self::config())]);

        self::assertSame(0, $app->run(new StringInput('iam:install'), new BufferedOutput()));
        self::assertTrue($schema->installed());

        $columns = $database->schema()->getColumnListing(self::config()->tablePrefix . 'sessions');

        self::assertContains('agent', $columns);
        self::assertNotContains('device_label', $columns, 'a device is read from its agent, never stored as a sentence');

        $id = $this->registry()->open('ada', 'user', self::laptop(), 'token-1', 'password', 3600);

        self::assertSame(0, $app->run(new StringInput('iam:install'), new BufferedOutput()));
        self::assertNotNull($this->registry()->find($id));
    }

    private function database(): DatabaseConnection
    {
        if ($this->connection !== null) {
            return $this->connection;
        }

        try {
            $connection = $this->createConnection();
            $connection->select('SELECT 1');
        } catch (Throwable $unreachable) {
            if (getenv('DB_TESTS_REQUIRED') === '1') {
                self::fail('database unreachable: ' . $unreachable->getMessage());
            }

            self::markTestSkipped('database unreachable: ' . $unreachable->getMessage());
        }

        $schema = new IamSchema($connection, self::config());
        $schema->drop();
        $schema->install();

        return $this->connection = $connection;
    }

    private static function config(): IamConfig
    {
        return new IamConfig(tablePrefix: 'iam_test_');
    }
}
