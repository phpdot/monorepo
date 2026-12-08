<?php

declare(strict_types=1);

/**
 * A sign-in finished with the code the person was sent. It proves nothing by itself: the
 * identity is the one whose sign-in is waiting, and without a waiting sign-in nothing is
 * read or counted.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authentication\Stages;

use PHPdot\Iam\Authentication\AuthenticationResult;
use PHPdot\Iam\Authentication\Contract\AuthenticationStageInterface;
use PHPdot\Iam\Authentication\Contract\CredentialsInterface;
use PHPdot\Iam\Authentication\Contract\PendingAuthStoreInterface;
use PHPdot\Iam\Authentication\SignInCodeCredentials;
use PHPdot\Iam\SignInCode\SignInCodes;

final readonly class EmailCodeStage implements AuthenticationStageInterface
{
    public function __construct(
        private PendingAuthStoreInterface $pending,
        private SignInCodes $codes,
    ) {}

    public function factor(): string
    {
        return SignInCodes::FACTOR;
    }

    public function supports(CredentialsInterface $credentials): bool
    {
        return $credentials instanceof SignInCodeCredentials;
    }

    public function __invoke(CredentialsInterface $credentials): AuthenticationResult
    {
        if (!$credentials instanceof SignInCodeCredentials) {
            return AuthenticationResult::failed('invalid_credentials_type');
        }

        $waiting = $this->pending->get();
        $id = $waiting?->identity->id();

        if ($waiting === null || $id === null || $id === '' || $waiting->isComplete() || !$waiting->current()->metBy(SignInCodes::FACTOR)) {
            return AuthenticationResult::failed('nothing_pending');
        }

        return match ($this->codes->answer($waiting, $credentials->code)) {
            true => AuthenticationResult::authenticated($waiting->identity),
            false => AuthenticationResult::failed('code_wrong'),
            null => AuthenticationResult::failed('code_expired'),
        };
    }
}
