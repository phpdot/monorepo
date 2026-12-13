<?php

declare(strict_types=1);

/**
 * Policy-driven authentication engine — the mechanism, not the rules.
 *
 * A single attempt() does not walk a fixed list. It identifies the user (path
 * selected by AuthenticationStageInterface::supports()), asks the application's
 * AuthenticationPolicyInterface for the ordered proofs still required, and enforces them
 * one at a time. The first requirement not satisfiable from the current request
 * persists a PendingAuth and returns Pending; the next request resumes at the
 * cursor. A session is issued only once every requirement is met — and the
 * caller, not the engine, issues it via the AuthenticatorInterface.
 *
 * The engine never invents or reorders requirements (that is the policy's job)
 * and fails closed: a required factor with no matching stage never completes a
 * login. PendingAuth lives entirely here and is cleared before authorization or
 * AuthenticatorInterface::current() see anything.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authentication;

use PHPdot\Iam\Authentication\Contract\AuthenticationPolicyInterface;
use PHPdot\Iam\Authentication\Contract\AuthenticationStageInterface;
use PHPdot\Iam\Authentication\Contract\CredentialsInterface;
use PHPdot\Iam\Authentication\Contract\IdentifiesAccountInterface;
use PHPdot\Iam\Authentication\Contract\LoginThrottleInterface;
use PHPdot\Iam\Authentication\Contract\NamesNoAccountInterface;
use PHPdot\Iam\Authentication\Contract\PendingAuthStoreInterface;
use PHPdot\Iam\Authentication\Contract\ProvenElsewhereInterface;
use PHPdot\Iam\Authentication\Contract\SignInCutoffInterface;
use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

final readonly class AuthenticationEngine
{
    /**
     * @param list<AuthenticationStageInterface> $stages
     * @param ClockInterface $clock Reads the wall clock for pending-auth expiry
     * @param int $pendingTtl Seconds a half-finished login may live before it expires closed, when its requirement does not say
     * @param LoginThrottleInterface $throttle Consulted around every attempt
     * @param int $pendingTries Wrong proofs one pending sign-in may take; the last one ends it. 1: the first does
     * @param SignInCutoffInterface|null $cutoff Asked whether a waiting sign-in was voided since it began; none: never asked
     */
    public function __construct(
        private array $stages,
        private AuthenticationPolicyInterface $policy,
        private PendingAuthStoreInterface $store,
        private ClockInterface $clock = new NativeClock(),
        private int $pendingTtl = 300,
        private LoginThrottleInterface $throttle = new NullThrottle(),
        private int $pendingTries = 1,
        private SignInCutoffInterface|null $cutoff = null,
    ) {}

    /**
     * @param array<string, mixed> $attributes Request context the app supplies (ip, country, device, …).
     */
    public function attempt(CredentialsInterface $credentials, array $attributes = []): AuthenticationResult
    {
        $pending = $this->store->get();

        if ($pending !== null && $pending->isComplete()) {
            $this->store->clear();

            return AuthenticationResult::failed('inconsistent_pending');
        }

        if ($pending !== null && $this->cutOff($pending)) {
            $this->store->clear();

            return AuthenticationResult::failed('pending_cut_off');
        }

        if ($pending === null && $credentials instanceof ProvenElsewhereInterface) {
            return $this->begin($credentials, $attributes, '');
        }

        $throttleKey = match (true) {
            $pending !== null => 'pending:' . $pending->identity->type() . ':' . (string) ($pending->identity->id() ?? ''),
            $credentials instanceof IdentifiesAccountInterface => 'account:' . $credentials->accountIdentifier(),
            $credentials instanceof NamesNoAccountInterface => LoginThrottleInterface::NO_ACCOUNT,
            default => 'account:' . $credentials::class,
        };

        if (!$this->throttle->allows($throttleKey)) {
            return AuthenticationResult::failed('throttled');
        }

        if ($pending !== null) {
            if ($pending->isExpired($this->clock->now())) {
                $this->store->clear();

                return AuthenticationResult::failed('pending_expired');
            }

            $result = $this->concluded($this->resume($pending, $credentials, $attributes), $throttleKey);

            if ($result->isAuthenticated() && $pending->account !== '') {
                $this->throttle->clear($pending->account);
            }

            return $result;
        }

        return $this->concluded($this->begin($credentials, $attributes, $throttleKey), $throttleKey);
    }

    /**
     * Feed the attempt's outcome back to the throttle: a failure counts, a
     * completed login forgives, a pending step accumulates nothing.
     *
     * @param AuthenticationResult $result The attempt's outcome
     * @param string $throttleKey The key the attempt ran under
     *
     * @return AuthenticationResult
     */
    private function concluded(AuthenticationResult $result, string $throttleKey): AuthenticationResult
    {
        if ($result->isFailed()) {
            $this->throttle->registerFailure($throttleKey);
        } elseif ($result->isAuthenticated()) {
            $this->throttle->clear($throttleKey);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function begin(CredentialsInterface $credentials, array $attributes, string $account): AuthenticationResult
    {
        $stage = $this->identifyingStage($credentials);
        if ($stage === null) {
            return AuthenticationResult::failed('no_supporting_stage');
        }

        $began = (float) $this->clock->now()->format('U.u');

        $result = $stage($credentials);
        if (!$result->isAuthenticated() || $result->identity === null) {
            return $result->isFailed() ? $result : AuthenticationResult::failed('identification_failed');
        }

        $identity = $result->identity;
        $requirements = $this->policy->requirementsFor(
            new AuthenticationContext($identity, [$stage->factor()], $attributes),
        );

        if ($requirements->isEmpty()) {
            return AuthenticationResult::authenticated($identity);
        }

        foreach ($requirements->requirements as $requirement) {
            if ($this->stagesFor($requirement) === []) {
                return AuthenticationResult::failed('unsatisfiable_requirement');
            }
        }

        $pending = new PendingAuth(
            $identity,
            $requirements,
            0,
            $attributes,
            $this->clock->now()->modify(sprintf('+%d seconds', $requirements->at(0)->seconds ?? $this->pendingTtl)),
            [$stage->factor()],
            0,
            $account,
            $began,
            bin2hex(random_bytes(16)),
        );
        $this->store->put($pending);

        return AuthenticationResult::pending($pending);
    }

    /**
     * Continue an in-flight login. A wrong-credential step fails but KEEPS the
     * pending — the correct factor can still be submitted — while a failed
     * proof or a factor proving a different identity ends the attempt and
     * clears the store.
     *
     * @param array<string, mixed> $attributes
     */
    private function resume(PendingAuth $pending, CredentialsInterface $credentials, array $attributes): AuthenticationResult
    {
        $candidates = $this->stagesFor($pending->current());

        if ($candidates === []) {
            $this->store->clear();

            return AuthenticationResult::failed('unsatisfiable_requirement');
        }

        $stage = null;

        foreach ($candidates as $candidate) {
            if ($candidate->supports($credentials)) {
                $stage = $candidate;

                break;
            }
        }

        if ($stage === null) {
            return AuthenticationResult::failed('unexpected_factor');
        }

        $result = $stage($credentials);

        if (!$result->isAuthenticated() || $result->identity === null) {
            if ($pending->tries + 1 < $this->pendingTries) {
                $this->store->put($pending->tried());
            } else {
                $this->store->clear();
            }

            return $result->isFailed() ? $result : AuthenticationResult::failed('factor_failed');
        }

        if (!$this->sameIdentity($result->identity, $pending->identity)) {
            $this->store->clear();

            return AuthenticationResult::failed('factor_identity_mismatch');
        }

        if ($this->cutOff($pending)) {
            $this->store->clear();

            return AuthenticationResult::failed('pending_cut_off');
        }

        $merged = array_merge($pending->attributes, $attributes);
        $proven = array_values(array_unique([
            ...$pending->provenFactors,
            $stage->factor(),
        ]));

        $fresh = $this->policy->requirementsFor(
            new AuthenticationContext($pending->identity, $proven, $merged),
        );

        $remaining = array_values(array_filter(
            $fresh->requirements,
            static fn(Requirement $requirement): bool => array_intersect($requirement->factors(), $proven) === [],
        ));

        if ($fresh->isEmpty() || $remaining === []) {
            $this->store->clear();

            return AuthenticationResult::authenticated($pending->identity);
        }

        foreach ($remaining as $demand) {
            if ($this->stagesFor($demand) === []) {
                $this->store->clear();

                return AuthenticationResult::failed('unsatisfiable_requirement');
            }
        }

        $rebuilt = new PendingAuth(
            $pending->identity,
            new RequirementSet($remaining),
            0,
            $merged,
            $remaining[0]->seconds === null ? $pending->expiresAt : $this->clock->now()->modify(sprintf('+%d seconds', $remaining[0]->seconds)),
            $proven,
            $pending->tries,
            $pending->account,
            $pending->began,
            $pending->id,
        );
        $this->store->put($rebuilt);

        return AuthenticationResult::pending($rebuilt);
    }

    private function identifyingStage(CredentialsInterface $credentials): null|AuthenticationStageInterface
    {
        foreach ($this->stages as $stage) {
            if ($stage->supports($credentials)) {
                return $stage;
            }
        }

        return null;
    }

    /**
     * @return list<AuthenticationStageInterface> The stages that can satisfy the requirement, in the order it names its factors
     */
    private function stagesFor(Requirement $requirement): array
    {
        $found = [];

        foreach ($requirement->factors() as $factor) {
            foreach ($this->stages as $stage) {
                if ($stage->factor() === $factor) {
                    $found[] = $stage;

                    break;
                }
            }
        }

        return $found;
    }

    /**
     * Whether the identity was marked since the waiting sign-in began.
     */
    private function cutOff(PendingAuth $pending): bool
    {
        return $this->cutoff !== null && $this->cutoff->before((string) ($pending->identity->id() ?? ''), $pending->identity->type(), $pending->began);
    }

    private function sameIdentity(IdentityInterface $a, IdentityInterface $b): bool
    {
        return $a->id() === $b->id() && $a->type() === $b->type();
    }
}
