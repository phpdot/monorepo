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

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Iam\Authentication\Contract\LoginThrottleInterface;
use PHPdot\Iam\Authentication\SignInThrottle;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Identities\IdentityContext;
use PHPdot\Iam\Identities\Request\WebRequestDetails;
use PHPdot\Iam\Tests\Support\ArrayContainer;
use PHPdot\Iam\Tests\Support\RecordingTracer;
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

    private RecordingTracer $tracer;

    protected function setUp(): void
    {
        $this->context = new IdentityContext();
        $this->tracer = new RecordingTracer();
        $this->throttle = new SignInThrottle(new RateLimiter(new MemoryLimitStore(fn(): int => $this->now), new RateLimitConfig()), $this->context, new IamConfig(), new ArrayContainer([TracerInterface::class => $this->tracer]));
        $this->from('198.51.100.7');
    }

    #[Test]
    public function attemptsCloseAnAccountOnlyToTheAddressThatMadeThem(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            self::assertTrue($this->throttle->allows('account:ada@example.com'), "attempt {$attempt}");
        }

        self::assertFalse($this->throttle->allows('account:ADA@example.com'), 'the sixth, however the account is spelled');

        $this->from('203.0.113.9');

        self::assertTrue($this->throttle->allows('account:ada@example.com'), 'the owner is never locked out from elsewhere');
    }

    #[Test]
    public function aGoodSignInForgivesThePairAndLeavesTheAddressCounted(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->throttle->allows('account:ada@example.com');
        }

        $this->throttle->clear('account:ada@example.com');

        self::assertTrue($this->throttle->allows('account:ada@example.com'));

        for ($attempt = 1; $attempt <= 15; $attempt++) {
            self::assertTrue($this->throttle->allows("account:other{$attempt}@example.com"), "address attempt {$attempt}");
        }

        self::assertFalse($this->throttle->allows('account:last@example.com'), 'success took back only its own attempt: 4 + 1 + 15 stand, this is the 21st');
    }

    #[Test]
    public function oneAddressIsClosedAtItsOwnMarkWhateverAccountsItTries(): void
    {
        for ($attempt = 1; $attempt <= 20; $attempt++) {
            self::assertTrue($this->throttle->allows("account:person{$attempt}@example.com"));
        }

        self::assertFalse($this->throttle->allows('account:fresh@example.com'));

        $this->from('203.0.113.9');

        self::assertTrue($this->throttle->allows('account:fresh@example.com'));
    }

    #[Test]
    public function everyCounterRunsOutByItselfAndAFailureCountsNothingMore(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            self::assertTrue($this->throttle->allows('account:ada@example.com'));
            $this->throttle->registerFailure('account:ada@example.com');
        }

        self::assertFalse($this->throttle->allows('account:ada@example.com'), 'five attempts were counted, not ten');

        $this->now += 899;

        self::assertFalse($this->throttle->allows('account:ada@example.com'));

        $this->now += 1;

        self::assertTrue($this->throttle->allows('account:ada@example.com'), 'the window runs from the first attempt and is not pushed by later ones');
    }

    #[Test]
    public function addressesInOneIpv6BlockAreCountedAsOneAndRequestsWithoutAnAddressShareOneCounter(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->from('2001:db8:1:2::' . $attempt);
            $this->throttle->allows('account:ada@example.com');
        }

        $this->from('2001:db8:1:2:ffff::1');
        self::assertFalse($this->throttle->allows('account:ada@example.com'));

        $this->from('2001:db8:1:3::1');
        self::assertTrue($this->throttle->allows('account:ada@example.com'));

        $this->context->setRequest(null);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            self::assertTrue($this->throttle->allows('account:ada@example.com'));
        }

        self::assertFalse($this->throttle->allows('account:ada@example.com'), 'rather than no counter at all');
    }

    #[Test]
    public function aSignInWithoutAClientAddressIsStillCountedAndIsReportedAsAMisconfiguration(): void
    {
        self::assertTrue($this->throttle->allows('account:ada@example.com'));
        self::assertSame([], $this->tracer->logs, 'a request with an address is nothing to report');

        foreach ([null, new WebRequestDetails(ip: ''), new WebRequestDetails(ip: 'not-an-address')] as $request) {
            $this->tracer->logs = [];
            $this->context->setRequest($request);

            self::assertTrue($this->throttle->allows('account:bob@example.com'));
            self::assertSame([['security', 'warning', 'signin.no_client_address']], array_map(static fn(array $log): array => [$log['channel'], $log['level'], $log['message']], $this->tracer->logs));
            self::assertStringNotContainsString('bob@example.com', json_encode($this->tracer->logs, JSON_THROW_ON_ERROR), 'the account is not written to the log');
        }

        $this->tracer->logs = [];
        $this->throttle->clear('account:bob@example.com');
        $this->throttle->registerFailure('account:bob@example.com');

        self::assertSame([], $this->tracer->logs, 'reported once per attempt, when it is asked');
    }

    #[Test]
    public function aSignInThatNamesNoAccountIsCountedForItsAddressAlone(): void
    {
        for ($attempt = 1; $attempt <= 20; $attempt++) {
            self::assertTrue($this->throttle->allows(LoginThrottleInterface::NO_ACCOUNT), "attempt {$attempt}: people behind one address do not close each other out at five");
        }

        $this->throttle->clear(LoginThrottleInterface::NO_ACCOUNT);

        self::assertTrue($this->throttle->allows(LoginThrottleInterface::NO_ACCOUNT), 'a right answer takes its own attempt off the address');
        self::assertFalse($this->throttle->allows(LoginThrottleInterface::NO_ACCOUNT), 'the address is at its own mark');
        self::assertFalse($this->throttle->allows('account:ada@example.com'), 'for whoever comes from it');

        $this->from('203.0.113.9');

        self::assertTrue($this->throttle->allows(LoginThrottleInterface::NO_ACCOUNT));
    }

    #[Test]
    public function theMarksAndTheWindowComeFromTheSettings(): void
    {
        $throttle = new SignInThrottle(
            new RateLimiter(new MemoryLimitStore(fn(): int => $this->now), new RateLimitConfig()),
            $this->context,
            new IamConfig(throttleAccountAttempts: 2, throttleAddressAttempts: 3, throttleSeconds: 60),
            null,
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
