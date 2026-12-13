<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Totp\Tests\Unit;

use PHPdot\Totp\Config\TotpConfig;
use PHPdot\Totp\Exception\InvalidParameterException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TotpConfigTest extends TestCase
{
    #[Test]
    public function anIssuerIsPlainTextAnAppCanShow(): void
    {
        self::assertSame('Acme', new TotpConfig('Acme')->issuer);
        self::assertSame('', new TotpConfig()->issuer, 'no address is made until the project names itself');

        foreach (['Acme: Mail', "Acme\n", str_repeat('a', 65)] as $wrong) {
            try {
                new TotpConfig($wrong);
                self::fail('an issuer an app cannot show was accepted: ' . $wrong);
            } catch (InvalidParameterException $refused) {
                self::assertStringStartsWith('config/totp.php: ', $refused->getMessage());
            }
        }
    }
}
