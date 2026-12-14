<?php

declare(strict_types=1);

/**
 * A socket stands while the session it was opened with stands: the identities answered are exactly those whose
 * session ended, so one user signed in on two devices keeps the device that did not sign out.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\Sessions;

use PHPdot\Contracts\Realtime\SocketIdentity;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\Device;
use PHPdot\Iam\Sessions\SessionStanding;
use PHPdot\Iam\Tests\Support\InMemorySessionRegistry;
use PHPdot\Iam\Tests\Support\TickingClock;
use PHPdot\Iam\Tests\Unit\Devices\DeviceLabelsTest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SessionStandingTest extends TestCase
{
    #[Test]
    public function onlyTheIdentitiesWhoseSessionEndedAreAnswered(): void
    {
        $registry = new InMemorySessionRegistry(new TickingClock(), new IamConfig());
        $phone = $registry->open('ada', 'user', self::device('01a1d13d-3514-4cba-b6d9-bacef2bba0b3'), 'phone-token', 'password', 3600);
        $laptop = $registry->open('ada', 'user', self::device('01a1d13d-3514-4cba-b6d9-bacef2bba0b4'), 'laptop-token', 'password', 3600);
        $onThePhone = new SocketIdentity('user:ada', [SessionStanding::ATTRIBUTE => $phone, 'locale' => 'en']);
        $onTheLaptop = new SocketIdentity('user:ada', [SessionStanding::ATTRIBUTE => $laptop, 'locale' => 'en']);
        $standing = new SessionStanding($registry);

        self::assertSame([], $standing->revoked([$onThePhone, $onTheLaptop]));

        $registry->end($phone, 'signed_out');

        self::assertSame([$onThePhone], $standing->revoked([$onThePhone, $onTheLaptop]));
    }

    #[Test]
    public function anIdentityWithoutASessionIsNeverAnswered(): void
    {
        $standing = new SessionStanding(new InMemorySessionRegistry(new TickingClock(), new IamConfig()));

        self::assertSame([], $standing->revoked([new SocketIdentity('guest'), new SocketIdentity('user:ada', [SessionStanding::ATTRIBUTE => ''])]));
    }

    private static function device(string $id): Device
    {
        return new Device($id, '198.51.100.7', DeviceLabelsTest::CHROME_ON_MACOS, 'Amman', 'JO');
    }
}
