<?php

declare(strict_types=1);

/**
 * The sign-in code store against a real database: the latest code waits, and it is spent once.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Integration\SignInCode;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\SignInCode\DatabaseSignInCodeStore;
use PHPdot\Iam\Tests\Support\IamTables;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

abstract class SignInCodeStoreTestCase extends TestCase
{
    private const int NOW = 1_800_000_000;

    private DatabaseConnection|null $connection = null;

    private DatabaseSignInCodeStore $store;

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
        $this->store = new DatabaseSignInCodeStore($connection, self::config());
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            new IamTables($this->connection, self::config())->drop();
        }
    }

    #[Test]
    public function theLatestCodeWaitsUntilItIsSpentEndedOrRunsOut(): void
    {
        self::assertNull($this->store->waiting('ada', 'user', self::NOW));

        $first = $this->store->issue('ada', 'user', 'sign-in-1', self::NOW + 600, self::NOW * 1_000_000);
        $second = $this->store->issue('ada', 'user', 'sign-in-2', self::NOW + 600, self::NOW * 1_000_000 + 1);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $first);
        self::assertSame(['id' => $second, 'marker' => hash('sha256', 'sign-in-2')], $this->store->waiting('ada', 'user', self::NOW), 'issued a microsecond later');

        self::assertTrue($this->store->lives('ada', 'user', $first, self::NOW), 'the earlier one lives beside it');

        $this->store->drop($second, self::NOW);

        self::assertFalse($this->store->lives('ada', 'user', $second, self::NOW));

        self::assertSame($first, $this->store->waiting('ada', 'user', self::NOW)['id'] ?? null, 'the earlier one is good again');

        $third = $this->store->issue('ada', 'user', 'sign-in-3', self::NOW + 600, self::NOW * 1_000_000 + 2);
        $this->store->keepOnly('ada', 'user', $third, self::NOW);

        self::assertFalse($this->store->spend('ada', 'user', $first, self::NOW), 'ended by the one that was delivered after it');
        self::assertSame($third, $this->store->waiting('ada', 'user', self::NOW + 599)['id'] ?? null);
        self::assertNull($this->store->waiting('ada', 'user', self::NOW + 600), 'it ran out');
        self::assertFalse($this->store->spend('ada', 'user', $third, self::NOW + 600));
        self::assertTrue($this->store->lives('ada', 'user', $third, self::NOW + 599));
        self::assertFalse($this->store->lives('ada', 'user', $third, self::NOW + 600));
        self::assertFalse($this->store->lives('ada', 'user', $first, self::NOW));
        self::assertTrue($this->store->spend('ada', 'user', $third, self::NOW + 1));
        self::assertFalse($this->store->lives('ada', 'user', $third, self::NOW + 1));
        self::assertFalse($this->store->spend('ada', 'user', $third, self::NOW + 2), 'only once');
        self::assertNull($this->store->waiting('ada', 'user', self::NOW + 2));
    }

    #[Test]
    public function ofTwoSendsThatOverlapTheLaterCodeStaysWhicheverEndsLast(): void
    {
        foreach ([['first', 'second'], ['second', 'first']] as $order) {
            $codes = [
                'first' => $this->store->issue('ada', 'user', 'sign-in', self::NOW + 600, self::NOW * 1_000_000),
                'second' => $this->store->issue('ada', 'user', 'sign-in', self::NOW + 600, self::NOW * 1_000_000),
            ];

            foreach ($order as $which) {
                $this->store->keepOnly('ada', 'user', $codes[$which], self::NOW);
            }

            self::assertFalse($this->store->lives('ada', 'user', $codes['first'], self::NOW));
            self::assertTrue($this->store->lives('ada', 'user', $codes['second'], self::NOW));
            self::assertSame($codes['second'], $this->store->waiting('ada', 'user', self::NOW)['id'] ?? null);
        }
    }

    #[Test]
    public function aCodeSentByAServerWhoseClockIsBehindIsStillTheLatest(): void
    {
        $before = $this->store->issue('ada', 'user', 'sign-in-1', self::NOW + 600, self::NOW * 1_000_000);
        $after = $this->store->issue('ada', 'user', 'sign-in-2', self::NOW + 600, (self::NOW - 2) * 1_000_000);

        self::assertSame($after, $this->store->waiting('ada', 'user', self::NOW)['id'] ?? null);

        $this->store->keepOnly('ada', 'user', $after, self::NOW);

        self::assertFalse($this->store->lives('ada', 'user', $before, self::NOW));
        self::assertTrue($this->store->spend('ada', 'user', $after, self::NOW));
    }

    #[Test]
    public function ofTwoCodesStampedTheSameOneStays(): void
    {
        $codes = [
            $this->store->issue('ada', 'user', 'sign-in', self::NOW + 600, self::NOW * 1_000_000),
            $this->store->issue('ada', 'user', 'sign-in', self::NOW + 600, self::NOW * 1_000_000),
        ];
        $this->connection?->affectingStatement('UPDATE iam_test_signin_codes SET issued_at = 7');
        sort($codes);

        self::assertSame($codes[1], $this->store->waiting('ada', 'user', self::NOW)['id'] ?? null);

        $this->store->keepOnly('ada', 'user', $codes[0], self::NOW);
        $this->store->keepOnly('ada', 'user', $codes[1], self::NOW);

        self::assertFalse($this->store->lives('ada', 'user', $codes[0], self::NOW));
        self::assertTrue($this->store->lives('ada', 'user', $codes[1], self::NOW));
    }

    #[Test]
    public function aCodeIsItsIdentitysAlone(): void
    {
        $code = $this->store->issue('ada', 'user', 'sign-in', self::NOW + 600, self::NOW * 1_000_000);

        foreach ([['Ada', 'user'], ['ada ', 'user'], ['ada', 'admin'], ['bob', 'user']] as [$id, $type]) {
            self::assertNull($this->store->waiting($id, $type, self::NOW), "{$type}:{$id}");
            self::assertFalse($this->store->lives($id, $type, $code, self::NOW));
            self::assertFalse($this->store->spend($id, $type, $code, self::NOW));

            $own = $this->store->issue($id, $type, 'other', self::NOW + 600, self::NOW * 1_000_000 + 5);
            $this->store->keepOnly($id, $type, $own, self::NOW);
        }

        self::assertSame($code, $this->store->waiting('ada', 'user', self::NOW)['id'] ?? null, 'nobody else ended it');
        self::assertTrue($this->store->spend('ada', 'user', $code, self::NOW));
    }

    private static function config(): IamConfig
    {
        return new IamConfig(tablePrefix: 'iam_test_');
    }
}
