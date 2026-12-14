<?php

declare(strict_types=1);

/**
 * What every session registry must do, whichever way it keeps its rows.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Support;

use PHPdot\Contracts\Realtime\SocketIdentity;
use PHPdot\Iam\Devices\Device;
use PHPdot\Iam\Sessions\Contract\SessionRegistryInterface;
use PHPdot\Iam\Sessions\DeviceEntry;
use PHPdot\Iam\Sessions\SessionStanding;
use PHPdot\Iam\Tests\Unit\Devices\DeviceLabelsTest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

abstract class SessionRegistryContract extends TestCase
{
    protected const string LAPTOP = '01a1d13d-3514-4cba-b6d9-bacef2bba0b2';

    protected const string PHONE = '11111111-1111-4111-8111-111111111111';

    protected TickingClock $clock;

    abstract protected function registry(): SessionRegistryInterface;

    protected function setUp(): void
    {
        $this->clock = new TickingClock();
    }

    #[Test]
    public function aSignInIsRegisteredWithTheHashOfItsTokenAndNeverTheToken(): void
    {
        $registry = $this->registry();
        $id = $registry->open('ada', 'user', self::laptop(), 'the-raw-session-token', 'password', 3600);
        $record = $registry->find($id);

        self::assertNotNull($record);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id);
        self::assertSame(hash('sha256', 'the-raw-session-token'), $record->tokenHash);
        self::assertStringNotContainsString('the-raw-session-token', print_r($record, true));
        self::assertSame(['ada', 'user', self::LAPTOP, 'password', $this->clock->at, $this->clock->at + 3600, $this->clock->at + 30 * 86400, null], [$record->identityId, $record->identityType, $record->deviceId, $record->signedInWith, $record->lastSeenAt, $record->expiresAt, $record->endsAt, $record->revokedAt]);
        self::assertNull($registry->find('no-such-session'));
    }

    #[Test]
    public function aSignInLastsThirtyDaysAtMostHoweverOftenItIsSeen(): void
    {
        $registry = $this->registry();
        $id = $registry->open('ada', 'user', self::laptop(), 'token-1', 'password', 86400);
        $began = $this->clock->at;

        for ($day = 1; $day <= 29; $day++) {
            $this->clock->pass(86400 - 60);
            self::assertNotNull($registry->stands($id, 'ada', 'user'), "day {$day}");
            $registry->seen($id, 86400);
        }

        $this->clock->pass(3000);
        $registry->seen($id, 86400);

        self::assertSame($began + 30 * 86400, $registry->find($id)?->expiresAt, 'the expiry stops sliding at the end');

        $this->clock->at = $began + 30 * 86400;

        self::assertNull($registry->stands($id, 'ada', 'user'));

        $short = $registry->open('ada', 'user', self::laptop(), 'token-2', 'remembered', 86400, endsAt: $this->clock->at + 600);

        self::assertSame($this->clock->at + 600, $registry->find($short)?->expiresAt, 'a sign-in tied to something that ends sooner ends with it');
    }

    #[Test]
    public function aSessionStandsOnlyForItsOwnIdentityAndUntilItRunsOut(): void
    {
        $registry = $this->registry();
        $id = $registry->open('ada', 'user', self::laptop(), 'token-1', 'password', 600);

        self::assertFalse($registry->stands($id, 'ada', 'user'));
        self::assertNull($registry->stands($id, 'bob', 'user'));
        self::assertNull($registry->stands($id, 'ada', 'service'));
        self::assertNull($registry->stands('no-such-session', 'ada', 'user'));

        $this->clock->pass(600);

        self::assertNull($registry->stands($id, 'ada', 'user'), 'ten minutes without activity');
    }

    #[Test]
    public function identitiesThatDifferOnlyInLetterCaseAreDifferentPeople(): void
    {
        $registry = $this->registry();
        $lower = $registry->open('ada', 'user', self::laptop(), 'token-1', 'password', 3600);
        $upper = $registry->open('ADA', 'user', self::laptop(), 'token-2', 'password', 3600);

        self::assertNull($registry->stands($lower, 'ADA', 'user'));
        self::assertNull($registry->stands($lower, 'ada', 'USER'));
        self::assertNull($registry->stands(strtoupper($lower), 'ada', 'user'));
        self::assertNull($registry->find(strtoupper($lower)));
        self::assertFalse($registry->end(strtoupper($lower), 'signed_out'));
        self::assertCount(1, $registry->devices('ADA', 'user', self::LAPTOP));
        self::assertSame([], $registry->endDevice('ada', 'user', strtoupper(self::LAPTOP), 'signed_out'));
        self::assertSame([$upper], $registry->endDevice('ADA', 'user', self::LAPTOP, 'signed_out'));
        self::assertSame([], $registry->endAll('Ada', 'user', null, 'signed_out'));
        self::assertNotNull($registry->stands($lower, 'ada', 'user'));
        self::assertSame([strtoupper($lower)], $registry->ended([strtoupper($lower)]));
    }

    #[Test]
    public function identitiesThatDifferOnlyInSurroundingSpaceAreDifferentPeople(): void
    {
        $registry = $this->registry();
        $plain = $registry->open('ada', 'user', self::laptop(), 'token-1', 'password', 3600);
        $padded = $registry->open('ada ', 'user', self::laptop(), 'token-2', 'password', 3600);

        self::assertSame('ada ', $registry->find($padded)?->identityId);
        self::assertNull($registry->stands($plain, 'ada ', 'user'));
        self::assertNull($registry->stands($padded, 'ada', 'user'));
        self::assertNotNull($registry->stands($padded, 'ada ', 'user'));
        self::assertSame([$padded], $registry->endAll('ada ', 'user', null, 'signed_out'), 'signing one out reaches every session of theirs and nobody else\'s');
        self::assertNotNull($registry->stands($plain, 'ada', 'user'));
        self::assertSame([$plain], $registry->endDevice('ada', 'user', self::LAPTOP, 'signed_out'));
    }

    #[Test]
    public function aSessionIsNotedAsSeenAtMostEveryFiveMinutes(): void
    {
        $registry = $this->registry();
        $id = $registry->open('ada', 'user', self::laptop(), 'token-1', 'password', 3600);

        $this->clock->pass(300);
        self::assertFalse($registry->stands($id, 'ada', 'user'), 'not yet due');

        $this->clock->pass(1);
        self::assertTrue($registry->stands($id, 'ada', 'user'), 'due to be noted');

        $registry->seen($id, 3600);

        self::assertFalse($registry->stands($id, 'ada', 'user'));
        self::assertSame([$this->clock->at, $this->clock->at + 3600], [$registry->find($id)?->lastSeenAt, $registry->find($id)?->expiresAt]);
    }

    #[Test]
    public function anEndedSessionFailsTheNextRequestAndIsNeverSeenAgain(): void
    {
        $registry = $this->registry();
        $id = $registry->open('ada', 'user', self::laptop(), 'token-1', 'password', 3600);

        self::assertTrue($registry->end($id, 'signed_out'));
        self::assertFalse($registry->end($id, 'again'), 'ended once');
        self::assertFalse($registry->end('no-such-session', 'signed_out'));
        self::assertNull($registry->stands($id, 'ada', 'user'));

        $registry->seen($id, 3600);

        self::assertSame([$this->clock->at, 'signed_out'], [$registry->find($id)?->revokedAt, $registry->find($id)?->revokedReason]);
        self::assertNull($registry->stands($id, 'ada', 'user'), 'activity does not bring it back');
    }

    #[Test]
    public function aPersonSeesTheirDevicesAndSignsOneOutOrAllButThisOne(): void
    {
        $registry = $this->registry();
        $here = $registry->open('ada', 'user', self::laptop(), 'token-1', 'password', 3600);
        $this->clock->pass(10);
        $old = $registry->open('ada', 'user', self::phone(), 'token-2', 'passkey', 3600);
        $this->clock->pass(10);
        $new = $registry->open('ada', 'user', self::phone(), 'token-3', 'password', 3600);
        $others = $registry->open('bob', 'user', self::phone(), 'token-4', 'password', 3600);
        $this->clock->pass(40);

        $devices = $registry->devices('ada', 'user', self::LAPTOP);

        self::assertSame([[self::LAPTOP, true, 60], [self::PHONE, false, 40]], array_map(static fn(DeviceEntry $one): array => [$one->deviceId, $one->current, $one->idle], $devices), 'this device first, then one line per device from its latest session');
        self::assertSame([['Chrome', 'macOS', false], ['Safari', 'iPhone', true]], array_map(static fn(DeviceEntry $one): array => [$one->browser, $one->system, $one->handheld], $devices), 'the parts are read from the stored agent; no sentence is stored');
        self::assertSame(['password', 'Amman', 'JO', '198.51.100.7', DeviceLabelsTest::CHROME_ON_MACOS], [$devices[0]->signedInWith, $devices[0]->city, $devices[0]->country, $devices[0]->ip, $devices[0]->agent]);
        self::assertSame([null, null, null], [$devices[1]->city, $devices[1]->country, $devices[1]->ip]);

        $ended = $registry->endDevice('ada', 'user', self::PHONE, 'device_signed_out');
        sort($ended);
        $expected = [$old, $new];
        sort($expected);

        self::assertSame($expected, $ended, 'both sessions of the device, and nobody else\'s on the same device id');
        self::assertNotNull($registry->stands($others, 'bob', 'user'));
        self::assertSame([self::LAPTOP], array_map(static fn(DeviceEntry $one): string => $one->deviceId, $registry->devices('ada', 'user', self::LAPTOP)));

        $again = $registry->open('ada', 'user', self::phone(), 'token-5', 'password', 3600);

        self::assertSame([$again], $registry->endAll('ada', 'user', $here, 'signed_out_everywhere'));
        self::assertNotNull($registry->stands($here, 'ada', 'user'), 'the session asking is left standing');
        self::assertSame([$here], $registry->endAll('ada', 'user', null, 'password_reset'), 'a password reset signs every device out');
        self::assertSame([], $registry->devices('ada', 'user', self::LAPTOP));
        self::assertNotNull($registry->stands($others, 'bob', 'user'));
    }

    #[Test]
    public function theSocketsOfSessionsThatEndedAreFoundInOneQuestion(): void
    {
        $registry = $this->registry();
        $standing = $registry->open('ada', 'user', self::laptop(), 'token-1', 'password', 3600);
        $kicked = $registry->open('bob', 'user', self::phone(), 'token-2', 'password', 3600);
        $expired = $registry->open('cy', 'user', self::phone(), 'token-3', 'password', 60);
        $registry->end($kicked, 'kicked');
        $this->clock->pass(61);

        $ended = $registry->ended([$standing, $kicked, $expired, 'never-opened']);
        sort($ended);
        $expected = [$kicked, $expired, 'never-opened'];
        sort($expected);

        self::assertSame($expected, $ended);
        self::assertSame([], $registry->ended([]));

        $revoked = new SessionStanding($registry)->revoked([
            new SocketIdentity('ada', ['session' => $standing]),
            new SocketIdentity('bob', ['session' => $kicked]),
            new SocketIdentity('cy', ['session' => $expired]),
            new SocketIdentity('guest'),
            new SocketIdentity('odd', ['session' => 7]),
        ]);
        $ids = array_map(static fn(SocketIdentity $identity): string => $identity->id, $revoked);
        sort($ids);

        self::assertSame(['bob', 'cy'], $ids, 'an identity that names no session is not judged');
    }

    protected static function laptop(): Device
    {
        return new Device(self::LAPTOP, '198.51.100.7', DeviceLabelsTest::CHROME_ON_MACOS, 'Amman', 'JO');
    }

    protected static function phone(): Device
    {
        return new Device(self::PHONE, '', DeviceLabelsTest::SAFARI_ON_IPHONE);
    }
}
