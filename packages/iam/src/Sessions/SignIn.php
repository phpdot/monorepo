<?php

declare(strict_types=1);

/**
 * Completes a sign-in, whatever proved it: the browser's session is renewed, the sign-in is registered, and the browser becomes a known device — under a fresh device id when it was not one, and stamped used when it was. Signing out ends the sign-in; the device stays known.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Sessions;

use Closure;
use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Session\SessionInterface;
use PHPdot\Iam\Authentication\Contract\AuthenticatorInterface;
use PHPdot\Iam\Authentication\Contract\IdentityReconstructorInterface;
use PHPdot\Iam\Authentication\Contract\IdentityRevalidatorInterface;
use PHPdot\Iam\Authentication\TrustingRevalidator;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\Device;
use PHPdot\Iam\Devices\DeviceScope;
use PHPdot\Iam\Devices\KnownDevices;
use PHPdot\Iam\Devices\SignedInDevices;
use PHPdot\Iam\Exception\SessionsNotChecked;
use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;
use PHPdot\Iam\Remember\Contract\RememberedSignInInterface;
use PHPdot\Iam\Remember\Contract\RememberTokenStoreInterface;
use PHPdot\Iam\Remember\Redemption;
use PHPdot\Iam\Sessions\Contract\SessionRegistryInterface;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\Clock\NativeClock;

#[Scoped]
#[Binds(RememberedSignInInterface::class)]
final readonly class SignIn implements RememberedSignInInterface
{
    public const string SESSION_KEY = '_auth.session';

    public const string VIA_REMEMBERED = 'remembered';

    /**
     * @param SessionInterface $session
     * @param AuthenticatorInterface $authenticator
     * @param SessionRegistryInterface $registry
     * @param SignedInDevices $devices
     * @param KnownDevices $known
     * @param DeviceScope $scope
     * @param IdentityReconstructorInterface $reconstructor Finds a remembered person again; it answers null for one who may no longer sign in
     * @param IamConfig $config
     * @param RememberTokenStoreInterface $tokens
     * @param IdentityRevalidatorInterface $revalidator What will check the sessions registered here on every request; the trusting one is refused
     * @param ContainerInterface|null $container Asked for a tracer when one is bound
     * @param ClockInterface $clock
     */
    public function __construct(
        private SessionInterface $session,
        private AuthenticatorInterface $authenticator,
        private SessionRegistryInterface $registry,
        private SignedInDevices $devices,
        private KnownDevices $known,
        private DeviceScope $scope,
        private IdentityReconstructorInterface $reconstructor,
        private IamConfig $config,
        private RememberTokenStoreInterface $tokens,
        private IdentityRevalidatorInterface $revalidator,
        private ContainerInterface|null $container,
        private ClockInterface $clock = new NativeClock(),
    ) {}

    public function current(): string|null
    {
        $registered = $this->session->get(self::SESSION_KEY);

        return is_string($registered) && $registered !== '' ? $registered : null;
    }

    /**
     * Signs the identity in on this request.
     *
     * A sign-in this browser already had is ended first. A browser that is not yet known for
     * the identity gets a fresh device id, and everybody else known on the old id is carried
     * to the new one.
     *
     * @param IdentityInterface $identity
     * @param string $via How the person proved themselves
     * @param int|null $endsAt The absolute end of the sign-in; the configured lifetime from now when null
     * @param (Closure(): bool)|null $stillStands Asked once the session is registered: whether what proved the sign-in still stands. When it does not, everything is undone
     *
     * @throws SessionsNotChecked When nothing would check that the session still stands
     *
     * @return string|null The registered session's id; null when the sign-in was undone
     */
    public function enter(IdentityInterface $identity, string $via, int|null $endsAt = null, Closure|null $stillStands = null): string|null
    {
        if ($this->revalidator instanceof TrustingRevalidator) {
            throw new SessionsNotChecked();
        }

        $id = (string) $identity->id();
        $type = $identity->type();

        if ($id === '') {
            return null;
        }

        $earlier = $this->current();

        if ($earlier !== null) {
            $this->registry->end($earlier, 'replaced');
        }

        $came = $this->scope->current()->id ?? '';
        $renewed = $this->known->knows($id, $type, $came) ? null : $this->scope->freshDevice();

        $this->authenticator->authenticate($identity);
        $this->session->regenerateToken();

        $device = $this->scope->current() ?? new Device(DeviceScope::uuid());
        $registered = $this->registry->open($id, $type, $device, $this->session->id(), $via, $this->config->sessionSeconds, $endsAt);

        if ($stillStands !== null && !$stillStands()) {
            $this->registry->end($registered, 'ended_meanwhile');
            $this->authenticator->deauthenticate();
            $this->scope->keepDevice();
            $this->tracer()?->channel('security')->notice('signin.refused', ['reason' => 'ended_meanwhile', 'identity_id' => $id]);

            return null;
        }

        $this->session->set(self::SESSION_KEY, $registered);
        $this->scope->acting($registered, null);
        $this->known->remember($id, $type, $device->id);

        if ($renewed !== null && $came !== '') {
            $this->known->carry($came, $renewed, $id, $type);
        }

        $this->tracer()?->channel('security')->info('signin.succeeded', ['identity_id' => $id, 'via' => $via]);

        return $registered;
    }

    /**
     * Signs a remembered person back in. The session ends no later than the remember token
     * did, so being remembered never stretches a sign-in. The token is looked at again once
     * the session is registered: a sign-out of every device that ran meanwhile undoes the entry.
     */
    public function reenter(Redemption $remembered): string|null
    {
        $identity = $this->reconstructor->reconstruct($remembered->identityId, $remembered->identityType);

        if ($identity === null || (string) $identity->id() !== $remembered->identityId || $identity->type() !== $remembered->identityType) {
            return null;
        }

        return $this->enter(
            $identity,
            self::VIA_REMEMBERED,
            $remembered->expiresAt > 0 ? $remembered->expiresAt : null,
            fn(): bool => $this->tokens->stands($remembered->tokenId, $this->clock->now()->getTimestamp()),
        );
    }

    /**
     * Signs this browser out: its registered session, and for the identity its other sessions and
     * remember tokens on this device. The device stays known; forgetting it is SignedInDevices::signOut().
     * Answers the ids of the sessions it ended, for closing what hangs on them (their sockets).
     *
     * @return list<string>
     */
    public function leave(string $reason = 'signed_out'): array
    {
        $identity = $this->authenticator->current();
        $registered = $this->current();
        $device = $this->scope->current()?->id;

        $ended = [];

        if ($registered !== null) {
            $this->registry->end($registered, $reason);
            $ended[] = $registered;
        }

        if ($identity !== null && $device !== null) {
            $ended = [...$ended, ...$this->devices->leave((string) $identity->id(), $identity->type(), $device, $reason)];
        }

        $this->session->remove(self::SESSION_KEY);
        $this->authenticator->deauthenticate();
        $this->scope->acting(null, null);
        $this->tracer()?->channel('security')->info('signout.done', ['identity_id' => $identity === null ? null : (string) $identity->id()]);

        return array_values(array_unique($ended));
    }

    private function tracer(): TracerInterface|null
    {
        $tracer = $this->container !== null && $this->container->has(TracerInterface::class) ? $this->container->get(TracerInterface::class) : null;

        return $tracer instanceof TracerInterface ? $tracer : null;
    }
}
