<?php

declare(strict_types=1);

/**
 * The signed device cookie and the device of the request.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\Devices;

use InvalidArgumentException;
use PHPdot\Crypto\Config\CryptoConfig;
use PHPdot\Crypto\Crypto;
use PHPdot\Crypto\Key;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\Device;
use PHPdot\Iam\Devices\DeviceCookie;
use PHPdot\Iam\Devices\DeviceScope;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DeviceTest extends TestCase
{
    private const string DEVICE = '01a1d13d-3514-7cba-b6d9-bacef2bba0b2';

    #[Test]
    public function onlyASignedValueNamesADevice(): void
    {
        $signer = new Crypto(new CryptoConfig(key: Key::generate()));
        $value = DeviceCookie::value($signer, self::DEVICE);

        self::assertSame(self::DEVICE, DeviceCookie::read($signer, $value));
        self::assertStringStartsWith(self::DEVICE . '.', $value);

        foreach ([
            'the bare id' => self::DEVICE,
            'an empty signature' => self::DEVICE . '.',
            'another signature' => self::DEVICE . '.' . str_repeat('A', 43),
            'another id under this signature' => '11111111-1111-4111-8111-111111111111' . substr($value, 36),
            'a line break' => $value . "\n",
            'nothing' => '',
        ] as $what => $forged) {
            self::assertNull(DeviceCookie::read($signer, $forged), $what);
        }

        self::assertNull(DeviceCookie::read(new Crypto(new CryptoConfig(key: Key::generate())), $value), 'another key');
    }

    #[Test]
    public function theCookieIsKeptForLongSentOnlyOverHttpsAndHiddenFromScripts(): void
    {
        $signer = new Crypto(new CryptoConfig(key: Key::generate()));
        $header = DeviceCookie::header($signer, new IamConfig(), self::DEVICE);

        self::assertSame('__Host-device=' . DeviceCookie::value($signer, self::DEVICE) . '; Max-Age=34560000; Path=/; Secure; HttpOnly; SameSite=Lax', $header);
        self::assertStringStartsWith('__Host-dev=', DeviceCookie::header($signer, new IamConfig(deviceCookie: '__Host-dev', deviceCookieDays: 30), self::DEVICE));
        self::assertStringContainsString('Max-Age=2592000;', DeviceCookie::header($signer, new IamConfig(deviceCookieDays: 30), self::DEVICE));
    }

    #[Test]
    public function aBrowserThatBecomesTrustedIsGivenAFreshIdAndCanBeGivenItsOldOneBack(): void
    {
        $scope = new DeviceScope();

        self::assertNull($scope->current());
        self::assertFalse($scope->freshened());

        $scope->set(new Device(self::DEVICE, '198.51.100.7', 'A browser', 'Amman', 'JO'));
        $fresh = $scope->freshDevice();

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $fresh);
        self::assertNotSame(self::DEVICE, $fresh);
        self::assertTrue($scope->freshened());
        self::assertSame([$fresh, '198.51.100.7', 'A browser', 'Amman', 'JO'], [$scope->current()?->id, $scope->current()?->ip, $scope->current()?->agent, $scope->current()?->city, $scope->current()?->country], 'only the id changes');

        $scope->keepDevice();

        self::assertFalse($scope->freshened());
        self::assertSame(self::DEVICE, $scope->current()?->id, 'what it was made for did not happen');

        $scope->keepDevice();
        self::assertSame(self::DEVICE, $scope->current()?->id);
        self::assertNotSame(DeviceScope::uuid(), DeviceScope::uuid());
    }

    #[Test]
    public function deviceAndSessionSettingsThatCannotBeUsedAreRefused(): void
    {
        $unusable = [
            '{"deviceCookie":"a b"}' => static fn(): IamConfig => new IamConfig(deviceCookie: 'a b'),
            '{"deviceCookie":""}' => static fn(): IamConfig => new IamConfig(deviceCookie: ''),
            '{"deviceCookieDays":0}' => static fn(): IamConfig => new IamConfig(deviceCookieDays: 0),
            '{"deviceCookieDays":401}' => static fn(): IamConfig => new IamConfig(deviceCookieDays: 401),
            '{"signInCodeDailySends":0}' => static fn(): IamConfig => new IamConfig(signInCodeDailySends: 0),
            '{"knownDeviceDays":0}' => static fn(): IamConfig => new IamConfig(knownDeviceDays: 0),
            '{"tablePrefix":"iam; DROP"}' => static fn(): IamConfig => new IamConfig(tablePrefix: 'iam; DROP'),
            '{"tablePrefix":""}' => static fn(): IamConfig => new IamConfig(tablePrefix: ''),
            '{"tablePrefix":"."}' => static fn(): IamConfig => new IamConfig(tablePrefix: '.'),
            '{"tablePrefix":"a.b."}' => static fn(): IamConfig => new IamConfig(tablePrefix: 'a.b.'),
            '{"tablePrefix":"auth..iam_"}' => static fn(): IamConfig => new IamConfig(tablePrefix: 'auth..iam_'),
            '{"sessionLifetimeDays":0}' => static fn(): IamConfig => new IamConfig(sessionLifetimeDays: 0),
            '{"sessionTouchSeconds":-1}' => static fn(): IamConfig => new IamConfig(sessionTouchSeconds: -1),
        ];

        foreach ($unusable as $wrong => $build) {
            try {
                $build();
                self::fail('an unusable setting was accepted: ' . $wrong);
            } catch (InvalidArgumentException $refused) {
                self::assertStringStartsWith('iam: ', $refused->getMessage());
            }
        }

        self::assertSame(['auth.iam_', 'auth.', 300, 3, 90], [new IamConfig(tablePrefix: 'auth.iam_')->tablePrefix, new IamConfig(tablePrefix: 'auth.')->tablePrefix, new IamConfig()->signInCodeResendSeconds, new IamConfig()->signInCodeDailySends, new IamConfig()->knownDeviceDays], 'a schema alone names the tables auth.sessions');
    }
}
