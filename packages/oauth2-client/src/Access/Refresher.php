<?php

declare(strict_types=1);

/**
 * Renews the tokens that are about to run out. It is the only thing that refreshes: one connection is held by one refresher at a time, so a provider that replaces the refresh token on every use never sees an old one.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Access;

use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Crypt\CipherInterface;
use PHPdot\OAuth2\Client\Config\OAuth2ClientConfig;
use PHPdot\OAuth2\Client\Contract\ConnectionStoreInterface;
use PHPdot\OAuth2\Client\Contract\ProviderRepositoryInterface;
use PHPdot\OAuth2\Client\Contract\TransportInterface;
use PHPdot\OAuth2\Client\Event\ConnectionBroke;
use PHPdot\OAuth2\Client\Flow\ClientCredentials;
use PHPdot\OAuth2\Client\Flow\TokenSet;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;

#[Scoped]
final readonly class Refresher
{
    private const array GONE = ['invalid_grant', 'invalid_client', 'unauthorized_client'];

    /**
     * @param ConnectionStoreInterface $store
     * @param CipherInterface $cipher
     * @param ProviderRepositoryInterface $providers
     * @param TransportInterface $transport
     * @param OAuth2ClientConfig $config
     * @param ContainerInterface|null $container Asked for an event dispatcher, to announce a connection that broke
     */
    public function __construct(
        private ConnectionStoreInterface $store,
        private CipherInterface $cipher,
        private ProviderRepositoryInterface $providers,
        private TransportInterface $transport,
        private OAuth2ClientConfig $config,
        private ContainerInterface|null $container,
    ) {}

    /**
     * One pass over the connections that are due.
     *
     * @return int How many tokens were renewed
     */
    public function pass(int $now): int
    {
        $renewed = 0;

        for ($taken = 0; $taken < $this->config->batch; $taken++) {
            $lease = $now + $this->config->leaseSeconds;
            $connection = $this->store->claim($now + $this->config->refreshAhead, $lease, $now);

            if ($connection === null) {
                break;
            }

            $renewed += $this->refresh($connection, $lease, $now) ? 1 : 0;
        }

        return $renewed;
    }

    private function refresh(Connection $connection, int $lease, int $now): bool
    {
        $provider = $this->providers->find($connection->provider);

        if ($provider === null) {
            $this->store->failed($connection->id, $lease, 'the provider is not offered', false, $now + $this->config->retrySeconds);

            return false;
        }

        try {
            $refresh = $connection->refreshToken === null ? null : $this->cipher->decrypt($connection->refreshToken, Connections::purpose($connection->id, 'refresh'));
        } catch (Throwable) {
            return $this->broke($connection, $lease, 'the refresh token cannot be read');
        }

        if ($refresh === null) {
            return $this->broke($connection, $lease, 'there is no refresh token');
        }

        $answer = $this->transport->post($provider->token, [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh,
            'client_id' => $provider->clientId,
            'client_secret' => ClientCredentials::secret($provider, $now),
        ]);

        if ($answer !== null && $answer->status >= 400 && $answer->status < 500 && in_array($answer->error(), self::GONE, true)) {
            return $this->broke($connection, $lease, $answer->error());
        }

        $tokens = $answer !== null && $answer->status === 200 ? TokenSet::from($answer, $now) : null;

        if ($tokens === null) {
            $why = $answer === null ? 'the provider did not answer' : trim("status {$answer->status} {$answer->error()}");
            $this->store->failed($connection->id, $lease, $why, false, $now + $this->config->retrySeconds);

            return false;
        }

        return $this->store->refreshed(
            $connection->id,
            $lease,
            $this->cipher->encrypt($tokens->access->reveal(), Connections::purpose($connection->id, 'access')),
            $tokens->refresh === null ? null : $this->cipher->encrypt($tokens->refresh->reveal(), Connections::purpose($connection->id, 'refresh')),
            $tokens->expiresAt,
            $now,
            $tokens->expiresAt === null ? 0 : $now + intdiv(max(0, $tokens->expiresAt - $now), 2),
        );
    }

    private function broke(Connection $connection, int $lease, string $reason): bool
    {
        if (!$this->store->failed($connection->id, $lease, $reason, true, 0)) {
            return false;
        }

        $dispatcher = $this->container?->has(EventDispatcherInterface::class) === true ? $this->container->get(EventDispatcherInterface::class) : null;

        if ($dispatcher instanceof EventDispatcherInterface) {
            $dispatcher->dispatch(new ConnectionBroke($connection->id, $connection->owner, $connection->provider, $connection->accountId, $reason));
        }

        return false;
    }
}
