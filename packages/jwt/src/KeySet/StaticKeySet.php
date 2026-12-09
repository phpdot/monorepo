<?php

declare(strict_types=1);

/**
 * A fixed set of public keys.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Jwt\KeySet;

use PHPdot\Jwt\Contract\KeySourceInterface;

final readonly class StaticKeySet implements KeySourceInterface
{
    /**
     * @var array<string, array<string, mixed>>
     */
    private array $keys;

    /**
     * @param array<array-key, mixed> $jwks A JWKS document (['keys' => [...]]) or the list of its keys
     */
    public function __construct(array $jwks)
    {
        $this->keys = self::byId($jwks);
    }

    public function keys(bool $fresh = false): array
    {
        return $this->keys;
    }

    /**
     * The JWKs that carry a key id, by that id. Anything else in the document is left out.
     *
     * @param array<array-key, mixed> $jwks
     *
     * @return array<string, array<string, mixed>>
     */
    public static function byId(array $jwks): array
    {
        $list = $jwks['keys'] ?? $jwks;
        $keys = [];

        foreach (is_array($list) ? $list : [] as $jwk) {
            $id = is_array($jwk) ? ($jwk['kid'] ?? null) : null;

            if (!is_array($jwk) || !is_string($id) || $id === '') {
                continue;
            }

            $named = [];

            foreach ($jwk as $name => $value) {
                $named[(string) $name] = $value;
            }

            $keys[$id] = $named;
        }

        return $keys;
    }
}
