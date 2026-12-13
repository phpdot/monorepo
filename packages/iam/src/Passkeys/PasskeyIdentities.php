<?php

declare(strict_types=1);

/**
 * webauthn's handle-to-identity mapping, over iam's own passkey handles: an identity's handle is its type and id,
 * and a handle maps back to the identity the reconstructor gives for them. Bound by iam's provider when phpdot/webauthn
 * is installed.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Passkeys;

use PHPdot\Iam\Authentication\Contract\IdentityReconstructorInterface;
use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;
use PHPdot\WebAuthn\Authentication\WebauthnIdentityProviderInterface;
use PHPdot\WebAuthn\WebauthnUser;

final readonly class PasskeyIdentities implements WebauthnIdentityProviderInterface
{
    public function __construct(
        private IdentityReconstructorInterface $identities,
    ) {}

    public function webauthnUserFor(IdentityInterface $identity): null|WebauthnUser
    {
        $id = (string) ($identity->id() ?? '');
        $handle = PasskeyRecords::handle($id, $identity->type());

        return $handle === null ? null : new WebauthnUser($handle, $id);
    }

    public function identityForUserHandle(string $userHandle): null|IdentityInterface
    {
        $who = PasskeyRecords::identity($userHandle);

        return $who === null ? null : $this->identities->reconstruct($who['id'], $who['type']);
    }
}
