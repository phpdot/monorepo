<?php

declare(strict_types=1);

/**
 * The providers, the address they send people back to, and how connections are refreshed.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Config;

use PHPdot\Container\Attribute\Config;
use PHPdot\OAuth2\Client\Exception\InvalidConfigurationException;
use SensitiveParameter;

#[Config('oauth2-client')]
final readonly class OAuth2ClientConfig
{
    /**
     * @param string $redirect The absolute address a provider sends the person back to, with {provider} where its code goes: "https://app.example/oauth/{provider}/callback". Never built from the request
     * @param array<array-key, mixed> $providers Provider definitions by code
     * @param string $table The connections table
     * @param int $refreshAhead A token with fewer seconds left than this is refreshed
     * @param int $leaseSeconds How long one refresher holds a connection while refreshing it
     * @param int $retrySeconds How long a connection is left alone after a refresh that failed for a passing reason
     * @param int $batch The most connections refreshed in one pass
     * @param int $intervalMs Milliseconds between two passes of the refresher
     *
     * @throws InvalidConfigurationException When a value cannot be used
     */
    public function __construct(
        public string $redirect = '',
        #[SensitiveParameter]
        public array $providers = [],
        public string $table = 'oauth_connections',
        public int $refreshAhead = 600,
        public int $leaseSeconds = 120,
        public int $retrySeconds = 300,
        public int $batch = 20,
        public int $intervalMs = 5000,
    ) {
        if ($redirect !== '' && preg_match('#^(https://[^\s/?\#{}]+|http://(localhost|127\.0\.0\.1)(:\d+)?)(/[^\s?\#]*)?$#D', $redirect) !== 1) {
            throw InvalidConfigurationException::for('redirect', 'it is an absolute https address without a query, and plain http only on this machine');
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/D', $table) !== 1) {
            throw InvalidConfigurationException::for('table', 'it is a plain table name');
        }

        if ($refreshAhead < 0 || $leaseSeconds < 1 || $retrySeconds < 1 || $batch < 1 || $intervalMs < 1) {
            throw InvalidConfigurationException::for('refreshAhead, leaseSeconds, retrySeconds, batch, intervalMs', 'each is a positive number');
        }
    }

    /**
     * @throws InvalidConfigurationException When no redirect address is configured
     */
    public function redirectFor(string $provider): string
    {
        if ($this->redirect === '') {
            throw InvalidConfigurationException::for('redirect', 'it is not configured');
        }

        return str_replace('{provider}', rawurlencode($provider), $this->redirect);
    }
}
