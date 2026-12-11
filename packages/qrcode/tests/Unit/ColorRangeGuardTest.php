<?php

declare(strict_types=1);

/**
 * Color rejects a channel outside 0 to 255 at runtime, whatever its declared type promises.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\QrCode\Tests\Unit;

use PHPdot\QrCode\Color;
use PHPdot\QrCode\Exception\InvalidOptionException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ColorRangeGuardTest extends TestCase
{
    #[Test]
    public function test_channels_are_validated(): void
    {
        $this->expectException(InvalidOptionException::class);

        new Color(256, 0, 0);
    }

    #[Test]
    public function test_negative_channel_is_rejected(): void
    {
        $this->expectException(InvalidOptionException::class);

        new Color(0, -1, 0);
    }
}
