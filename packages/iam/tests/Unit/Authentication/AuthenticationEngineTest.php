<?php

declare(strict_types=1);

namespace PHPdot\Iam\Tests\Unit\Authentication;

use PHPdot\Iam\Authentication\AuthenticationEngine;
use PHPdot\Iam\Authentication\AuthenticationResult;
use PHPdot\Iam\Authentication\CacheSignInCutoff;
use PHPdot\Iam\Authentication\Contract\CredentialsInterface;
use PHPdot\Iam\Authentication\Contract\LoginThrottleInterface;
use PHPdot\Iam\Authentication\Contract\NamesNoAccountInterface;
use PHPdot\Iam\Authentication\Contract\ProvenElsewhereInterface;
use PHPdot\Iam\Authentication\NullThrottle;
use PHPdot\Iam\Authentication\PasswordCredentials;
use PHPdot\Iam\Authentication\PendingAuth;
use PHPdot\Iam\Authentication\Requirement;
use PHPdot\Iam\Authentication\RequirementSet;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Identities\Types\UserIdentity;
use PHPdot\Iam\Tests\Support\ArrayCache;
use PHPdot\Iam\Tests\Support\FrozenClock;
use PHPdot\Iam\Tests\Support\TickingClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

final class AuthenticationEngineTest extends TestCase
{
    #[Test]
    public function beginFailsWhenNoStageSupportsTheCredentials(): void
    {
        $engine = $this->engine(stages: [], policy: $this->policy(null), store: $store = new MemoryPendingAuthStore());

        $result = $engine->attempt(new PasswordCredentials('alice', 'pw'));

        self::assertTrue($result->isFailed());
        self::assertSame('no_supporting_stage', $result->reason);
        self::assertNull($store->get());
    }

    #[Test]
    public function beginAuthenticatesImmediatelyWhenPolicyRequiresNothing(): void
    {
        $alice = new UserIdentity('alice');
        $engine = $this->engine(
            stages: [$this->passwordStage($alice)],
            policy: $this->policy(null),
            store: new MemoryPendingAuthStore(),
        );

        $result = $engine->attempt(new PasswordCredentials('alice', 'pw'));

        self::assertTrue($result->isAuthenticated());
        self::assertEquals($alice, $result->identity);
    }

    #[Test]
    public function beginFailsWhenARequiredFactorHasNoStage(): void
    {
        $alice = new UserIdentity('alice');
        $engine = $this->engine(
            stages: [$this->passwordStage($alice)],
            policy: $this->policy(new RequirementSet([new Requirement('totp')])),
            store: $store = new MemoryPendingAuthStore(),
        );

        $result = $engine->attempt(new PasswordCredentials('alice', 'pw'));

        self::assertTrue($result->isFailed());
        self::assertSame('unsatisfiable_requirement', $result->reason);
        self::assertNull($store->get());
    }

