<?php

declare(strict_types=1);

/**
 * Verifies a token's signature with the issuer's key and checks its claims. The algorithm is
 * taken from an allow-list and must be the one the key is for, so a token cannot choose how it
 * is verified.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Jwt;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use PHPdot\Jwt\Contract\KeySourceInterface;
use PHPdot\Jwt\Exception\InvalidKeyException;
use PHPdot\Jwt\Exception\InvalidTokenException;
use Throwable;

final readonly class TokenVerifier
{
    /**
     * @var list<string>
     */
    private array $algorithms;

    /**
     * @param KeySourceInterface $keys
     * @param list<string> $algorithms The algorithms accepted, such as ['RS256']
     *
     * @throws InvalidKeyException When the list is empty or names an algorithm this package does not verify with
     */
    public function __construct(
        private KeySourceInterface $keys,
        array $algorithms,
    ) {
        if ($algorithms === []) {
            throw InvalidKeyException::noAlgorithms();
        }

        foreach ($algorithms as $algorithm) {
            Algorithm::keyType($algorithm);
        }

        $this->algorithms = $algorithms;
    }

    /**
     * The token's claims, once its signature and every expected claim stand.
     *
     * @param string $token
     * @param Expectation $expected
     * @param int|null $now The current time as a Unix timestamp; the clock when null
     *
     * @throws InvalidTokenException When the token is not accepted
     *
     * @return array<string, mixed>
     */
    public function verify(string $token, Expectation $expected, int|null $now = null): array
    {
        $now ??= time();
        $header = self::header($token);
        $algorithm = $header['alg'] ?? null;
        $id = $header['kid'] ?? null;

        if (!is_string($algorithm) || !in_array($algorithm, $this->algorithms, true)) {
            throw new InvalidTokenException('its algorithm is not allowed');
        }

        $jwk = $this->key(is_string($id) ? $id : null);

        if (($jwk['kty'] ?? null) !== Algorithm::keyType($algorithm) || !in_array($jwk['alg'] ?? $algorithm, [$algorithm], true) || !in_array($jwk['use'] ?? 'sig', ['sig'], true)) {
            throw new InvalidTokenException('its key is not for that algorithm');
        }

        $was = [JWT::$leeway, JWT::$timestamp];

        try {
            JWT::$leeway = $expected->leeway;
            JWT::$timestamp = $now;
            $key = JWK::parseKey($jwk, $algorithm);

            if ($key === null) {
                throw new InvalidTokenException('its key cannot be read');
            }

            $decoded = json_decode((string) json_encode(JWT::decode($token, $key)), true);
        } catch (InvalidTokenException $refused) {
            throw $refused;
        } catch (Throwable $failure) {
            throw new InvalidTokenException('its signature or its dates do not stand', $failure);
        } finally {
            [JWT::$leeway, JWT::$timestamp] = $was;
        }

        $claims = [];

        foreach (is_array($decoded) ? $decoded : [] as $name => $value) {
            $claims[(string) $name] = $value;
        }

        self::stands($claims, $expected, $now);

        return $claims;
    }

    /**
     * @return array<string, mixed>
     */
    private function key(string|null $id): array
    {
        $keys = $this->keys->keys();

        if ($id === null) {
            return count($keys) === 1 ? $keys[array_key_first($keys)] : throw new InvalidTokenException('it names no key');
        }

        return $keys[$id] ?? $this->keys->keys(fresh: true)[$id] ?? throw new InvalidTokenException('its key is not one of the issuer\'s');
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function header(string $token): array
    {
        $parts = explode('.', $token);

        if (count($parts) !== 3 || strlen($token) > 16384) {
            throw new InvalidTokenException('it is not a signed token');
        }

        try {
            $header = json_decode(JWT::urlsafeB64Decode($parts[0]), true, 8);
        } catch (Throwable) {
            $header = null;
        }

        return is_array($header) ? $header : throw new InvalidTokenException('it is not a signed token');
    }

    /**
     * The expected issuers with every {claim} place filled from the token's own claims. One
     * whose claim is missing, or is not a plain identifier, is left out.
     *
     * @param array<string, mixed> $claims
     *
     * @return list<string>
     */
    private static function issuers(Expectation $expected, array $claims): array
    {
        $issuers = [];

        foreach ($expected->issuers as $issuer) {
            $whole = true;
            $filled = preg_replace_callback('/\{([A-Za-z0-9_]+)\}/', static function (array $place) use ($claims, &$whole): string {
                $value = $claims[$place[1]] ?? null;

                if (!is_string($value) || preg_match('/^[A-Za-z0-9_-]+$/D', $value) !== 1) {
                    $whole = false;

                    return '';
                }

                return $value;
            }, $issuer);

            if ($whole && is_string($filled)) {
                $issuers[] = $filled;
            }
        }

        return $issuers;
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function stands(array $claims, Expectation $expected, int $now): void
    {
        $audience = $claims['aud'] ?? null;
        $expires = $claims['exp'] ?? null;
        $before = $claims['nbf'] ?? null;

        if (!in_array($claims['iss'] ?? null, self::issuers($expected, $claims), true)) {
            throw new InvalidTokenException('its issuer is not the expected one');
        }

        $one = $audience === $expected->audience;
        $among = is_array($audience) && in_array($expected->audience, $audience, true) && ($claims['azp'] ?? null) === $expected->audience;

        if (!$one && !$among) {
            throw new InvalidTokenException('it is for another audience');
        }

        if (!is_int($expires) || $expires <= $now - $expected->leeway) {
            throw new InvalidTokenException('it has expired or carries no expiry');
        }

        if ($before !== null && (!is_int($before) || $before > $now + $expected->leeway)) {
            throw new InvalidTokenException('it is not valid yet');
        }

        if ($expected->nonce !== null && (!is_string($claims['nonce'] ?? null) || !hash_equals($expected->nonce, $claims['nonce']))) {
            throw new InvalidTokenException('its nonce is not the one that was sent');
        }
    }
}
