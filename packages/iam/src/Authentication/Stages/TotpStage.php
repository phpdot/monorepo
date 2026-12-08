<?php

declare(strict_types=1);

/**
 * The second step answered with an authenticator app's code. It proves nothing by itself: the identity is the one
 * whose sign-in is waiting, never one named by the answer, and without a waiting sign-in
 * nothing is read or counted.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authentication\Stages;

use PHPdot\Iam\Authentication\AuthenticationResult;
use PHPdot\Iam\Authentication\Contract\AuthenticationStageInterface;
use PHPdot\Iam\Authentication\Contract\CredentialsInterface;
use PHPdot\Iam\Authentication\Contract\PendingAuthStoreInterface;
use PHPdot\Iam\Authentication\TotpCredentials;
use PHPdot\Iam\SecondStep\SecondStep;

final readonly class TotpStage implements AuthenticationStageInterface
{
    public function __construct(
        private PendingAuthStoreInterface $pending,
        private SecondStep $second,
    ) {}

    public function factor(): string
    {
        return SecondStep::APP;
    }

    public function supports(CredentialsInterface $credentials): bool
    {
        return $credentials instanceof TotpCredentials;
    }

    public function __invoke(CredentialsInterface $credentials): AuthenticationResult
    {
        if (!$credentials instanceof TotpCredentials) {
            return AuthenticationResult::failed('invalid_credentials_type');
        }

        $waiting = $this->pending->get();
        $id = $waiting?->identity->id();

        if ($waiting === null || $id === null || $id === '' || $waiting->isComplete() || !$waiting->current()->metBy(SecondStep::APP)) {
            return AuthenticationResult::failed('nothing_pending');
        }

        $answer = $this->second->answer((string) $id, $waiting->identity->type(), SecondStep::APP, $credentials->code);

        if ($answer->right) {
            return AuthenticationResult::authenticated($waiting->identity);
        }

        return AuthenticationResult::failed($answer->closed ? 'second_step_closed' : 'second_step_wrong');
    }
}
