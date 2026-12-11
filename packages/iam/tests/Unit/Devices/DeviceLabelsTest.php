<?php

declare(strict_types=1);

/**
 * A device in parts, read from what its browser says of itself.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\Devices;

use PHPdot\Iam\Devices\DeviceLabels;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DeviceLabelsTest extends TestCase
{
    public const string CHROME_ON_MACOS = '(Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';

    public const string SAFARI_ON_IPHONE = '(iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';

    public const string EDGE_ON_WINDOWS = '(Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36 Edg/142.0.0.0';

    public const string FIREFOX_ON_LINUX = '(X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0';

    #[Test]
    public function aDeviceIsReadAsItsBrowserAndItsSystem(): void
    {
        $agents = [self::CHROME_ON_MACOS, self::SAFARI_ON_IPHONE, self::EDGE_ON_WINDOWS, self::FIREFOX_ON_LINUX];

        self::assertSame(['Chrome', 'Safari', 'Edge', 'Firefox'], array_map(DeviceLabels::browser(...), $agents), 'a browser built on another is named as itself');
        self::assertSame(['macOS', 'iPhone', 'Windows', 'Linux'], array_map(DeviceLabels::system(...), $agents), 'an iPhone is an iPhone, though it says "like Mac OS X"');
    }

    #[Test]
    public function aToolNoBrowserIsNamedAsNothingAndNeverAsASentence(): void
    {
        self::assertSame([null, null, false], [DeviceLabels::browser('a-tool/8.7'), DeviceLabels::system('a-tool/8.7'), DeviceLabels::handheld('a-tool/8.7')]);
        self::assertSame([null, null], [DeviceLabels::browser(''), DeviceLabels::system('')]);
    }

    #[Test]
    public function aDeviceHeldInTheHandIsToldApart(): void
    {
        self::assertSame([false, true], [DeviceLabels::handheld(self::CHROME_ON_MACOS), DeviceLabels::handheld(self::SAFARI_ON_IPHONE)]);
    }
}
