<?php

declare(strict_types=1);

/**
 * The connections owners made to providers: kept with their tokens sealed, read by whoever acts for the owner, and ended. Nothing here refreshes a token — the refresher alone does.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Access;

use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Crypt\CipherInterface;
use PHPdot\Contracts\Security\Secret;
use PHPdot\OAuth2\Client\Contract\ConnectionStoreInterface;
use PHPdot\OAuth2\Client\Contract\ProviderRepositoryInterface;
use PHPdot\OAuth2\Client\Contract\TransportInterface;
use PHPdot\OAuth2\Client\Exception\ConnectionUnavailable;
use PHPdot\OAuth2\Client\Exception\OAuth2ClientException;
use PHPdot\OAuth2\Client\Exception\TokenExpired;
use PHPdot\OAuth2\Client\Flow\ClientCredentials;
use PHPdot\OAuth2\Client\Flow\TokenSet;
use SensitiveParameter;
use Throwable;

#[Scoped]
final readonly class Connections
{
    public function __construct(
        private ConnectionStoreInterface $store,
        private CipherInterface $cipher,
        private ProviderRepositoryInterface $providers,
        private TransportInterface $transport,
    ) {}

    /**
     * Keeps the tokens for this owner's account at the provider. Connecting the same account
     * again replaces its tokens and makes a broken or revoked connection active.
     *
     * @param string $owner
     * @param string $provider
     * @param string $accountId
     * @param TokenSet $tokens
     * @param int $now
     *
     * @throws OAuth2ClientException When the connection could not be written
     *
     * @return string The connection's id
     */
    public function connect(string $owner, string $provider, string $accountId, #[SensitiveParameter] TokenSet $tokens, int $now): string
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $id = $this->store->identify($owner, $provider, $accountId) ?? bin2hex(random_bytes(16));
            $kept = $this->store->find($id);
            $refresh = $tokens->refresh === null ? $kept?->refreshToken : $this->cipher->encrypt($tokens->refresh->reveal(), self::purpose($id, 'refresh'));

            $saved = $this->store->save(new Connection(
                id: $id,
                owner: $owner,
                provider: $provider,
                accountId: $accountId,
                scopes: $tokens->scopes === [] ? ($kept === null ? [] : $kept->scopes) : $tokens->scopes,
                accessToken: $this->cipher->encrypt($tokens->access->reveal(), self::purpose($id, 'access')),
                refreshToken: $refresh,
                expiresAt: $tokens->expiresAt,
            ), $now);

            if ($saved) {
                return $id;
            }
        }

        throw new OAuth2ClientException('The connection could not be written.');
    }

    /**
     * The access token to act with. It is only read: one that has run out is never refreshed
     * here.
     *
     * @throws ConnectionUnavailable When there is no such connection, or it is broken or revoked
     * @throws TokenExpired When the token has run out and the refresher has not renewed it yet
     */
    public function accessToken(string $id, int $now): Secret
    {
        $connection = $this->store->find($id);

        if ($connection === null || $connection->status !== ConnectionStatus::ACTIVE) {
            throw new ConnectionUnavailable($id, $connection === null ? 'unknown' : $connection->status->value);
        }

        if ($connection->expiresAt !== null && $connection->expiresAt <= $now) {
            throw new TokenExpired($id);
        }

        try {
            return new Secret($this->cipher->decrypt($connection->accessToken, self::purpose($id, 'access')));
        } catch (Throwable) {
            throw new ConnectionUnavailable($id, 'unreadable');
        }
    }

    public function find(string $id): Connection|null
    {
        return $this->store->find($id);
    }

    /**
     * @return list<Connection>
     */
    public function ownedBy(string $owner, string|null $provider = null): array
    {
        return $this->store->ownedBy($owner, $provider);
    }

    /**
     * Ends a connection: its tokens are forgotten here, and the provider is told to revoke
     * them when it has an address for that. The provider not answering does not keep the
     * connection alive.
     */
    public function disconnect(string $id, int $now): bool
    {
        $connection = $this->store->find($id);

        if ($connection === null || $connection->status === ConnectionStatus::REVOKED) {
            return false;
        }

        $provider = $this->providers->find($connection->provider);

        if ($provider !== null && $provider->revoke !== null) {
            try {
                $token = $connection->refreshToken !== null
                    ? $this->cipher->decrypt($connection->refreshToken, self::purpose($id, 'refresh'))
                    : $this->cipher->decrypt($connection->accessToken, self::purpose($id, 'access'));

                $this->transport->post($provider->revoke, [
                    'token' => $token,
                    'client_id' => $provider->clientId,
                    'client_secret' => ClientCredentials::secret($provider, $now),
                ]);
            } catch (Throwable) {
                $token = null;
            }
        }

        return $this->store->revoke($id);
    }

    /**
     * What a token of this connection is sealed for. The id is part of it, so a sealed token
     * copied into another row does not open there.
     */
    public static function purpose(string $id, string $kind): string
    {
        return "oauth2.connection.{$id}.{$kind}";
    }
}