    #[Test]
    public function beginPersistsPendingWhenFurtherProofsAreRequired(): void
    {
        $alice = new UserIdentity('alice');
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->otpStage($alice)],
            policy: $this->policy(new RequirementSet([new Requirement('otp')])),
            store: $store,
        );

        $result = $engine->attempt(new PasswordCredentials('alice', 'pw'));

        self::assertTrue($result->isPending());
        self::assertNotNull($store->get());
        self::assertSame(0, $store->get()->satisfied);
    }

    #[Test]
    public function resumeRejectsWrongCredentialButKeepsPending(): void
    {
        $alice = new UserIdentity('alice');
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->otpStage($alice)],
            policy: $this->policy(new RequirementSet([new Requirement('otp')])),
            store: $store,
        );

        $engine->attempt(new PasswordCredentials('alice', 'pw'));
        self::assertNotNull($store->get());

        $result = $engine->attempt(new PasswordCredentials('alice', 'pw'));

        self::assertTrue($result->isFailed());
        self::assertSame('unexpected_factor', $result->reason);
        self::assertNotNull($store->get(), 'pending must be retained for the correct factor');
    }

    #[Test]
    public function resumeFailsAndClearsWhenTheProofFails(): void
    {
        $alice = new UserIdentity('alice');
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->otpStage($alice, success: false)],
            policy: $this->policy(new RequirementSet([new Requirement('otp')])),
            store: $store,
        );

        $engine->attempt(new PasswordCredentials('alice', 'pw'));
        $result = $engine->attempt(new OtpCredentials('wrong'));

        self::assertTrue($result->isFailed());
        self::assertSame('bad_code', $result->reason);
        self::assertNull($store->get());
    }

    #[Test]
    public function resumeRejectsAFactorProvingADifferentIdentity(): void
    {
        $alice = new UserIdentity('alice');
        $bob = new UserIdentity('bob');
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->otpStage($bob)],
            policy: $this->policy(new RequirementSet([new Requirement('otp')])),
            store: $store,
        );

        $engine->attempt(new PasswordCredentials('alice', 'pw'));
        $result = $engine->attempt(new OtpCredentials('code'));

        self::assertTrue($result->isFailed());
        self::assertSame('factor_identity_mismatch', $result->reason);
        self::assertNull($store->get());
    }

    #[Test]
    public function resumeCompletesAndClearsOnTheLastFactor(): void
    {
        $alice = new UserIdentity('alice');
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->otpStage($alice)],
            policy: $this->policy(new RequirementSet([new Requirement('otp')])),
            store: $store,
        );

        $engine->attempt(new PasswordCredentials('alice', 'pw'));
        $result = $engine->attempt(new OtpCredentials('correct'));

        self::assertTrue($result->isAuthenticated());
        self::assertEquals($alice, $result->identity);
        self::assertNull($store->get());
    }

    #[Test]
    public function resumeAdvancesThroughMultipleOrderedFactors(): void
    {
        $alice = new UserIdentity('alice');
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->otpStage($alice), $this->emailStage($alice)],
            policy: $this->policy(new RequirementSet([new Requirement('otp'), new Requirement('email')])),
            store: $store,
        );

        $first = $engine->attempt(new PasswordCredentials('alice', 'pw'));
        self::assertTrue($first->isPending());
        self::assertSame(0, $store->get()?->satisfied);

        $second = $engine->attempt(new OtpCredentials('correct'));
        self::assertTrue($second->isPending());
        self::assertSame('email', $store->get()->current()->factor);

        $third = $engine->attempt(new EmailCredentials('token'));
        self::assertTrue($third->isAuthenticated());
        self::assertNull($store->get());
    }

    #[Test]
    public function anExpiredPendingFailsClosedAndClears(): void
    {
        $alice = new UserIdentity('alice');
        $clock = new FrozenClock(1_000_000);
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->otpStage($alice)],
            policy: $this->policy(new RequirementSet([new Requirement('otp')])),
            store: $store,
            clock: $clock,
            pendingTtl: 300,
        );

        $engine->attempt(new PasswordCredentials('alice', 'pw'));
        self::assertNotNull($store->get());

        $clock->advance(301);

        $result = $engine->attempt(new OtpCredentials('correct'));

        self::assertTrue($result->isFailed());
        self::assertSame('pending_expired', $result->reason);
        self::assertNull($store->get());
    }

    #[Test]
    public function anInconsistentCompletePendingIsRejectedAsAFailure(): void
    {
        $alice = new UserIdentity('alice');
        $store = new MemoryPendingAuthStore();
        $store->put(new PendingAuth($alice, new RequirementSet([new Requirement('otp')]), 1, [], null, ['password']));
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->otpStage($alice)],
            policy: $this->policy(new RequirementSet([new Requirement('otp')])),
            store: $store,
        );

        $result = $engine->attempt(new OtpCredentials('correct'));

        self::assertTrue($result->isFailed());
        self::assertSame('inconsistent_pending', $result->reason);
        self::assertNull($store->get());
    }

    #[Test]
    public function resumeReConsultsThePolicyWithMergedAttributesAndFullProof(): void
    {
        $alice = new UserIdentity('alice');
        $policy = new FakePolicy();
        $policy->scripted = [
            new RequirementSet([new Requirement('otp')]),
            new RequirementSet([new Requirement('otp'), new Requirement('email')]),
        ];
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->otpStage($alice), $this->emailStage($alice)],
            policy: $policy,
            store: $store,
        );

        $engine->attempt(new PasswordCredentials('alice', 'pw'), ['country' => 'home', 'device' => 'laptop']);
        $result = $engine->attempt(new OtpCredentials('correct'), ['country' => 'far']);

        $second = $policy->seen[1];

        self::assertSame(['password', 'otp'], $second->completedFactors, 'the full proof is visible to the re-consulted policy');
        self::assertSame('far', $second->attributes['country'], 'fresh request attributes override the frozen snapshot');
        self::assertSame('laptop', $second->attributes['device'], 'unoverridden snapshot attributes survive');
        self::assertTrue($result->isPending());
        self::assertSame('email', $store->get()?->current()->factor, 'a tightened policy adds its new demand mid-flow');
    }

    #[Test]
    public function aPolicyThatRelentsCompletesTheLoginEarly(): void
    {
        $alice = new UserIdentity('alice');
        $policy = new FakePolicy();
        $policy->scripted = [
            new RequirementSet([new Requirement('otp'), new Requirement('email')]),
            null,
        ];
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->otpStage($alice), $this->emailStage($alice)],
            policy: $policy,
            store: $store,
        );

        $engine->attempt(new PasswordCredentials('alice', 'pw'));
        $result = $engine->attempt(new OtpCredentials('correct'));

        self::assertTrue($result->isAuthenticated());
        self::assertNull($store->get());
    }

    #[Test]
    public function aClosedThrottleRefusesBeforeAnyStageRuns(): void
    {
        $alice = new UserIdentity('alice');
        $throttle = new CountingThrottle();
        $throttle->closed = true;
        $engine = $this->engine(
            stages: [$this->passwordStage($alice)],
            policy: $this->policy(null),
            store: new MemoryPendingAuthStore(),
            throttle: $throttle,
        );

        $result = $engine->attempt(new PasswordCredentials('alice', 'pw'));

        self::assertTrue($result->isFailed());
        self::assertSame('throttled', $result->reason);
        self::assertSame([], $throttle->failures, 'a refused attempt accumulates nothing');
    }

    #[Test]
    public function failedAttemptsRegisterAgainstTheAccountKey(): void
    {
        $throttle = new CountingThrottle();
        $engine = $this->engine(
            stages: [$this->passwordStage(new UserIdentity('alice'), success: false)],
            policy: $this->policy(null),
            store: new MemoryPendingAuthStore(),
            throttle: $throttle,
        );

        $result = $engine->attempt(new PasswordCredentials('alice', 'wrong'));

        self::assertTrue($result->isFailed());
        self::assertSame(['account:alice'], $throttle->failures);
    }

    #[Test]
    public function aCompletedLoginClearsTheThrottleKey(): void
    {
        $throttle = new CountingThrottle();
        $engine = $this->engine(
            stages: [$this->passwordStage(new UserIdentity('alice'))],
            policy: $this->policy(null),
            store: new MemoryPendingAuthStore(),
            throttle: $throttle,
        );

        $result = $engine->attempt(new PasswordCredentials('alice', 'pw'));

        self::assertTrue($result->isAuthenticated());
        self::assertSame(['account:alice'], $throttle->cleared);
    }

    #[Test]
    public function aSignInOfTwoStepsClearsTheThrottleOnlyWhenItIsWhole(): void
    {
        $alice = new UserIdentity('alice');
        $throttle = new CountingThrottle();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->otpStage($alice)],
            policy: $this->policy(new RequirementSet([new Requirement('otp')])),
            store: new MemoryPendingAuthStore(),
            throttle: $throttle,
        );

        self::assertTrue($engine->attempt(new PasswordCredentials('alice', 'pw'))->isPending());
        self::assertSame([], $throttle->cleared, 'a right password alone clears nothing');

        self::assertTrue($engine->attempt(new OtpCredentials('code'))->isAuthenticated());
        self::assertSame(['pending:user:alice', 'account:alice'], $throttle->cleared, 'the step that finished it, and the account the sign-in began under');
    }

    #[Test]
    public function theAccountIsRememberedThroughEveryStepAndAWrongStepClearsNothing(): void
    {
        $alice = new UserIdentity('alice');
        $throttle = new CountingThrottle();
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->checkingOtpStage($alice), $this->emailStage($alice)],
            policy: $this->policy(new RequirementSet([new Requirement('otp'), new Requirement('email')])),
            store: $store,
            throttle: $throttle,
            pendingTries: 2,
        );

        $engine->attempt(new PasswordCredentials('alice', 'pw'));
        self::assertSame('account:alice', $store->get()?->account);

        $engine->attempt(new OtpCredentials('wrong'));
        self::assertSame('account:alice', $store->get()->account);

        self::assertTrue($engine->attempt(new OtpCredentials('correct'))->isPending());
        self::assertSame('account:alice', $store->get()->account);
        self::assertSame([], $throttle->cleared);

        self::assertTrue($engine->attempt(new EmailCredentials('token'))->isAuthenticated());
        self::assertSame(['pending:user:alice', 'account:alice'], $throttle->cleared);
    }

    #[Test]
    public function aSignInThatEndsOnAWrongStepLeavesTheAccountCounted(): void
    {
        $alice = new UserIdentity('alice');
        $throttle = new CountingThrottle();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->otpStage($alice, success: false)],
            policy: $this->policy(new RequirementSet([new Requirement('otp')])),
            store: new MemoryPendingAuthStore(),
            throttle: $throttle,
        );

        $engine->attempt(new PasswordCredentials('alice', 'pw'));
        $engine->attempt(new OtpCredentials('wrong'));

        self::assertSame([], $throttle->cleared);
        self::assertSame(['pending:user:alice'], $throttle->failures);
    }

    #[Test]
    public function aThrottledResumeKeepsThePendingLogin(): void
    {
        $alice = new UserIdentity('alice');
        $throttle = new CountingThrottle();
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->otpStage($alice)],
            policy: $this->policy(new RequirementSet([new Requirement('otp')])),
            store: $store,
            throttle: $throttle,
        );

        $engine->attempt(new PasswordCredentials('alice', 'pw'));
        self::assertNotNull($store->get());

        $throttle->closed = true;
        $result = $engine->attempt(new OtpCredentials('correct'));

        self::assertTrue($result->isFailed());
        self::assertSame('throttled', $result->reason);
        self::assertNotNull($store->get(), 'a throttled resume keeps the pending for after the cooldown');
        self::assertSame([], $throttle->failures);
    }

    #[Test]
    public function aRequirementOfSeveralFactorsIsMetByWhicheverOneIsProven(): void
    {
        $alice = new UserIdentity('alice');

        foreach ([[new OtpCredentials('correct'), 'otp'], [new EmailCredentials('token'), 'email']] as [$proof, $factor]) {
            $store = new MemoryPendingAuthStore();
            $policy = $this->policy(new RequirementSet([Requirement::anyOf('otp', 'email')]));
            $engine = $this->engine(
                stages: [$this->passwordStage($alice), $this->checkingOtpStage($alice), $this->emailStage($alice)],
                policy: $policy,
                store: $store,
            );

            self::assertTrue($engine->attempt(new PasswordCredentials('alice', 'pw'))->isPending());
            self::assertTrue($engine->attempt($proof)->isAuthenticated(), $factor);
            self::assertNull($store->get());
            self::assertSame(['password', $factor], $policy->seen[1]->completedFactors, 'the policy is told which one was proven');
        }
    }

    #[Test]
    public function aRequirementOfSeveralFactorsNeedsOnlyOneOfThemToHaveAStage(): void
    {
        $alice = new UserIdentity('alice');
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->emailStage($alice)],
            policy: $this->policy(new RequirementSet([Requirement::anyOf('otp', 'email')])),
            store: $store,
        );

        self::assertTrue($engine->attempt(new PasswordCredentials('alice', 'pw'))->isPending());
        self::assertSame('unexpected_factor', $engine->attempt(new PasswordCredentials('alice', 'pw'))->reason);
        self::assertNotNull($store->get());
        self::assertTrue($engine->attempt(new EmailCredentials('token'))->isAuthenticated());

        $none = $this->engine(
            stages: [$this->passwordStage($alice)],
            policy: $this->policy(new RequirementSet([Requirement::anyOf('otp', 'email')])),
            store: new MemoryPendingAuthStore(),
        );

        self::assertSame('unsatisfiable_requirement', $none->attempt(new PasswordCredentials('alice', 'pw'))->reason);
    }

    #[Test]
    public function aFactorOutsideTheRequirementIsNotTakenAndAWrongOneOfThemFails(): void
    {
        $alice = new UserIdentity('alice');
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->checkingOtpStage($alice), $this->emailStage($alice)],
            policy: $this->policy(new RequirementSet([Requirement::anyOf('otp', 'passkey'), new Requirement('email')])),
            store: $store,
            pendingTries: 2,
        );

        $engine->attempt(new PasswordCredentials('alice', 'pw'));

        self::assertSame('unexpected_factor', $engine->attempt(new EmailCredentials('token'))->reason, 'email is the next step, not this one');
        self::assertSame('bad_code', $engine->attempt(new OtpCredentials('wrong'))->reason);
        self::assertTrue($engine->attempt(new OtpCredentials('correct'))->isPending());
        self::assertSame(['email'], $store->get()?->current()->factors());
        self::assertSame(['password', 'otp'], $store->get()->provenFactors);
        self::assertTrue($engine->attempt(new EmailCredentials('token'))->isAuthenticated());
    }

    #[Test]
    public function aWaitingSignInBegunBeforeTheCutOffIsEndedBeforeItsAnswerIsRead(): void
    {
        $alice = new UserIdentity('alice');
        $clock = new TickingClock();
        $cutoff = new CacheSignInCutoff(new ArrayCache(static fn(): int => $clock->at), new IamConfig(), clock: $clock);
        $asked = 0;
        $otp = new FakeStage('otp', OtpCredentials::class, static function () use (&$asked, $alice): AuthenticationResult {
            $asked++;

            return AuthenticationResult::authenticated($alice);
        });
        $store = new MemoryPendingAuthStore();
        $throttle = new CountingThrottle();
        $engine = new AuthenticationEngine([$this->passwordStage($alice), $otp], $this->policy(new RequirementSet([new Requirement('otp')])), $store, $clock, 300, $throttle, 5, $cutoff);

        self::assertTrue($engine->attempt(new PasswordCredentials('alice', 'pw'))->isPending());
        self::assertSame((float) $clock->at, $store->get()?->began);

        $clock->pass(20);
        $cutoff->mark('bob', 'user');
        $cutoff->mark('alice', 'admin');

        self::assertNotNull($store->get());

        $cutoff->mark('alice', 'user');
        $result = $engine->attempt(new OtpCredentials('right'));

        self::assertSame('pending_cut_off', $result->reason);
        self::assertNull($store->get());
        self::assertSame(0, $asked, 'the answer was never read');
        self::assertSame([], $throttle->failures, 'and nothing was counted against anyone');
        self::assertSame([], $throttle->cleared);

        $clock->pass(1);

        self::assertTrue($engine->attempt(new PasswordCredentials('alice', 'pw'))->isPending(), 'a sign-in begun after the mark');
        self::assertTrue($engine->attempt(new OtpCredentials('right'))->isAuthenticated());
        self::assertSame(1, $asked);
    }

    #[Test]
    public function aCutOffMadeWhileTheFirstProofWasBeingCheckedStillEndsTheSignIn(): void
    {
        $alice = new UserIdentity('alice');
        $clock = new TickingClock();
        $cutoff = new CacheSignInCutoff(new ArrayCache(static fn(): int => $clock->at), new IamConfig(), clock: $clock);
        $slowPassword = new FakeStage('password', PasswordCredentials::class, static function () use ($clock, $cutoff, $alice): AuthenticationResult {
            $clock->pass(1);
            $cutoff->mark('alice', 'user');
            $clock->pass(1);

            return AuthenticationResult::authenticated($alice);
        });
        $store = new MemoryPendingAuthStore();
        $engine = new AuthenticationEngine([$slowPassword, $this->otpStage($alice)], $this->policy(new RequirementSet([new Requirement('otp')])), $store, $clock, 300, new NullThrottle(), 1, $cutoff);
        $asked = $clock->at;

        self::assertTrue($engine->attempt(new PasswordCredentials('alice', 'the old password'))->isPending());
        self::assertSame((float) $asked, $store->get()?->began, 'the sign-in began when it was asked, not when the check came back');
        self::assertSame('pending_cut_off', $engine->attempt(new OtpCredentials('code'))->reason, 'the password it proved was changed under it');
    }

    #[Test]
    public function aCutOffMadeWhileTheLastStepWasBeingCheckedStillEndsTheSignIn(): void
    {
        $alice = new UserIdentity('alice');
        $clock = new TickingClock();
        $cutoff = new CacheSignInCutoff(new ArrayCache(static fn(): int => $clock->at), new IamConfig(), clock: $clock);
        $slowOtp = new FakeStage('otp', OtpCredentials::class, static function () use ($clock, $cutoff, $alice): AuthenticationResult {
            $clock->pass(1);
            $cutoff->mark('alice', 'user');

            return AuthenticationResult::authenticated($alice);
        });
        $store = new MemoryPendingAuthStore();
        $throttle = new CountingThrottle();
        $engine = new AuthenticationEngine([$this->passwordStage($alice), $slowOtp], $this->policy(new RequirementSet([new Requirement('otp')])), $store, $clock, 300, $throttle, 1, $cutoff);

        $engine->attempt(new PasswordCredentials('alice', 'pw'));
        $result = $engine->attempt(new OtpCredentials('code'));

        self::assertSame('pending_cut_off', $result->reason);
        self::assertNull($result->identity);
        self::assertNull($store->get());
        self::assertSame([], $throttle->cleared, 'nothing is forgiven for a sign-in that did not happen');
    }

    #[Test]
    public function withoutACutOffNothingIsAskedAndAStepKeepsWhenTheSignInBegan(): void
    {
        $alice = new UserIdentity('alice');
        $clock = new TickingClock();
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->checkingOtpStage($alice), $this->emailStage($alice)],
            policy: $this->policy(new RequirementSet([new Requirement('otp'), new Requirement('email')])),
            store: $store,
            clock: $clock,
            pendingTries: 3,
        );

        $engine->attempt(new PasswordCredentials('alice', 'pw'));
        $began = (float) $clock->at;
        $id = $store->get()?->id;
        $clock->pass(5);
        $engine->attempt(new OtpCredentials('wrong'));

        self::assertSame($began, $store->get()?->began);
        self::assertSame($id, $store->get()->id);

        $clock->pass(5);
        $engine->attempt(new OtpCredentials('correct'));

        self::assertSame($began, $store->get()->began, 'the next step is the same sign-in');
        self::assertSame($id, $store->get()->id, 'the next step is the same sign-in');
        self::assertTrue($engine->attempt(new EmailCredentials('token'))->isAuthenticated());
    }

    #[Test]
    public function twoSignInsBegunInTheSameInstantAreStillTwo(): void
    {
        $alice = new UserIdentity('alice');
        $clock = new FrozenClock(1_800_000_000);
        $ids = [];

        foreach ([1, 2] as $_) {
            $store = new MemoryPendingAuthStore();
            $this->engine([$this->passwordStage($alice), $this->emailStage($alice)], $this->policy(new RequirementSet([new Requirement('email')])), $store, $clock)
                ->attempt(new PasswordCredentials('alice', 'pw'));
            $ids[] = $store->get()?->id;
        }

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', (string) $ids[0]);
        self::assertNotSame($ids[0], $ids[1]);
    }

    #[Test]
    public function credentialsThatNameNoAccountAreThrottledUnderOneKeyThatSaysSo(): void
    {
        $alice = new UserIdentity('alice');
        $throttle = new CountingThrottle();
        $nameless = new class implements CredentialsInterface, NamesNoAccountInterface {};
        $stage = new FakeStage('passkey', $nameless::class, static fn(): AuthenticationResult => AuthenticationResult::authenticated($alice));
        $engine = $this->engine(stages: [$stage], policy: $this->policy(RequirementSet::none()), store: new MemoryPendingAuthStore(), throttle: $throttle);

        self::assertTrue($engine->attempt($nameless)->isAuthenticated());
        self::assertSame([LoginThrottleInterface::NO_ACCOUNT], $throttle->cleared);

        $throttle->closed = true;

        self::assertSame('throttled', $engine->attempt($nameless)->reason);
    }

    #[Test]
    public function credentialsProvenElsewhereAreNotThrottledButTheStepsAfterThemAre(): void
    {
        $alice = new UserIdentity('alice');
        $throttle = new CountingThrottle();
        $throttle->closed = true;
        $vouched = new class implements CredentialsInterface, ProvenElsewhereInterface {};
        $provider = new class {
            public bool $known = true;
        };
        $stage = new FakeStage('provider', $vouched::class, static function () use ($alice, $provider): AuthenticationResult {
            return $provider->known ? AuthenticationResult::authenticated($alice) : AuthenticationResult::failed('provider_unknown');
        });
        $store = new MemoryPendingAuthStore();
        $policy = $this->policy(RequirementSet::none());
        $engine = $this->engine(stages: [$stage, $this->otpStage($alice)], policy: $policy, store: $store, throttle: $throttle);

        self::assertTrue($engine->attempt($vouched)->isAuthenticated(), 'a closed throttle does not stop what another party already proved');

        $provider->known = false;

        self::assertSame('provider_unknown', $engine->attempt($vouched)->reason);
        self::assertSame([[], []], [$throttle->failures, $throttle->cleared], 'and nothing is counted or forgiven for it');

        $provider->known = true;
        $policy->next = new RequirementSet([new Requirement('otp')]);

        self::assertTrue($engine->attempt($vouched)->isPending());
        self::assertSame('', $store->get()?->account);
        self::assertSame('throttled', $engine->attempt(new OtpCredentials('123456'))->reason, 'the step that follows is an ordinary attempt');

        $throttle->closed = false;

        self::assertTrue($engine->attempt(new OtpCredentials('123456'))->isAuthenticated());
        self::assertSame(['pending:user:alice'], $throttle->cleared);
    }

    #[Test]
    public function aStepWaitsAsLongAsItsRequirementSaysAndOtherwiseAsLongAsTheEngineDoes(): void
    {
        $alice = new UserIdentity('alice');
        $clock = new TickingClock();
        $store = new MemoryPendingAuthStore();
        $policy = new FakePolicy();
        $policy->next = new RequirementSet([new Requirement('otp')->within(600), new Requirement('email')]);
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->checkingOtpStage($alice), $this->emailStage($alice)],
            policy: $policy,
            store: $store,
            clock: $clock,
            pendingTtl: 300,
            pendingTries: 3,
        );
        $began = $clock->at;

        $engine->attempt(new PasswordCredentials('alice', 'pw'));
        self::assertSame($began + 600, $store->get()?->expiresAt?->getTimestamp(), 'the first step says ten minutes');

        $clock->pass(100);
        $engine->attempt(new OtpCredentials('wrong'));
        self::assertSame($began + 600, $store->get()->expiresAt->getTimestamp(), 'a wrong answer buys no time');

        $clock->pass(400);
        self::assertTrue($engine->attempt(new OtpCredentials('correct'))->isPending(), 'still inside its ten minutes');
        self::assertSame($began + 600, $store->get()->expiresAt->getTimestamp(), 'the next step says nothing: the sign-in keeps the end it had');

        $policy->next = new RequirementSet([new Requirement('otp')->within(600), new Requirement('email')->within(60)]);
        $store->clear();
        $again = $clock->at;
        $engine->attempt(new PasswordCredentials('alice', 'pw'));
        $clock->pass(30);
        $engine->attempt(new OtpCredentials('correct'));

        self::assertSame($again + 30 + 60, $store->get()?->expiresAt?->getTimestamp(), 'a step that says how long starts its own wait when it is reached');

        $clock->pass(60);

        self::assertSame('pending_expired', $engine->attempt(new EmailCredentials('token'))->reason);
    }

    #[Test]
    public function withMoreTriesAWrongProofKeepsThePendingSignInUntilTheLastOne(): void
    {
        $alice = new UserIdentity('alice');
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->checkingOtpStage($alice)],
            policy: $this->policy(new RequirementSet([new Requirement('otp')])),
            store: $store,
            pendingTries: 3,
        );

        $engine->attempt(new PasswordCredentials('alice', 'pw'));
        self::assertSame(0, $store->get()?->tries);

        foreach ([1, 2] as $wrong) {
            $result = $engine->attempt(new OtpCredentials('wrong'));

            self::assertTrue($result->isFailed());
            self::assertSame('bad_code', $result->reason, 'the stage says why');
            self::assertSame($wrong, $store->get()->tries);
            self::assertSame('otp', $store->get()->current()->factor);
        }

        $result = $engine->attempt(new OtpCredentials('wrong'));

        self::assertSame('bad_code', $result->reason);
        self::assertNull($store->get(), 'the last try was wrong: the sign-in starts over');
    }

    #[Test]
    public function aRightProofAfterWrongOnesStillSignsIn(): void
    {
        $alice = new UserIdentity('alice');
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->checkingOtpStage($alice)],
            policy: $this->policy(new RequirementSet([new Requirement('otp')])),
            store: $store,
            pendingTries: 3,
        );

        $engine->attempt(new PasswordCredentials('alice', 'pw'));
        $engine->attempt(new OtpCredentials('wrong'));
        $engine->attempt(new OtpCredentials('wrong'));
        $result = $engine->attempt(new OtpCredentials('correct'));

        self::assertTrue($result->isAuthenticated());
        self::assertNull($store->get());
    }

    #[Test]
    public function onlyAWrongProofSpendsATry(): void
    {
        $alice = new UserIdentity('alice');
        $throttle = new CountingThrottle();
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->checkingOtpStage($alice), $this->emailStage($alice)],
            policy: $this->policy(new RequirementSet([new Requirement('otp')])),
            store: $store,
            throttle: $throttle,
            pendingTries: 2,
        );

        $engine->attempt(new PasswordCredentials('alice', 'pw'));

        self::assertSame('unexpected_factor', $engine->attempt(new EmailCredentials('token'))->reason);
        self::assertSame(0, $store->get()?->tries);

        $throttle->closed = true;
        self::assertSame('throttled', $engine->attempt(new OtpCredentials('wrong'))->reason);
        self::assertSame(0, $store->get()->tries);

        $throttle->closed = false;
        $engine->attempt(new OtpCredentials('wrong'));
        self::assertSame(1, $store->get()->tries);
    }

    #[Test]
    public function aProofOfSomeoneElseEndsThePendingSignInWhateverTriesAreLeft(): void
    {
        $alice = new UserIdentity('alice');
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->otpStage(new UserIdentity('bob'))],
            policy: $this->policy(new RequirementSet([new Requirement('otp')])),
            store: $store,
            pendingTries: 5,
        );

        $engine->attempt(new PasswordCredentials('alice', 'pw'));

        self::assertSame('factor_identity_mismatch', $engine->attempt(new OtpCredentials('code'))->reason);
        self::assertNull($store->get());
    }

    #[Test]
    public function theTriesBelongToTheWholeSignInNotToEachStep(): void
    {
        $alice = new UserIdentity('alice');
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine(
            stages: [$this->passwordStage($alice), $this->checkingOtpStage($alice), $this->emailStage($alice)],
            policy: $this->policy(new RequirementSet([new Requirement('otp'), new Requirement('email')])),
            store: $store,
            pendingTries: 2,
        );

        $engine->attempt(new PasswordCredentials('alice', 'pw'));
        $engine->attempt(new OtpCredentials('wrong'));
        $result = $engine->attempt(new OtpCredentials('correct'));

        self::assertTrue($result->isPending());
        self::assertSame('email', $store->get()?->current()->factor);
        self::assertSame(1, $store->get()->tries, 'a right step does not give the tries back');
    }

    /**
     * @param list<\PHPdot\Iam\Authentication\Contract\AuthenticationStageInterface> $stages
     */
    private function engine(
        array $stages,
        FakePolicy $policy,
        MemoryPendingAuthStore $store,
        ClockInterface $clock = new NativeClock(),
        int $pendingTtl = 300,
        LoginThrottleInterface $throttle = new NullThrottle(),
        int $pendingTries = 1,
    ): AuthenticationEngine {
        return new AuthenticationEngine($stages, $policy, $store, $clock, $pendingTtl, $throttle, $pendingTries);
    }

    private function policy(null|RequirementSet $next): FakePolicy
    {
        $policy = new FakePolicy();
        $policy->next = $next;

        return $policy;
    }

    private function passwordStage(UserIdentity $identity, bool $success = true): FakeStage
    {
        return new FakeStage(
            'password',
            PasswordCredentials::class,
            static fn(): AuthenticationResult => $success
                ? AuthenticationResult::authenticated($identity)
                : AuthenticationResult::failed('bad_password'),
        );
    }

    private function otpStage(UserIdentity $identity, bool $success = true): FakeStage
    {
        return new FakeStage(
            'otp',
            OtpCredentials::class,
            static fn(): AuthenticationResult => $success
                ? AuthenticationResult::authenticated($identity)
                : AuthenticationResult::failed('bad_code'),
        );
    }

    private function checkingOtpStage(UserIdentity $identity): FakeStage
    {
        return new FakeStage(
            'otp',
            OtpCredentials::class,
            static fn(CredentialsInterface $given): AuthenticationResult => $given instanceof OtpCredentials && $given->code === 'correct'
                ? AuthenticationResult::authenticated($identity)
                : AuthenticationResult::failed('bad_code'),
        );
    }

    private function emailStage(UserIdentity $identity): FakeStage
    {
        return new FakeStage(
            'email',
            EmailCredentials::class,
            static fn(): AuthenticationResult => AuthenticationResult::authenticated($identity),
        );
    }
}
