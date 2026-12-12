<?php

declare(strict_types=1);

/**
 * The passkey store against a real database: a credential has one holder, its counter never
 * goes back, and the last passkey can be made to stay.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Integration\Passkeys;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Passkeys\DatabasePasskeyStore;
use PHPdot\Iam\Passkeys\HeldPasskey;
use PHPdot\Iam\Tests\Support\IamTables;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

abstract class PasskeyStoreTestCase extends TestCase
{
    private const int NOW = 1_800_000_000;

    private DatabaseConnection|null $connection = null;

    private DatabasePasskeyStore $store;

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

        $schema = new IamTables($connection, self::config());
        $schema->drop();
        $schema->create();

        $this->connection = $connection;
        $this->store = new DatabasePasskeyStore($connection, self::config());
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            new IamTables($this->connection, self::config())->drop();
        }
    }

    #[Test]
    public function aCredentialHasOneHolderUntilItIsRemoved(): void
    {
        $id = $this->store->add('ada', 'user', 'credential-one', '{"counter":0}', 0, 'A laptop', self::NOW);

        self::assertNotNull($id);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $id);
        self::assertNull($this->store->add('bob', 'user', 'credential-one', '{"counter":0}', 0, 'Stolen', self::NOW), 'held already');
        self::assertNull($this->store->add('ada', 'user', 'credential-one', '{"counter":0}', 0, 'Again', self::NOW));
        self::assertSame(['id' => $id, 'identityId' => 'ada', 'identityType' => 'user', 'record' => '{"counter":0}'], $this->store->found('credential-one'));
        self::assertNull($this->store->found('Credential-one'), 'a credential is matched exactly');
        self::assertNull($this->store->found('credential-two'));

        self::assertTrue($this->store->remove('ada', 'user', $id, self::NOW + 1, false));
        self::assertNull($this->store->found('credential-one'), 'a removed passkey stands for nobody');
        self::assertFalse($this->store->advance('credential-one', '{"counter":1}', 1, self::NOW + 2));

        $again = $this->store->add('bob', 'user', 'credential-one', '{"counter":0}', 0, 'Bought used', self::NOW + 3);

        self::assertNotNull($again);
        self::assertSame('bob', $this->store->found('credential-one')['identityId'] ?? null);
    }

    #[Test]
    public function aCounterNeverGoesBackAndOneThatStaysAtZeroPasses(): void
    {
        $this->store->add('ada', 'user', 'counting', '{"counter":5}', 5, 'A key', self::NOW);
        $this->store->add('ada', 'user', 'synced', '{"counter":0}', 0, 'A phone', self::NOW + 1);

        self::assertNull($this->store->held('ada', 'user')[0]->usedAt);
        self::assertTrue($this->store->advance('counting', '{"counter":6}', 6, self::NOW + 10));
        self::assertFalse($this->store->advance('counting', '{"counter":6}', 6, self::NOW + 11), 'the same counter again');
        self::assertFalse($this->store->advance('counting', '{"counter":2}', 2, self::NOW + 12));
        self::assertFalse($this->store->advance('counting', '{"counter":0}', 0, self::NOW + 13));
        self::assertSame('{"counter":6}', $this->store->found('counting')['record'] ?? null, 'nothing is kept from an answer that went back');
        self::assertSame(self::NOW + 10, $this->store->held('ada', 'user')[0]->usedAt);

        self::assertTrue($this->store->advance('synced', '{"counter":0,"backupStatus":true}', 0, self::NOW + 20));
        self::assertTrue($this->store->advance('synced', '{"counter":0,"backupStatus":true}', 0, self::NOW + 21), 'an authenticator that keeps no counter');
        self::assertTrue($this->store->held('ada', 'user')[1]->synced);
        self::assertFalse($this->store->held('ada', 'user')[0]->synced);
    }

    #[Test]
    public function passkeysAreListedRenamedAndRemovedByTheirHolderAlone(): void
    {
        $first = (string) $this->store->add('ada', 'user', 'one', '{"counter":0}', 0, 'A laptop', self::NOW);
        $second = (string) $this->store->add('ada', 'user', 'two', '{"counter":0}', 0, 'A phone', self::NOW + 5);
        $admins = (string) $this->store->add('ada', 'admin', 'three', '{"counter":0}', 0, 'Work key', self::NOW);

        self::assertSame([[$first, 'A laptop', self::NOW], [$second, 'A phone', self::NOW + 5]], array_map(static fn(HeldPasskey $held): array => [$held->id, $held->name, $held->addedAt], $this->store->held('ada', 'user')));
        self::assertSame(['{"counter":0}', '{"counter":0}'], $this->store->records('ada', 'user'));
        self::assertSame([2, 1, 0, 0], [$this->store->count('ada', 'user'), $this->store->count('ada', 'admin'), $this->store->count('Ada', 'user'), $this->store->count('bob', 'user')]);

        self::assertTrue($this->store->rename('ada', 'user', $first, 'My laptop'));
        self::assertTrue($this->store->rename('ada', 'user', $first, 'My laptop'), 'the same name again is still its own');
        self::assertFalse($this->store->rename('bob', 'user', $first, 'Mine now'));
        self::assertFalse($this->store->rename('ada', 'user', $admins, 'Mine now'));
        self::assertSame('My laptop', $this->store->held('ada', 'user')[0]->name);

        self::assertFalse($this->store->remove('bob', 'user', $first, self::NOW + 9, false));
        self::assertFalse($this->store->remove('ada', 'user', $admins, self::NOW + 9, true));
        self::assertTrue($this->store->remove('ada', 'user', $first, self::NOW + 9, true), 'another is left');
        self::assertNull($this->store->remove('ada', 'user', $second, self::NOW + 9, true), 'the last one must stay');
        self::assertSame(1, $this->store->count('ada', 'user'));
        self::assertFalse($this->store->remove('ada', 'user', $first, self::NOW + 9, false), 'gone already');
        self::assertTrue($this->store->remove('ada', 'user', $second, self::NOW + 9, false));
        self::assertSame([[], [], 0, 1], [$this->store->held('ada', 'user'), $this->store->records('ada', 'user'), $this->store->count('ada', 'user'), $this->store->count('ada', 'admin')]);
    }

    private static function config(): IamConfig
    {
        return new IamConfig(tablePrefix: 'iam_test_');
    }
}
