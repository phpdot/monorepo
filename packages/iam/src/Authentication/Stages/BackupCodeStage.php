<?php

declare(strict_types=1);

/**
 * The second step answered with a backup code. It proves nothing by itself: the identity is the one
 * whose sign-in is waiting, never one named by the answer, and without a waiting sign-in
 * nothing is read or counted.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authentication\Stages;

use PHPdot\Iam\Authentication\AuthenticationResult;
use PHPdot\Iam\Authentication\BackupCodeCredentials;
use PHPdot\Iam\Authentication\Contract\AuthenticationStageInterface;
use PHPdot\Iam\Authentication\Contract\CredentialsInterface;
use PHPdot\Iam\Authentication\Contract\PendingAuthStoreInterface;
use PHPdot\Iam\SecondStep\SecondStep;

final readonly class BackupCodeStage implements AuthenticationStageInterface
{
    public function __construct(
        private PendingAuthStoreInterface $pending,
        private SecondStep $second,
    ) {}

    public function factor(): string
    {
        return SecondStep::BACKUP;
    }

    public function supports(CredentialsInterface $credentials): bool
    {
        return $credentials instanceof BackupCodeCredentials;
    }

    public function __invoke(CredentialsInterface $credentials): AuthenticationResult
    {
        if (!$credentials instanceof BackupCodeCredentials) {
            return AuthenticationResult::failed('invalid_credentials_type');
        }

        $waiting = $this->pending->get();
        $id = $waiting?->identity->id();

        if ($waiting === null || $id === null || $id === '' || $waiting->isComplete() || !$waiting->current()->metBy(SecondStep::BACKUP)) {
            return AuthenticationResult::failed('nothing_pending');
        }

        $answer = $this->second->answer((string) $id, $waiting->identity->type(), SecondStep::BACKUP, $credentials->code);

        if ($answer->right) {
            return AuthenticationResult::authenticated($waiting->identity);
        }

        return AuthenticationResult::failed($answer->closed ? 'second_step_closed' : 'second_step_wrong');
    }
}
