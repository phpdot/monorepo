<?php

declare(strict_types=1);

/**
 * A secret reads [redacted] everywhere it could be written down by accident.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Tests\Unit\Security;

use PHPdot\Contracts\Security\Secret;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class SecretTest extends TestCase
{
    #[Test]
    public function itGivesTheRawValueOnlyWhenAsked(): void
    {
        self::assertSame('s3cr3t-token', new Secret('s3cr3t-token')->reveal());
    }

    #[Test]
    public function asTextInJsonAndInADumpItIsRedacted(): void
    {
        $secret = new Secret('s3cr3t-token');

        self::assertSame('[redacted]', (string) $secret);
        self::assertSame('token=[redacted]', "token={$secret}");
        self::assertSame('{"token":"[redacted]"}', json_encode(['token' => $secret]));
        self::assertStringNotContainsString('s3cr3t', print_r($secret, true));

        ob_start();
        var_dump($secret);
        self::assertStringNotContainsString('s3cr3t', (string) ob_get_clean());
    }

    #[Test]
    public function aStackTraceNeverCarriesIt(): void
    {
        try {
            self::leak(new Secret('s3cr3t-token'));
        } catch (Throwable $failure) {
            self::assertStringNotContainsString('s3cr3t', $failure->getTraceAsString());
            self::assertStringNotContainsString('s3cr3t', print_r($failure->getTrace(), true));
        }
    }

    #[Test]
    public function itComparesWithATextOrAnotherSecret(): void
    {
        $secret = new Secret('s3cr3t-token');

        self::assertTrue($secret->equals('s3cr3t-token'));
        self::assertTrue($secret->equals(new Secret('s3cr3t-token')));
        self::assertFalse($secret->equals('s3cr3t-tokeN'));
        self::assertFalse($secret->equals(new Secret('')));
        self::assertFalse($secret->equals('[redacted]'));
    }

    private static function leak(Secret $secret): never
    {
        throw new RuntimeException('It failed with ' . $secret);
    }
}
