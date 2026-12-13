<?php

declare(strict_types=1);

/**
 * The authenticator app's codes: the reference values, and which step a code is taken for.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\SecondStep;

use PHPdot\Iam\SecondStep\AuthenticatorApp;
use PHPdot\Totp\Config\TotpConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AuthenticatorAppTest extends TestCase
{
    private const string RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    #[Test]
    public function theReferenceCodesOfRfc6238AreFoundAtTheirTimeStep(): void
    {
        $app = new AuthenticatorApp(new TotpConfig());

        foreach ([
            [59, '287082', 1],
            [1111111109, '081804', 37037036],
            [1111111111, '050471', 37037037],
            [1234567890, '005924', 41152263],
            [2000000000, '279037', 66666666],
        ] as [$at, $code, $step]) {
            self::assertSame($step, $app->step(self::RFC_SECRET, $code, $at), "at {$at}");
            self::assertSame($step, $app->step(self::RFC_SECRET, ' ' . substr($code, 0, 3) . ' ' . substr($code, 3), $at), 'however it is typed');
            self::assertSame($step, $app->step(self::RFC_SECRET, $code, $at + 30), 'the step just before is forgiven');
            self::assertNull($app->step(self::RFC_SECRET, $code, $at - 30), 'one ahead never is');
            self::assertNull($app->step(self::RFC_SECRET, $code, $at + 60));
        }

        foreach (['', '12345', '1234567', 'abcdef', '28708２'] as $odd) {
            self::assertNull($app->step(self::RFC_SECRET, $odd, 59));
        }

        self::assertNull($app->step('', '287082', 59));
        self::assertNull($app->step('not base32 !', '287082', 59));
    }

    #[Test]
    public function theAddressNamesTheIssuerAndTheAccountAndAFreshSecretIsTwentyBytes(): void
    {
        $app = new AuthenticatorApp(new TotpConfig('Example App'));
        $secret = $app->secret();

        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/D', $secret);
        self::assertNotSame($secret, $app->secret());

        $address = $app->address($secret, 'ada@example.com');

        self::assertStringStartsWith('otpauth://totp/', $address);
        self::assertStringContainsString('secret=' . $secret, $address);
        self::assertStringContainsString('issuer=Example%20App', $address);
        self::assertStringContainsString('ada%40example.com', $address);

        self::assertSame('', $app->address($secret, ''));
        self::assertSame('', $app->address('', 'ada@example.com'));
        self::assertSame('', new AuthenticatorApp(new TotpConfig())->address($secret, 'ada@example.com'), 'no issuer is configured: the package names none');
    }

    #[Test]
    public function itIsBuiltWithoutTotpsConfigurationAndMakesNoAddressThen(): void
    {
        $app = new AuthenticatorApp();

        self::assertSame('', $app->address($app->secret(), 'ada@example.com'));
    }
}
