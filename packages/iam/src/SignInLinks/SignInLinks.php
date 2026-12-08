<?php

declare(strict_types=1);

/**
 * A provider account that arrived unlinked but carries an address somebody holds. An address
 * never links an account by itself: the account waits in this browser, and only the holder of
 * the address, once signed in, is offered it and connects it on their word.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SignInLinks;

use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Session\SessionInterface;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\SignInLinks\Contract\EmailHolderInterface;
use PHPdot\Iam\SignInLinks\Contract\SignInLinkStoreInterface;
use PHPdot\Iam\SignInLinks\Event\SignInLinkConnected;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;

#[Scoped]
final readonly class SignInLinks
{
    private const string WAITING = '_iam.signin_link.waiting';

    /**
     * @param SignInLinkStoreInterface $store
     * @param EmailHolderInterface $holders
     * @param SessionInterface $session
     * @param ClockInterface $clock
     * @param IamConfig $config
     * @param ContainerInterface|null $container Asked for a tracer and an event dispatcher when they are bound
     */
    public function __construct(
        private SignInLinkStoreInterface $store,
        private EmailHolderInterface $holders,
        private SessionInterface $session,
        private ClockInterface $clock,
        private IamConfig $config,
        private ContainerInterface|null $container,
    ) {}

    /**
     * Keeps an account no identity owns to be offered later, when its address has a holder.
     * Only an account the provider itself proved is ever given here.
     *
     * @return bool Whether it waits now; false when nobody holds the address, or the account has an owner
     */
    public function wait(string $provider, string $subject, string $email, string $name = '', string|null $avatar = null): bool
    {
        if ($provider === '' || $subject === '' || $email === '' || $this->store->owner($provider, $subject) !== null || $this->holders->holder($email) === null) {
            return false;
        }

        $this->session->set(self::WAITING, ['provider' => $provider, 'subject' => $subject, 'email' => $email, 'name' => $name, 'avatar' => $avatar ?? '', 'at' => $this->clock->now()->getTimestamp()]);
        $this->tracer()?->channel('auth')->info('signin_link.waiting', ['provider' => $provider]);

        return true;
    }

    /**
     * @return string|null The provider of the account that waits in this browser
     */
    public function waits(): string|null
    {
        return $this->waiting()['provider'] ?? null;
    }

    /**
     * What a signed-in identity is asked to connect. Anyone but the holder of the waiting
     * account's address ends the wait.
     *
     * @return array{provider: string, email: string, name: string}|null
     */
    public function offer(string $identityId, string $identityType): array|null
    {
        $waiting = $this->waiting();
        $holder = $waiting === null ? null : $this->holders->holder($waiting['email']);

        if ($waiting === null || $holder === null || $holder['id'] !== $identityId || $holder['type'] !== $identityType) {
            $this->session->remove(self::WAITING);

            return null;
        }

        return ['provider' => $waiting['provider'], 'email' => $waiting['email'], 'name' => $waiting['name']];
    }

    /**
     * Connects the waiting account to the signed-in identity that was offered it. The wait
     * ends either way.
     *
     * @return bool False when nothing waits for this identity, or the account got an owner meanwhile
     */
    public function connect(string $identityId, string $identityType): bool
    {
        $offered = $this->offer($identityId, $identityType);
        $waiting = $this->waiting();
        $this->session->remove(self::WAITING);

        if ($offered === null || $waiting === null || !$this->store->attach($identityId, $identityType, $waiting['provider'], $waiting['subject'], $waiting['email'], $waiting['name'], $waiting['avatar'], $this->clock->now()->getTimestamp())) {
            $this->tracer()?->channel('auth')->notice('signin_link.connect_refused', ['identity_id' => $identityId]);

            return false;
        }

        $this->tracer()?->channel('auth')->info('signin_link.connected', ['identity_id' => $identityId, 'provider' => $waiting['provider']]);
        $events = $this->container !== null && $this->container->has(EventDispatcherInterface::class) ? $this->container->get(EventDispatcherInterface::class) : null;

        if ($events instanceof EventDispatcherInterface) {
            try {
                $events->dispatch(new SignInLinkConnected($identityId, $identityType, $waiting['provider'], $waiting['subject']));
            } catch (Throwable $failure) {
                $this->tracer()?->channel('auth')->error('signin_link.event_failed', ['reason' => $failure::class]);
            }
        }

        return true;
    }

    public function decline(): void
    {
        $this->session->remove(self::WAITING);
    }

    /**
     * @return array{provider: string, subject: string, email: string, name: string, avatar: string|null}|null
     */
    private function waiting(): array|null
    {
        $kept = $this->session->get(self::WAITING);
        $kept = is_array($kept) ? $kept : [];
        $at = $kept['at'] ?? null;
        $provider = $kept['provider'] ?? null;
        $subject = $kept['subject'] ?? null;
        $email = $kept['email'] ?? null;
        $name = $kept['name'] ?? null;
        $avatar = $kept['avatar'] ?? null;

        if (!is_int($at) || $this->clock->now()->getTimestamp() - $at > $this->config->signInLinkSeconds || !is_string($provider) || $provider === '' || !is_string($subject) || $subject === '' || !is_string($email) || $email === '') {
            return null;
        }

        return ['provider' => $provider, 'subject' => $subject, 'email' => $email, 'name' => is_string($name) ? $name : '', 'avatar' => is_string($avatar) && $avatar !== '' ? $avatar : null];
    }

    private function tracer(): TracerInterface|null
    {
        $tracer = $this->container !== null && $this->container->has(TracerInterface::class) ? $this->container->get(TracerInterface::class) : null;

        return $tracer instanceof TracerInterface ? $tracer : null;
    }
}
