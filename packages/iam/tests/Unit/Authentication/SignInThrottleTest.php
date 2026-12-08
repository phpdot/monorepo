<?php

declare(strict_types=1);

/**
 * The default sign-in throttle: an account is closed to the address that guessed at it, and an
 * address at its own mark.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\Authentication;

use PHPdot\Iam\Authentication\SignInThrottle;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Identities\IdentityContext;
use PHPdot\Iam\Identities\Request\WebRequestDetails;
use PHPdot\RateLimit\Config\RateLimitConfig;
use PHPdot\RateLimit\RateLimiter;
use PHPdot\RateLimit\Store\MemoryLimitStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SignInThrottleTest extends TestCase
{
    private int $now = 1_800_000_000;

    private IdentityContext $context;

    private SignInThrottle $throttle;

    protected function setUp(): void
    {
        $this->context = new IdentityContext();
        $this->throttle = new SignInThrottle(new RateLimiter(new MemoryLimitStore(fn(): int => $this->now), new RateLimitConfig()), $this->context, new IamConfig());
        $this->from('198.51.100.7');
    }

    #[Test]
    public function attemptsCloseAnAccountOnlyToTheAddressThatMadeThem(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            self::assertTrue($this->throttle->allows('account:ada@example.test'), "attempt {$attempt}");
        }

        self::assertFalse($this->throttle->allows('account:ADA@example.test'), 'the sixth, however the account is spelled');

        $this->from('203.0.113.9');

        self::assertTrue($this->throttle->allows('account:ada@example.test'), 'the owner is never locked out from elsewhere');
    }

    #[Test]
    public function aGoodSignInForgivesThePairAndLeavesTheAddressCounted(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->throttle->allows('account:ada@example.test');
        }

        $this->throttle->clear('account:ada@example.test');

        self::assertTrue($this->throttle->allows('account:ada@example.test'));

        for ($attempt = 1; $attempt <= 15; $attempt++) {
            self::assertTrue($this->throttle->allows("account:other{$attempt}@example.test"), "address attempt {$attempt}");
        }

        self::assertFalse($this->throttle->allows('account:last@example.test'), 'success took back only its own attempt: 4 + 1 + 15 stand, this is the 21st');
    }

    #[Test]
    public function oneAddressIsClosedAtItsOwnMarkWhateverAccountsItTries(): void
    {
        for ($attempt = 1; $attempt <= 20; $attempt++) {
            self::assertTrue($this->throttle->allows("account:person{$attempt}@example.test"));
        }

        self::assertFalse($this->throttle->allows('account:fresh@example.test'));

        $this->from('203.0.113.9');

        self::assertTrue($this->throttle->allows('account:fresh@example.test'));
    }

    #[Test]
    public function everyCounterRunsOutByItselfAndAFailureCountsNothingMore(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            self::assertTrue($this->throttle->allows('account:ada@example.test'));
            $this->throttle->registerFailure('account:ada@example.test');
        }

        self::assertFalse($this->throttle->allows('account:ada@example.test'), 'five attempts were counted, not ten');

        $this->now += 899;

        self::assertFalse($this->throttle->allows('account:ada@example.test'));

        $this->now += 1;

        self::assertTrue($this->throttle->allows('account:ada@example.test'), 'the window runs from the first attempt and is not pushed by later ones');
    }

    #[Test]
    public function addressesInOneIpv6BlockAreCountedAsOneAndRequestsWithoutAnAddressShareOneCounter(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->from('2001:db8:1:2::' . $attempt);
            $this->throttle->allows('account:ada@example.test');
        }

        $this->from('2001:db8:1:2:ffff::1');
        self::assertFalse($this->throttle->allows('account:ada@example.test'));

        $this->from('2001:db8:1:3::1');
        self::assertTrue($this->throttle->allows('account:ada@example.test'));

        $this->context->setRequest(null);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            self::assertTrue($this->throttle->allows('account:ada@example.test'));
        }

        self::assertFalse($this->throttle->allows('account:ada@example.test'), 'rather than no counter at all');
    }

    #[Test]
    public function theMarksAndTheWindowComeFromTheSettings(): void
    {
        $throttle = new SignInThrottle(
            new RateLimiter(new MemoryLimitStore(fn(): int => $this->now), new RateLimitConfig()),
            $this->context,
            new IamConfig(throttleAccountAttempts: 2, throttleAddressAttempts: 3, throttleSeconds: 60),
        );

        self::assertSame([true, true, false], [$throttle->allows('account:a'), $throttle->allows('account:a'), $throttle->allows('account:a')]);
        self::assertFalse($throttle->allows('account:b'), 'the address is over its own mark of three');

        $this->now += 60;

        self::assertTrue($throttle->allows('account:a'));
    }

    private function from(string $ip): void
    {
        $this->context->setRequest(new WebRequestDetails(ip: $ip));
    }
}
