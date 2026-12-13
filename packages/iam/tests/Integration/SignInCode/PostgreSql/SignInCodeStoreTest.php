<?php

declare(strict_types=1);

/**
 * The sign-in code store on PostgreSql.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Integration\SignInCode\PostgreSql;

use PHPdot\Database\Connection\ConnectionOptions;
use PHPdot\Database\Connection\Postgres\PostgresConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\SignInCode\DatabaseSignInCodeStore;
use PHPdot\Iam\Tests\Integration\SignInCode\SignInCodeStoreTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('pgsql')]
#[Group('integration')]
final class SignInCodeStoreTest extends SignInCodeStoreTestCase
{
    private const int MOMENT = 1_800_000_000;

    protected function createConnection(): DatabaseConnection
    {
        return $this->connectionWith(new ConnectionOptions());
    }

    /**
     * The replica is a database without the table, so any read sent to it throws.
     */
    #[Test]
    public function everyReadIsOfThePrimaryWhateverAReplicaHas(): void
    {
        $store = new DatabaseSignInCodeStore(
            $this->connectionWith(new ConnectionOptions(read: [['database' => 'postgres']], sticky: false)),
            new IamConfig(tablePrefix: 'iam_test_'),
        );
        $before = $store->issue('ada', 'user', 'sign-in', self::MOMENT + 600, self::MOMENT * 1_000_000);
        $after = $store->issue('ada', 'user', 'sign-in', self::MOMENT + 600, (self::MOMENT - 2) * 1_000_000);

        $store->keepOnly('ada', 'user', 'sign-in', $after, self::MOMENT);

        self::assertSame($after, $store->waiting('ada', 'user', 'sign-in', self::MOMENT));
        self::assertFalse($store->lives('ada', 'user', $before, self::MOMENT));
        self::assertTrue($store->lives('ada', 'user', $after, self::MOMENT));
    }

    private function connectionWith(ConnectionOptions $options): DatabaseConnection
    {
        return new DatabaseConnection(new PostgresConfig(
            database: $this->setting('PG_DB', 'phpdot_test'),
            host: $this->setting('PG_HOST', '127.0.0.1'),
            port: (int) $this->setting('PG_PORT', '5432'),
            username: $this->setting('PG_USER', 'postgres'),
            password: $this->setting('PG_PASS', 'postgres'),
            options: $options,
        ));
    }
}
