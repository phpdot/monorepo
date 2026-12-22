<?php

declare(strict_types=1);

/**
 * Keeps a browser signed in past its session: a cookie of two parts, an id and a secret, of which only the secret's hash is kept. Every use spends the cookie and a new one is issued; one that comes back long after it was spent is a copy.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Remember;

use PHPdot\Container\Attribute\Scoped;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Remember\Contract\RememberTokenStoreInterface;
use PHPdot\Iam\Sessions\Contract\SessionRegistryInterface;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Symfony\Component\Clock\NativeClock;

#[Scoped]
final readonly class RememberMe
{
    private const string SHAPE = '/^([0-9a-f]{32})\.([A-Za-z0-9_-]{43})$/D';

    public function __construct(
        private RememberTokenStoreInterface $tokens,
        private SessionRegistryInterface $sessions,
        private IamConfig $config,
        private ClockInterface $clock = new NativeClock(),
    ) {}

    /**
     * A new cookie value for the identity on the device. Given a session, the cookie is issued
     * only while that session stands and never outlives the sign-in it belongs to.
     *
     * @return string|null The cookie's value; null when the session named no longer stands
     */
    public function issue(string $identityId, string $identityType, string $deviceId, string|null $sessionId = null): string|null
    {
        $now = $this->now();
        $expires = $now + $this->config->sessionLifetimeDays * 86400;

        if ($sessionId !== null) {
            $session = $this->sessions->find($sessionId);

            if ($session === null || !$session->alive($now) || $session->identityId !== $identityId || $session->identityType !== $identityType) {
                return null;
            }

            $expires = min($expires, $session->endsAt);
        }

        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        return $this->tokens->add($identityId, $identityType, $deviceId, hash('sha256', $secret), $expires, $now) . '.' . $secret;
    }

    /**
     * Replaces a signed-in browser's cookie: issued only under a session that stands.
     */
    public function renew(string $identityId, string $identityType, string $deviceId, string|null $sessionId): string|null
    {
        return $sessionId === null ? null : $this->issue($identityId, $identityType, $deviceId, $sessionId);
    }

    /**
     * Gives a signed-in browser a new cookie in place of the one it holds: issued only under a
     * session that stands, and every other token of the identity on the device is revoked, so
     * the cookie it replaces is dead whether or not it had been spared.
     */
    public function replace(Redemption $held, string|null $sessionId): string|null
    {
        $next = $this->renew($held->identityId, $held->identityType, $held->deviceId, $sessionId);

        if ($next !== null) {
            $this->tokens->revoke($held->identityId, $held->identityType, $held->deviceId, explode('.', $next)[0], $this->now());
        }

        return $next;
    }

    /**
     * Spends the cookie. See RememberTokenStoreInterface::redeem() for what a repeat and a
     * copy are.
     */
    public function redeem(#[SensitiveParameter] string $cookie): Redemption|null
    {
        return preg_match(self::SHAPE, $cookie, $parts) === 1
            ? $this->tokens->redeem($parts[1], hash('sha256', $parts[2]), $this->now(), $this->config->rememberGraceSeconds)
            : null;
    }

    /**
     * What the cookie stands for while it lives, without spending it.
     */
    public function proved(#[SensitiveParameter] string $cookie): Redemption|null
    {
        return preg_match(self::SHAPE, $cookie, $parts) === 1
            ? $this->tokens->living($parts[1], hash('sha256', $parts[2]), $this->now(), $this->config->rememberGraceSeconds)
            : null;
    }

    /**
     * Ends the remembering of the cookie's device: every token of its identity on it.
     */
    public function end(#[SensitiveParameter] string $cookie): void
    {
        $held = preg_match(self::SHAPE, $cookie, $parts) === 1 ? $this->tokens->living($parts[1], hash('sha256', $parts[2]), $this->now(), PHP_INT_MAX) : null;

        if ($held !== null) {
            $this->tokens->revoke($held->identityId, $held->identityType, $held->deviceId, null, $this->now());
        }
    }

    /**
     * The Set-Cookie header that gives the browser this value: kept as long as a sign-in may
     * last, on the configured domain, sent only over https, hidden from scripts.
     */
    public function header(#[SensitiveParameter] string $value): string
    {
        return sprintf('%s=%s; Max-Age=%d; %s; Secure; HttpOnly; SameSite=Lax', $this->config->rememberCookie, $value, $this->config->sessionLifetimeDays * 86400, $this->config->cookieScope());
    }

    /**
     * The Set-Cookie header that takes the cookie away: with the same domain and path it was set with, or the
     * browser keeps it.
     */
    public function clearing(): string
    {
        return sprintf('%s=; Max-Age=0; %s; Secure; HttpOnly; SameSite=Lax', $this->config->rememberCookie, $this->config->cookieScope());
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
