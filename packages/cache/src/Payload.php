<?php

declare(strict_types=1);

/**
 * The stored form of a cached value: JSON, signed for the id it is kept under when a signer is given.
 *
 * @internal
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cache;

use PHPdot\Contracts\Crypt\SignerInterface;

final readonly class Payload
{
    private const string MARK = 'json2:';

    private const string PURPOSE = 'cache';

    /**
     * @param SignerInterface|null $signer Signs every stored value when given.
     * @param Serializer $serializer The JSON codec.
     */
    public function __construct(
        private SignerInterface|null $signer = null,
        private Serializer $serializer = new Serializer(),
    ) {}

    /**
     * @param string $id What the value is kept under; a signed value is only valid there.
     * @param mixed $value The value to store.
     *
     * @return string|null Null when the value cannot be encoded.
     */
    public function seal(string $id, mixed $value): string|null
    {
        $json = $this->serializer->serialize($value);

        if ($json === null || $this->signer === null) {
            return $json;
        }

        return self::MARK . \bin2hex($this->signer->mac($id . "\n" . $json, self::PURPOSE)) . ':' . $json;
    }

    /**
     * @param string $id What the value was read from.
     * @param string $kept The stored form.
     *
     * @return mixed Null when the stored form is not one this payload sealed for that id.
     */
    public function open(string $id, string $kept): mixed
    {
        if ($this->signer === null) {
            return $this->serializer->unserialize($kept);
        }

        if (!\str_starts_with($kept, self::MARK)) {
            return null;
        }

        $parts = \explode(':', \substr($kept, \strlen(self::MARK)), 2);
        $signature = $parts[0];
        $json = $parts[1] ?? null;

        if ($json === null || $signature === '' || \strlen($signature) % 2 !== 0 || !\ctype_xdigit($signature)) {
            return null;
        }

        $mac = \hex2bin($signature);

        if ($mac === false || !$this->signer->verifies($mac, $id . "\n" . $json, self::PURPOSE)) {
            return null;
        }

        return $this->serializer->unserialize($json);
    }
}
