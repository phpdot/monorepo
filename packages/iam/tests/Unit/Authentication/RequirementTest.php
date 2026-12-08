<?php

declare(strict_types=1);

/**
 * A requirement names one factor, or several of which any one will do.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\Authentication;

use PHPdot\Iam\Authentication\Requirement;
use PHPdot\Iam\Exception\InvalidRequirementException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RequirementTest extends TestCase
{
    #[Test]
    public function aPlainRequirementIsMetByItsOneFactor(): void
    {
        $requirement = new Requirement('otp', ['digits' => 6]);

        self::assertSame('otp', $requirement->factor);
        self::assertSame([], $requirement->alternatives);
        self::assertSame(['otp'], $requirement->factors());
        self::assertTrue($requirement->metBy('otp'));
        self::assertFalse($requirement->metBy('passkey'));
    }

    #[Test]
    public function anyOfIsMetByAnyOfItsFactorsAndKeepsTheirOrder(): void
    {
        $requirement = Requirement::anyOf('totp', 'backup_code', 'passkey');

        self::assertSame('totp', $requirement->factor);
        self::assertSame(['backup_code', 'passkey'], $requirement->alternatives);
        self::assertSame(['totp', 'backup_code', 'passkey'], $requirement->factors());
        self::assertTrue($requirement->metBy('backup_code'));
        self::assertFalse($requirement->metBy('email'));
        self::assertSame(['totp'], Requirement::anyOf('totp')->factors());
    }

    #[Test]
    public function aRequirementMaySayHowLongASignInWaitsForIt(): void
    {
        self::assertNull(new Requirement('otp')->seconds);
        self::assertNull(Requirement::anyOf('totp', 'backup')->seconds);

        $waited = Requirement::anyOf('totp', 'backup')->within(300);

        self::assertSame(300, $waited->seconds);
        self::assertSame(['totp', 'backup'], $waited->factors());
        self::assertSame(['digits' => 6], new Requirement('otp', ['digits' => 6])->within(60)->params);

        foreach ([0, -5] as $never) {
            try {
                new Requirement('otp')->within($never);
                self::fail('a sign-in cannot wait no time at all');
            } catch (InvalidRequirementException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function aFactorIsNamedOnceAndIsNeverEmpty(): void
    {
        foreach ([
            static fn(): Requirement => new Requirement(''),
            static fn(): Requirement => Requirement::anyOf('totp', ''),
            static fn(): Requirement => Requirement::anyOf('totp', 'totp'),
            static fn(): Requirement => Requirement::anyOf('totp', 'passkey', 'passkey'),
        ] as $case => $make) {
            try {
                $make();
                self::fail("case {$case} was accepted");
            } catch (InvalidRequirementException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
