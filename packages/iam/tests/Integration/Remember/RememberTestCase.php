<?php

declare(strict_types=1);

/**
 * Remember-me, known devices and signing devices out, on a real database.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Integration\Remember;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Exception\QueryException;
use PHPdot\Iam\Authentication\CacheSignInCutoff;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\DatabaseKnownDeviceStore;
use PHPdot\Iam\Devices\Device;
use PHPdot\Iam\Devices\KnownDevices;
use PHPdot\Iam\Devices\SignedInDevices;
use PHPdot\Iam\Remember\DatabaseRememberTokenStore;
use PHPdot\Iam\Remember\Redemption;
use PHPdot\Iam\Remember\RememberMe;
use PHPdot\Iam\Sessions\DatabaseSessionRegistry;
use PHPdot\Iam\Sessions\DeviceEntry;
use PHPdot\Iam\Tests\Support\ArrayCache;
use PHPdot\Iam\Tests\Support\IamTables;
use PHPdot\Iam\Tests\Support\TickingClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

abstract class RememberTestCase extends TestCase
{
    private const string LAPTOP = '01a1d13d-3514-4cba-b6d9-bacef2bba0b2';

    private const string PHONE = '11111111-1111-4111-8111-111111111111';

    private const string FRESH = '22222222-2222-4222-8222-222222222222';

    private const string NEWER = '33333333-3333-4333-8333-333333333333';

    private DatabaseConnection|null $connection = null;

    private TickingClock $clock;

    private DatabaseSessionRegistry $sessions;

    private DatabaseRememberTokenStore $tokens;

    private RememberMe $remember;

    private KnownDevices $known;

    private SignedInDevices $devices;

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

        $config = self::config();
        $schema = new IamTables($connection, $config);
        $schema->drop();
        $schema->create();

        $this->connection = $connection;
        $this->clock = new TickingClock();
        $this->sessions = new DatabaseSessionRegistry($connection, $config, clock: $this->clock);
        $this->tokens = new DatabaseRememberTokenStore($connection, $config);
        $store = new DatabaseKnownDeviceStore($connection, $config);
        $this->remember = new RememberMe($this->tokens, $this->sessions, $config, clock: $this->clock);
        $this->known = new KnownDevices($store, $config, clock: $this->clock);
        $this->devices = new SignedInDevices($this->sessions, $this->tokens, $store, new CacheSignInCutoff(new ArrayCache(fn(): int => $this->clock->at), new IamConfig(), clock: $this->clock), clock: $this->clock);
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            new IamTables($this->connection, self::config())->drop();
        }
    }

    #[Test]
    public function theCookieIsAnIdAndASecretAndOnlyTheSecretsHashIsKept(): void
    {
        $cookie = (string) $this->remember->issue('ada', 'user', self::LAPTOP);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\.[A-Za-z0-9_-]{43}$/D', $cookie);

        [$id, $secret] = explode('.', $cookie);
        $row = $this->connection?->selectOne('SELECT * FROM iam_test_remember_tokens WHERE id = ?', [$id]) ?? [];

        self::assertSame(hash('sha256', $secret), $row['secret_hash'] ?? null);
        self::assertStringNotContainsString($secret, json_encode($row, JSON_THROW_ON_ERROR));
        self::assertIsNumeric($row['expires_at']);
        self::assertSame($this->clock->at + 30 * 86400, (int) $row['expires_at']);
        self::assertEquals(new Redemption($id, 'ada', 'user', self::LAPTOP, false, false, $this->clock->at + 30 * 86400), $this->remember->proved($cookie));

        foreach ([
            'another secret' => $id . '.' . str_repeat('A', 43),
            'another id' => str_repeat('0', 32) . '.' . $secret,
            'the id in capitals' => strtoupper($id) . '.' . $secret,
            'the id alone' => $id,
            'a line break' => $cookie . "\n",
            'nothing' => '',
        ] as $what => $forged) {
            self::assertNull($this->remember->proved($forged), $what);
            self::assertNull($this->remember->redeem($forged), $what);
        }

        self::assertEquals(new Redemption($id, 'ada', 'user', self::LAPTOP, false, false, $this->clock->at + 30 * 86400), $this->remember->redeem($cookie), 'the forgeries spent nothing');
        self::assertSame('__Host-remember=' . $cookie . '; Max-Age=2592000; Path=/; Secure; HttpOnly; SameSite=Lax', $this->remember->header($cookie));
        self::assertSame('__Host-remember=; Max-Age=0; Path=/; Secure; HttpOnly; SameSite=Lax', $this->remember->clearing());
    }

    #[Test]
    public function aCookieIssuedUnderASessionNeedsItStandingAndNeverOutlivesItsSignIn(): void
    {
        $session = $this->sessions->open('ada', 'user', new Device(self::LAPTOP), 'token-1', 'password', 3600);
        $this->clock->pass(10 * 86400);
        $this->sessions->open('ada', 'user', new Device(self::LAPTOP), 'token-0', 'password', 3600);

        self::assertNull($this->remember->issue('ada', 'user', self::LAPTOP, $session), 'the session ran out');
        self::assertNull($this->remember->renew('ada', 'user', self::LAPTOP, null), 'no session, nothing to renew under');

        $session = $this->sessions->open('ada', 'user', new Device(self::LAPTOP), 'token-2', 'password', 3600, endsAt: $this->clock->at + 5 * 86400);

        self::assertNull($this->remember->issue('bob', 'user', self::LAPTOP, $session), 'somebody else\'s session');
        self::assertNull($this->remember->issue('ADA', 'user', self::LAPTOP, $session));

        $cookie = (string) $this->remember->renew('ada', 'user', self::LAPTOP, $session);
        $ends = $this->clock->at + 5 * 86400;
        $this->clock->at = $ends - 1;

        self::assertNotNull($this->remember->proved($cookie));

        $this->clock->pass(1);

        self::assertNull($this->remember->proved($cookie), 'a remembered sign-in ends when the sign-in it renews ends');
        self::assertNull($this->remember->redeem($cookie));

        $this->sessions->end($session, 'signed_out');

        self::assertNull($this->remember->issue('ada', 'user', self::LAPTOP, $session));
    }

    #[Test]
    public function aRememberedCookiePresentedAfterItWasUsedSignsItsWholeDeviceOut(): void
    {
        $session = $this->sessions->open('ada', 'user', new Device(self::LAPTOP), 'token-1', 'password', 3600);
        $stolen = (string) $this->remember->issue('ada', 'user', self::LAPTOP);
        $id = explode('.', $stolen)[0];
        $ends = $this->clock->at + 30 * 86400;

        self::assertEquals(new Redemption($id, 'ada', 'user', self::LAPTOP, false, false, $ends), $this->remember->redeem($stolen));

        $next = (string) $this->remember->issue('ada', 'user', self::LAPTOP);
        $this->clock->pass(60 - 1);

        self::assertEquals(new Redemption($id, 'ada', 'user', self::LAPTOP, false, true, $ends), $this->remember->redeem($stolen), 'inside the grace a repeat is no copy, but it is a repeat');

        $this->clock->pass(61);

        self::assertEquals(new Redemption($id, 'ada', 'user', self::LAPTOP, true, true, $ends), $this->remember->redeem($stolen));
        self::assertSame([$session], $this->devices->signOut('ada', 'user', self::LAPTOP, 'remember_token_reused'));
        self::assertNull($this->remember->redeem($next), 'a cookie never used and now revoked stands for nobody');
        self::assertNull($this->remember->redeem($stolen), 'the alarm is raised once; the copy is then dead');
        self::assertNull($this->sessions->stands($session, 'ada', 'user'));
        self::assertSame('remember_token_reused', $this->sessions->find($session)?->revokedReason);
    }

    #[Test]
    public function aThiefWhoSignsEveryOtherDeviceOutCannotSilenceTheStolenCookie(): void
    {
        $stolen = (string) $this->remember->issue('ada', 'user', self::LAPTOP);

        self::assertNotNull($this->remember->redeem($stolen));

        $this->remember->issue('ada', 'user', self::LAPTOP);
        $this->devices->signOutAll('ada', 'user', null, null, 'signed_out_by_person');
        $this->clock->pass(120);

        self::assertTrue($this->remember->redeem($stolen)->copied, 'the owner coming back with the copy raises the alarm');
        self::assertNull($this->remember->redeem($stolen), 'once: replaying the dead cookie raises nothing more');
    }

    #[Test]
    public function aRevokedCookieThatWasNeverSpentRaisesNoAlarmHoweverOftenItComes(): void
    {
        $cookie = (string) $this->remember->issue('ada', 'user', self::LAPTOP);
        $this->devices->signOut('ada', 'user', self::LAPTOP, 'signed_out_by_person');

        self::assertNull($this->remember->redeem($cookie));

        $this->clock->pass(61);

        self::assertNull($this->remember->redeem($cookie), 'it was never used, so nobody holds a copy of a used cookie');
        self::assertNull($this->connection?->selectOne('SELECT consumed_at FROM iam_test_remember_tokens WHERE id = ?', [explode('.', $cookie)[0]])['consumed_at'] ?? null);
    }

    #[Test]
    public function aCookieThatWasNeverSpentAndIsRevokedStandsForNobody(): void
    {
        $here = (string) $this->remember->issue('ada', 'user', self::LAPTOP);
        $again = (string) $this->remember->issue('ada', 'user', self::LAPTOP);
        $phone = (string) $this->remember->issue('ada', 'user', self::PHONE);
        $other = (string) $this->remember->issue('bob', 'user', self::LAPTOP);

        $this->remember->end($here);

        self::assertNull($this->remember->proved($here));
        self::assertNull($this->remember->redeem($again), 'ending one cookie ends the remembering of its whole device');
        self::assertNotNull($this->remember->proved($phone), 'and of no other device');
        self::assertNotNull($this->remember->proved($other), 'nor of anybody else on the same device');

        $this->remember->end('not-a-cookie');
        $this->remember->end($here);

        self::assertNotNull($this->remember->redeem($phone));
    }

    #[Test]
    public function aPersonSeesARememberedDeviceWhoseSessionRanOutAndSignsOneOutOrAllButThisOne(): void
    {
        $here = $this->sessions->open('ada', 'user', new Device(self::LAPTOP, '198.51.100.7', 'A laptop browser'), 'token-1', 'password', 86400 * 30);
        $away = $this->sessions->open('ada', 'user', new Device(self::PHONE), 'token-2', 'password', 600);
        $gone = $this->sessions->open('ada', 'user', new Device(self::FRESH), 'token-3', 'password', 600);
        $mine = (string) $this->remember->issue('ada', 'user', self::LAPTOP, $here);
        $kept = (string) $this->remember->issue('ada', 'user', self::PHONE, $away);
        $this->known->remember('ada', 'user', self::LAPTOP);
        $this->known->remember('ada', 'user', self::PHONE);
        $this->clock->pass(3600);

        self::assertSame([[self::LAPTOP, true, 3600], [self::PHONE, false, 3600]], array_map(static fn(DeviceEntry $one): array => [$one->deviceId, $one->current, $one->idle], $this->devices->list('ada', 'user', self::LAPTOP)), 'the phone is still remembered; the tablet, with ' . $gone . ' run out, is not');

        self::assertSame([$away], $this->devices->signOut('ada', 'user', self::PHONE, 'signed_out_by_person'), 'its session had run out but was never ended');
        self::assertNull($this->remember->redeem($kept));
        self::assertFalse($this->known->knows('ada', 'user', self::PHONE));
        self::assertSame([self::LAPTOP], array_map(static fn(DeviceEntry $one): string => $one->deviceId, $this->devices->list('ada', 'user', self::LAPTOP)));

        $other = $this->sessions->open('ada', 'user', new Device(self::PHONE), 'token-4', 'password', 600);
        $theirs = (string) $this->remember->issue('ada', 'user', self::PHONE, $other);
        $this->known->remember('ada', 'user', self::PHONE);
        $this->known->remember('bob', 'user', self::PHONE);

        $ended = $this->devices->signOutAll('ada', 'user', $here, explode('.', $mine)[0], 'signed_out_by_person');
        sort($ended);
        $expected = [$gone, $other];
        sort($expected);

        self::assertSame($expected, $ended);
        self::assertNull($this->remember->proved($theirs));
        self::assertNotNull($this->remember->proved($mine), 'the token this browser holds is spared');
        self::assertNotNull($this->sessions->stands($here, 'ada', 'user'));
        self::assertSame([true, false, true], [$this->known->knows('ada', 'user', self::LAPTOP), $this->known->knows('ada', 'user', self::PHONE), $this->known->knows('bob', 'user', self::PHONE)]);

        self::assertSame([$here], $this->devices->signOutAll('ada', 'user', null, null, 'password_reset'));
        self::assertNull($this->remember->proved($mine));
        self::assertFalse($this->known->knows('ada', 'user', self::LAPTOP));
    }

    #[Test]
    public function signingEveryOtherDeviceOutForgetsThemAndKeepsTheBrowserItWasDoneFrom(): void
    {
        $here = $this->sessions->open('ada', 'user', new Device(self::LAPTOP, '198.51.100.7', 'A laptop', '', ''), 'token-here', 'password', 7200);
        $this->known->remember('ada', 'user', self::LAPTOP);
        $this->known->remember('ada', 'user', self::PHONE);
        $this->known->remember('bob', 'user', self::PHONE);

        $this->devices->signOutAll('ada', 'user', $here, null, 'password_changed');

        self::assertTrue($this->known->knows('ada', 'user', self::LAPTOP));
        self::assertFalse($this->known->knows('ada', 'user', self::PHONE), 'a device left behind by a new password is asked for a code again');
        self::assertTrue($this->known->knows('bob', 'user', self::PHONE), 'nobody else is forgotten');

        $this->devices->signOutAll('ada', 'user', null, null, 'account_closed');

        self::assertFalse($this->known->knows('ada', 'user', self::LAPTOP));
    }

    #[Test]
    public function aBrowserIsKnownOnceRememberedAndItsFreshIdCarriesEverybodyElseAlong(): void
    {
        self::assertFalse($this->known->knows('ada', 'user', self::LAPTOP));

        $this->known->remember('ada', 'user', self::LAPTOP);
        $this->known->remember('ada', 'user', self::LAPTOP);
        $this->known->remember('ada', 'user', 'not-a-device-id');
        $this->known->remember('bob', 'user', self::LAPTOP);
        $this->known->remember('cy', 'service', self::LAPTOP);

        self::assertTrue($this->known->knows('ada', 'user', self::LAPTOP));
        self::assertSame([false, false, false, false], [$this->known->knows('ADA', 'user', self::LAPTOP), $this->known->knows('ada', 'service', self::LAPTOP), $this->known->knows('ada', 'user', strtoupper(self::LAPTOP)), $this->known->knows('ada', 'user', 'not-a-device-id')]);
        $rows = $this->connection?->selectOne('SELECT count(*) AS n FROM iam_test_known_devices')['n'] ?? 0;
        self::assertIsNumeric($rows);
        self::assertSame(3, (int) $rows, 'remembering twice keeps one row');

        $this->known->carry(self::LAPTOP, self::FRESH, 'ada', 'user');
        $this->known->carry(self::LAPTOP, self::FRESH, 'ada', 'user');
        $this->known->carry('not-a-device-id', self::FRESH, 'ada', 'user');

        self::assertSame([false, true, true], [$this->known->knows('ada', 'user', self::FRESH), $this->known->knows('bob', 'user', self::FRESH), $this->known->knows('cy', 'service', self::FRESH)], 'the one who became trusted is remembered by the sign-in itself');

        $this->known->carry(self::FRESH, self::NEWER, 'cy', 'service');

        self::assertTrue($this->known->knows('bob', 'user', self::NEWER));

        $this->devices->signOut('bob', 'user', self::FRESH, 'signed_out_by_person');

        self::assertSame([false, false, false], [$this->known->knows('bob', 'user', self::LAPTOP), $this->known->knows('bob', 'user', self::FRESH), $this->known->knows('bob', 'user', self::NEWER)], 'signing the browser out forgets every id it ever had');
        self::assertSame([true, true], [$this->known->knows('ada', 'user', self::LAPTOP), $this->known->knows('cy', 'service', self::FRESH)]);

        $this->known->remember('bob', 'user', self::LAPTOP);

        self::assertTrue($this->known->knows('bob', 'user', self::LAPTOP), 'a forgotten browser is known again after the next full sign-in');
    }

    #[Test]
    public function aDeviceIsKnownOnceForAnIdentityAndTheDatabaseSaysSo(): void
    {
        $connection = $this->connection;
        self::assertNotNull($connection);

        $this->known->remember('ada', 'user', self::LAPTOP);

        $row = static fn(string $id, string $identity, string $type, string $device): array => ['id' => str_repeat($id, 32), 'identity_id' => $identity, 'identity_type' => $type, 'device_id' => $device, 'created_at' => 1];
        $connection->table('iam_test_known_devices')->insert($row('a', 'bob', 'user', self::LAPTOP));
        $connection->table('iam_test_known_devices')->insert($row('b', 'ada', 'service', self::LAPTOP));
        $connection->table('iam_test_known_devices')->insert($row('c', 'ada', 'user', self::PHONE));

        $this->expectException(QueryException::class);

        $connection->table('iam_test_known_devices')->insert($row('d', 'ada', 'user', self::LAPTOP));
    }

    private static function config(): IamConfig
    {
        return new IamConfig(tablePrefix: 'iam_test_');
    }
}
