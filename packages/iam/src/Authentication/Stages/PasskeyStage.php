<?php

declare(strict_types=1);

/**
 * A sign-in with a passkey. With no sign-in waiting, the passkey alone says who signs in.
 * With one waiting for it, it is that identity's second step, counted with its other answers.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authentication\Stages;

use PHPdot\Iam\Authentication\AuthenticationResult;
use PHPdot\Iam\Authentication\Contract\AuthenticationStageInterface;
use PHPdot\Iam\Authentication\Contract\CredentialsInterface;
use PHPdot\Iam\Authentication\Contract\IdentityReconstructorInterface;
use PHPdot\Iam\Authentication\Contract\PendingAuthStoreInterface;
use PHPdot\Iam\Authentication\PasskeyCredentials;
use PHPdot\Iam\Passkeys\Passkeys;
use PHPdot\Iam\SecondStep\SecondStep;

final readonly class PasskeyStage implements AuthenticationStageInterface
{
    /**
     * @param PendingAuthStoreInterface $pending
     * @param Passkeys $passkeys
     * @param SecondStep $second
     * @param IdentityReconstructorInterface $identities Gives the identity a passkey proved; null from it refuses the sign-in
     */
    public function __construct(
        private PendingAuthStoreInterface $pending,
        private Passkeys $passkeys,
        private SecondStep $second,
        private IdentityReconstructorInterface $identities,
    ) {}

    public function factor(): string
    {
        return SecondStep::PASSKEY;
    }

    public function supports(CredentialsInterface $credentials): bool
    {
        return $credentials instanceof PasskeyCredentials;
    }

    public function __invoke(CredentialsInterface $credentials): AuthenticationResult
    {
        if (!$credentials instanceof PasskeyCredentials) {
            return AuthenticationResult::failed('invalid_credentials_type');
        }

        $waiting = $this->pending->get();

        if ($waiting === null) {
            $proven = $this->passkeys->prove(null, null, $credentials->answer);
            $identity = $proven === null ? null : $this->identities->reconstruct($proven['id'], $proven['type']);

            return $identity === null ? AuthenticationResult::failed('passkey_failed') : AuthenticationResult::authenticated($identity);
        }

        $id = $waiting->identity->id();

        if ($id === null || $id === '' || $waiting->isComplete() || !$waiting->current()->metBy(SecondStep::PASSKEY)) {
            return AuthenticationResult::failed('nothing_pending');
        }

        $answer = $this->second->answer((string) $id, $waiting->identity->type(), SecondStep::PASSKEY, $credentials->answer);

        if ($answer->right) {
            return AuthenticationResult::authenticated($waiting->identity);
        }

        return AuthenticationResult::failed($answer->closed ? 'second_step_closed' : 'passkey_failed');
    }
}
