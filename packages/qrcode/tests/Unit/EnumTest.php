<?php

declare(strict_types=1);

namespace PHPdot\QrCode\Tests\Unit;

use PHPdot\QrCode\Enum\ErrorCorrection;
use PHPdot\QrCode\Enum\ImageFormat;
use PHPUnit\Framework\TestCase;

final class EnumTest extends TestCase
{
    public function test_error_correction_recovery_rates_increase(): void
    {
        self::assertLessThan(ErrorCorrection::MEDIUM->recoveryRate(), ErrorCorrection::LOW->recoveryRate());
        self::assertLessThan(ErrorCorrection::QUARTILE->recoveryRate(), ErrorCorrection::MEDIUM->recoveryRate());
        self::assertLessThan(ErrorCorrection::HIGH->recoveryRate(), ErrorCorrection::QUARTILE->recoveryRate());
    }

    public function test_error_correction_values(): void
    {
        self::assertSame('L', ErrorCorrection::LOW->value);
        self::assertSame('H', ErrorCorrection::HIGH->value);
    }

    public function test_image_format_mime_types(): void
    {
        self::assertSame('image/svg+xml', ImageFormat::SVG->mimeType());
        self::assertSame('image/png', ImageFormat::PNG->mimeType());
    }

    public function test_image_format_extensions(): void
    {
        self::assertSame('svg', ImageFormat::SVG->extension());
        self::assertSame('png', ImageFormat::PNG->extension());
    }
}
