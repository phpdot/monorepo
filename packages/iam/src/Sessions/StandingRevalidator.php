<?php

declare(strict_types=1);

/**
 * On every request, a signed-in identity is valid only while its registered session stands. Activity is noted when it is due. Whatever else decides that a person may stay — still active, still confirmed — is asked of the revalidator it wraps.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Sessions;

use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Session\SessionInterface;
use PHPdot\Iam\Authentication\Contract\IdentityRevalidatorInterface;
use PHPdot\Iam\Authentication\TrustingRevalidator;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;
use PHPdot\Iam\Sessions\Contract\SessionRegistryInterface;

#[Scoped]
final readonly class StandingRevalidator implements IdentityRevalidatorInterface
{
    public function __construct(
        private SessionInterface $session,
        private SessionRegistryInterface $registry,
        private IamConfig $config,
        private IdentityRevalidatorInterface $inner = new TrustingRevalidator(),
    ) {}

    public function revalidate(IdentityInterface $identity): bool
    {
        $registered = $this->session->get(SignIn::SESSION_KEY);

        if (!is_string($registered) || $registered === '') {
            return false;
        }

        $due = $this->registry->stands($registered, (string) $identity->id(), $identity->type());

        if ($due === null || !$this->inner->revalidate($identity)) {
            return false;
        }

        if ($due) {
            $this->registry->seen($registered, $this->config->sessionSeconds);
        }

        return true;
    }
}
