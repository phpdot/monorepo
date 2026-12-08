<?php

declare(strict_types=1);

/**
 * The second-factor store against a real database: one app per identity, a time step taken
 * once, a backup code spent once.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Integration\SecondStep;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Exception\QueryException;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\SecondStep\DatabaseSecondFactorStore;
use PHPdot\Iam\Storage\IamSchema;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

abstract class SecondFactorStoreTestCase extends TestCase
{
    private const int NOW = 1_800_000_000;

    private DatabaseConnection|null $connection = null;

    private DatabaseSecondFactorStore $store;

    abstract protected function createConnection(): DatabaseConnection;

    protected function setting(string $name, string $default): string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    protected function setUp(): void
    {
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

        $this->connection = $connection;
        $this->store = new DatabaseSecondFactorStore($connection, self::config());
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            new IamSchema($this->connection, self::config())->drop();
        }
    }

    #[Test]
    public function installingAgainAddsTheTablesToASchemaThatHadOnlyTheOlderOnes(): void
    {
        $connection = $this->connection;
        self::assertNotNull($connection);

        $connection->schema()->dropIfExists('iam_test_totp');
        $connection->schema()->dropIfExists('iam_test_backup_codes');
        $schema = new IamSchema($connection, self::config());

        self::assertFalse($schema->installed());

        $schema->install();

        self::assertTrue($schema->installed());
        self::assertTrue($this->store->begin('ada', 'user', 'sealed-1', self::NOW));
    }

    #[Test]
    public function anAppWaitsForItsFirstCodeAndOnlyOneLivesPerIdentity(): void
    {
        self::assertNull($this->store->sealed('ada', 'user', false));
        self::assertFalse($this->store->state('ada', 'user')->on());

        self::assertTrue($this->store->begin('ada', 'user', 'sealed-1', self::NOW));
        self::assertSame('sealed-1', $this->store->sealed('ada', 'user', false));
        self::assertNull($this->store->sealed('ada', 'user', true), 'a waiting app is not on');
        self::assertFalse($this->store->state('ada', 'user')->on());

        self::assertTrue($this->store->begin('ada', 'user', 'sealed-2', self::NOW + 1), 'beginning again drops the one that waited');
        self::assertSame('sealed-2', $this->store->sealed('ada', 'user', false));
        self::assertSame(1, $this->rows('iam_test_totp', 'deleted_at IS NULL'));

        self::assertFalse($this->store->take('ada', 'user', 100, false, self::NOW + 2), 'a waiting app answers no sign-in');
        self::assertTrue($this->store->take('ada', 'user', 100, true, self::NOW + 2));

        $state = $this->store->state('ada', 'user');

        self::assertSame([true, self::NOW + 2, true], [$state->on(), $state->appSince, $state->appUsed]);
        self::assertSame('sealed-2', $this->store->sealed('ada', 'user', true));
        self::assertNull($this->store->sealed('ada', 'user', false));
        self::assertFalse($this->store->begin('ada', 'user', 'sealed-3', self::NOW + 3), 'an app is already on');
        self::assertSame('sealed-2', $this->store->sealed('ada', 'user', true));
    }

    #[Test]
    public function theDatabaseItselfAllowsOneLivingAppPerIdentity(): void
    {
        $connection = $this->connection;
        self::assertNotNull($connection);

        $this->store->begin('ada', 'user', 'sealed-1', self::NOW);
        $key = $connection->selectOne('SELECT live_key FROM iam_test_totp')['live_key'] ?? null;

        self::assertSame(hash('sha256', "user\0ada"), $key);

        try {
            $connection->affectingStatement(
                'INSERT INTO iam_test_totp (id, identity_id, identity_type, live_key, secret, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [str_repeat('a', 32), 'ada', 'user', $key, 'sealed-2', self::NOW],
            );
            self::fail('two requests beginning at once would both have kept an app');
        } catch (QueryException) {
            self::assertSame('sealed-1', $this->store->sealed('ada', 'user', false));
        }

        $this->store->remove('ada', 'user', self::NOW);
        $this->store->begin('ada', 'user', 'sealed-3', self::NOW);
        $this->store->remove('ada', 'user', self::NOW);

        self::assertSame(2, $this->rows('iam_test_totp', 'live_key IS NULL'), 'removed apps stay on record, and never collide');
    }

    #[Test]
    public function aBrokenDatabaseIsNeverReportedAsAnAppAlreadyOn(): void
    {
        $this->connection?->schema()->dropIfExists('iam_test_totp');

        $this->expectException(QueryException::class);

        $this->store->begin('ada', 'user', 'sealed-1', self::NOW);
    }

    #[Test]
    public function aTimeStepIsTakenOnceAndNoEarlierOneAfterIt(): void
    {
        $this->store->begin('ada', 'user', 'sealed', self::NOW);
        $this->store->take('ada', 'user', 100, true, self::NOW);

        self::assertFalse($this->store->take('ada', 'user', 101, true, self::NOW), 'it is no longer waiting');
        self::assertFalse($this->store->take('ada', 'user', 100, false, self::NOW), 'the same step again');
        self::assertFalse($this->store->take('ada', 'user', 99, false, self::NOW), 'an earlier one');
        self::assertTrue($this->store->take('ada', 'user', 101, false, self::NOW));
        self::assertFalse($this->store->take('ada', 'user', 101, false, self::NOW));
        self::assertSame(self::NOW, $this->store->state('ada', 'user')->appSince, 'confirmed once');
        self::assertFalse($this->store->take('bob', 'user', 500, false, self::NOW));
    }

    #[Test]
    public function removingEndsTheAppAndANewOneMayBegin(): void
    {
        self::assertFalse($this->store->remove('ada', 'user', self::NOW));

        $this->store->begin('ada', 'user', 'sealed-1', self::NOW);
        $this->store->take('ada', 'user', 100, true, self::NOW);

        self::assertTrue($this->store->remove('ada', 'user', self::NOW + 5));
        self::assertFalse($this->store->state('ada', 'user')->on());
        self::assertNull($this->store->sealed('ada', 'user', true));
        self::assertFalse($this->store->take('ada', 'user', 200, false, self::NOW + 5));
        self::assertFalse($this->store->remove('ada', 'user', self::NOW + 6));
        self::assertTrue($this->store->begin('ada', 'user', 'sealed-2', self::NOW + 7));
        self::assertTrue($this->store->take('ada', 'user', 100, true, self::NOW + 7), 'a new app starts its own steps');
    }

    #[Test]
    public function anIdentityIsMatchedExactly(): void
    {
        $this->store->begin('ada', 'user', 'sealed-ada', self::NOW);
        $this->store->take('ada', 'user', 100, true, self::NOW);
        $this->store->replaceCodes('ada', 'user', ['hash-a'], self::NOW);

        foreach ([['Ada', 'user'], ['ada ', 'user'], ['ada', 'admin'], ['ad', 'auser']] as [$id, $type]) {
            self::assertNull($this->store->sealed($id, $type, true), "{$type}:{$id}");
            self::assertFalse($this->store->state($id, $type)->on());
            self::assertSame([], $this->store->liveCodes($id, $type));
            self::assertFalse($this->store->take($id, $type, 200, false, self::NOW));
            self::assertFalse($this->store->remove($id, $type, self::NOW));
            self::assertTrue($this->store->begin($id, $type, 'sealed-other', self::NOW), 'someone else may have their own');
            $this->store->remove($id, $type, self::NOW);
        }

        self::assertSame('sealed-ada', $this->store->sealed('ada', 'user', true));
    }

    #[Test]
    public function aBackupCodeIsSpentOnceAndANewBatchEndsTheOld(): void
    {
        $this->store->replaceCodes('ada', 'user', ['hash-1', 'hash-2', 'hash-3'], self::NOW);
        $this->store->replaceCodes('bob', 'user', ['hash-9'], self::NOW);

        $codes = $this->store->liveCodes('ada', 'user');

        self::assertSame(['hash-1', 'hash-2', 'hash-3'], $this->hashes('ada'));
        self::assertSame(3, $this->store->state('ada', 'user')->codes);

        $first = (string) array_search('hash-1', $codes, true);

        self::assertTrue($this->store->spendCode($first, self::NOW + 1));
        self::assertFalse($this->store->spendCode($first, self::NOW + 2), 'only once');
        self::assertFalse($this->store->spendCode('no-such-code', self::NOW + 2));
        self::assertSame(['hash-2', 'hash-3'], $this->hashes('ada'));

        $second = (string) array_search('hash-2', $this->store->liveCodes('ada', 'user'), true);
        $this->store->replaceCodes('ada', 'user', ['hash-4', 'hash-5'], self::NOW + 3);

        self::assertFalse($this->store->spendCode($second, self::NOW + 4), 'the old batch ended');
        self::assertSame(['hash-4', 'hash-5'], $this->hashes('ada'));
        self::assertSame(1, $this->rows('iam_test_backup_codes', 'used_at IS NOT NULL'), 'a used code stays on record');

        $this->store->revokeCodes('ada', 'user', self::NOW + 5);

        self::assertSame(0, $this->store->state('ada', 'user')->codes);
        self::assertSame(['hash-9'], $this->hashes('bob'), 'nobody else is touched');
    }

    /**
     * @return list<string>
     */
    private function hashes(string $identityId): array
    {
        $hashes = array_values($this->store->liveCodes($identityId, 'user'));
        sort($hashes);

        return $hashes;
    }

    private function rows(string $table, string $where): int
    {
        $found = $this->connection?->selectOne("SELECT count(*) AS n FROM {$table} WHERE {$where}")['n'] ?? 0;

        return is_numeric($found) ? (int) $found : 0;
    }

    private static function config(): IamConfig
    {
        return new IamConfig(tablePrefix: 'iam_test_');
    }
}
