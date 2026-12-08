<?php

declare(strict_types=1);

/**
 * An authenticator for tests: one P-256 key and one credential id, answering the options a
 * browser is given with the bytes a real one sends, signed for real.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Support;

use CBOR\Encoder;
use OpenSSLAsymmetricKey;
use PHPdot\WebAuthn\Base64Url;
use RuntimeException;

final class SoftPasskey
{
    public const string ORIGIN = 'https://example.test';

    public const string RP = 'example.test';

    public int $counter = 0;

    public readonly string $id;

    private readonly OpenSSLAsymmetricKey $key;

    private readonly string $point;

    /**
     * @param bool $counts Whether it keeps a signature counter; one that does not always reports zero
     */
    public function __construct(
        private readonly bool $counts = true,
    ) {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        $x = is_array($details) && is_array($details['ec'] ?? null) ? ($details['ec']['x'] ?? null) : null;
        $y = is_array($details) && is_array($details['ec'] ?? null) ? ($details['ec']['y'] ?? null) : null;

        if ($key === false || !is_string($x) || !is_string($y)) {
            throw new RuntimeException('No P-256 key could be made.');
        }

        $this->key = $key;
        $this->point = str_pad($x, 32, "\0", STR_PAD_LEFT) . str_pad($y, 32, "\0", STR_PAD_LEFT);
        $this->id = random_bytes(32);
    }

    public function credential(): string
    {
        return Base64Url::encode($this->id);
    }

    /**
     * @param string $options What Passkeys::offer() gave the browser
     */
    public function create(string $options, bool $verified = true, string $origin = self::ORIGIN): string
    {
        $client = $this->client('webauthn.create', $options, $origin);
        $data = $this->data(true, $verified);

        return $this->answer([
            'clientDataJSON' => Base64Url::encode($client),
            'attestationObject' => Base64Url::encode((string) new Encoder()->encode([
                'fmt' => 'packed',
                'attStmt' => ['alg' => -7, 'sig' => $this->sign($data . hash('sha256', $client, true))],
                'authData' => $data,
            ])),
        ]);
    }

    /**
     * @param string $options What Passkeys::ask() gave the browser
     */
    public function get(string $options, bool $verified = true, string $origin = self::ORIGIN): string
    {
        if ($this->counts) {
            $this->counter++;
        }

        $client = $this->client('webauthn.get', $options, $origin);
        $data = $this->data(false, $verified);

        return $this->answer([
            'clientDataJSON' => Base64Url::encode($client),
            'authenticatorData' => Base64Url::encode($data),
            'signature' => Base64Url::encode($this->sign($data . hash('sha256', $client, true))),
        ]);
    }

    /**
     * @param array<string, string> $response
     */
    private function answer(array $response): string
    {
        return json_encode(['id' => $this->credential(), 'rawId' => $this->credential(), 'type' => 'public-key', 'response' => $response], JSON_THROW_ON_ERROR);
    }

    private function client(string $type, string $options, string $origin): string
    {
        $asked = json_decode($options, true);

        return json_encode(['type' => $type, 'challenge' => is_array($asked) && is_string($asked['challenge'] ?? null) ? $asked['challenge'] : '', 'origin' => $origin], JSON_THROW_ON_ERROR);
    }

    private function data(bool $creating, bool $verified): string
    {
        $data = hash('sha256', self::RP, true) . pack('C', 0x01 | ($verified ? 0x04 : 0x00) | ($creating ? 0x40 : 0x00)) . pack('N', $this->counts ? $this->counter : 0);

        if (!$creating) {
            return $data;
        }

        return $data . str_repeat("\0", 16) . pack('n', strlen($this->id)) . $this->id . (string) new Encoder()->encode([
            1 => 2,
            3 => -7,
            -1 => 1,
            -2 => substr($this->point, 0, 32),
            -3 => substr($this->point, 32, 32),
        ]);
    }

    private function sign(string $bytes): string
    {
        $signature = '';
        openssl_sign($bytes, $signature, $this->key, OPENSSL_ALGO_SHA256);

        return is_string($signature) ? $signature : '';
    }
}
