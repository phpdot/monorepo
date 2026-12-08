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
    public function exportedOrSerializedItNeverGivesItsValue(): void
    {
        $secret = new Secret('s3cr3t-token');

        self::assertStringNotContainsString('s3cr3t-token', var_export($secret, true));
        self::assertStringNotContainsString('s3cr3t-token', var_export(['inside' => ['an' => $secret]], true));

        ob_start();
        var_dump($secret);
        self::assertStringNotContainsString('s3cr3t-token', (string) ob_get_clean());

        try {
            $stored = serialize($secret);
        } catch (Throwable) {
            $stored = '';
        }

        self::assertSame('', $stored, 'a secret is never written out whole');
        self::assertSame('s3cr3t-token', (clone $secret)->reveal());
    }

    #[Test]
    public function aStackTraceNeverCarriesIt(): void
    {
        try {
            self::leak(new Secret('s3cr3t-token'));
        } catch (Throwable $failure) {
            self::assertStringNotContainsString('s3cr3t', $failure->getTraceAsString());

            $given = 0;

            foreach ($failure->getTrace() as $frame) {
                foreach ($frame['args'] ?? [] as $argument) {
                    if ($argument instanceof Secret) {
                        $given++;
                        self::assertStringNotContainsString('s3cr3t', print_r($argument, true));
                    }

                    if (is_string($argument)) {
                        self::assertStringNotContainsString('s3cr3t', $argument);
                    }
                }
            }

            self::assertSame(filter_var(ini_get('zend.exception_ignore_args'), FILTER_VALIDATE_BOOL) ? 0 : 1, $given, 'where traces keep arguments, the secret was one of them and was looked at');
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
