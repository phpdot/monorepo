<?php

declare(strict_types=1);

/**
 * A sign-in with an account at an identity provider. Who signs in is the owner of the link
 * for that provider and subject, and nothing else: an address the provider sends never finds
 * anybody.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authentication\Stages;

use PHPdot\Iam\Authentication\AuthenticationResult;
use PHPdot\Iam\Authentication\Contract\AuthenticationStageInterface;
use PHPdot\Iam\Authentication\Contract\CredentialsInterface;
use PHPdot\Iam\Authentication\Contract\IdentityReconstructorInterface;
use PHPdot\Iam\Authentication\OAuthCredentials;
use PHPdot\Iam\SignInLinks\Contract\SignInLinkStoreInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

final readonly class OAuthStage implements AuthenticationStageInterface
{
    public const string FACTOR = 'provider';

    /**
     * @param SignInLinkStoreInterface $links
     * @param IdentityReconstructorInterface $identities Gives the identity a link names; null from it refuses the sign-in
     * @param ClockInterface $clock
     */
    public function __construct(
        private SignInLinkStoreInterface $links,
        private IdentityReconstructorInterface $identities,
        private ClockInterface $clock = new NativeClock(),
    ) {}

    public function factor(): string
    {
        return self::FACTOR;
    }

    public function supports(CredentialsInterface $credentials): bool
    {
        return $credentials instanceof OAuthCredentials;
    }

    public function __invoke(CredentialsInterface $credentials): AuthenticationResult
    {
        if (!$credentials instanceof OAuthCredentials) {
            return AuthenticationResult::failed('invalid_credentials_type');
        }

        $owner = $credentials->provider === '' || $credentials->subject === '' ? null : $this->links->owner($credentials->provider, $credentials->subject);

        if ($owner === null) {
            return AuthenticationResult::failed('provider_unknown');
        }

        $identity = $this->identities->reconstruct($owner['id'], $owner['type']);

        if ($identity === null) {
            return AuthenticationResult::failed('provider_refused');
        }

        $this->links->used($credentials->provider, $credentials->subject, $this->clock->now()->getTimestamp());

        return AuthenticationResult::authenticated($identity);
    }
}
