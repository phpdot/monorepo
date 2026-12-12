<?php

declare(strict_types=1);

/**
 * The sign-in link store against a real database: an account at a provider has one owner,
 * found by its provider and subject alone.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Integration\SignInLinks;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\SignInLinks\DatabaseSignInLinkStore;
use PHPdot\Iam\SignInLinks\SignInLink;
use PHPdot\Iam\Tests\Support\IamTables;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

abstract class SignInLinkStoreTestCase extends TestCase
{
    private const int NOW = 1_800_000_000;

    private DatabaseConnection|null $connection = null;

    private DatabaseSignInLinkStore $store;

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
        $this->store = new DatabaseSignInLinkStore($connection, self::config());
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            new IamTables($this->connection, self::config())->drop();
        }
    }

    #[Test]
    public function anAccountHasOneOwnerFoundByItsProviderAndSubjectAlone(): void
    {
        self::assertNull($this->store->owner('acme', 'subject-1'));
        self::assertTrue($this->store->attach('ada', 'user', 'acme', 'subject-1', 'ada@example.com', 'Ada Example', 'https://example.com/ada.png', self::NOW));
        self::assertSame(['id' => 'ada', 'type' => 'user'], $this->store->owner('acme', 'subject-1'));

        self::assertFalse($this->store->attach('bob', 'user', 'acme', 'subject-1', 'bob@example.com', 'Bob', null, self::NOW), 'the account has its owner');
        self::assertFalse($this->store->attach('ada', 'user', 'acme', 'subject-1', 'ada@example.com', 'Ada', null, self::NOW), 'also when it is asked again for the same one');
        self::assertSame(['id' => 'ada', 'type' => 'user'], $this->store->owner('acme', 'subject-1'));

        foreach ([['Acme', 'subject-1'], ['acme', 'Subject-1'], ['acme', 'subject-1 '], ['globex', 'subject-1'], ['acm', 'esubject-1']] as [$provider, $subject]) {
            self::assertNull($this->store->owner($provider, $subject), "{$provider}/{$subject} is another account");
        }

        self::assertTrue($this->store->attach('bob', 'user', 'globex', 'subject-1', null, '', null, self::NOW), 'the same subject at another provider is somebody else\'s');
        self::assertSame(['id' => 'bob', 'type' => 'user'], $this->store->owner('globex', 'subject-1'));
        self::assertSame([false, false, false], [$this->store->attach('', 'user', 'acme', 's', null, '', null, self::NOW), $this->store->attach('cy', 'user', '', 's', null, '', null, self::NOW), $this->store->attach('cy', 'user', 'acme', '', null, '', null, self::NOW)]);
    }

    #[Test]
    public function anIdentitysLinksAreListedWithWhatTheProviderGaveAndWhenTheyLastSignedIn(): void
    {
        $this->store->attach('ada', 'user', 'acme', 'subject-1', 'ada@example.com', 'Ada Example', 'https://example.com/ada.png', self::NOW);
        $this->store->attach('ada', 'user', 'globex', 'subject-9', null, '', null, self::NOW + 5);
        $this->store->attach('ada', 'admin', 'acme', 'subject-2', null, '', null, self::NOW);

        $this->store->used('acme', 'subject-1', self::NOW + 60);
        $this->store->used('acme', 'nobody', self::NOW + 60);

        self::assertEquals([
            new SignInLink('acme', 'subject-1', 'ada@example.com', 'Ada Example', 'https://example.com/ada.png', self::NOW, self::NOW + 60),
            new SignInLink('globex', 'subject-9', null, '', null, self::NOW + 5, null),
        ], $this->store->held('ada', 'user'));
        self::assertCount(1, $this->store->held('ada', 'admin'));
        self::assertSame([], $this->store->held('Ada', 'user'));
    }

    private static function config(): IamConfig
    {
        return new IamConfig(tablePrefix: 'iam_test_');
    }
}
