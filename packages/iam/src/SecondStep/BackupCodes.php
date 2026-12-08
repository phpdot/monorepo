<?php

declare(strict_types=1);

/**
 * Backup codes: made at random from letters and digits nobody mistakes for one another, and
 * kept only as a keyed signature, so a stolen table gives no code back. A code is read
 * however it is typed: any case, with or without the dash or spaces.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SecondStep;

use PHPdot\Container\Attribute\Singleton;
use PHPdot\Contracts\Crypt\SignerInterface;
use PHPdot\Iam\Config\IamConfig;
use SensitiveParameter;

#[Singleton]
final readonly class BackupCodes
{
    public const string PURPOSE = 'iam.backup-code';

    private const string ALPHABET = 'abcdefghijkmnpqrstuvwxyz23456789';

    public function __construct(
        private SignerInterface $signer,
        private IamConfig $config,
    ) {}

    /**
     * @return list<string> A new batch, each code as it is shown: "xxxxx-xxxxx"
     */
    public function fresh(): array
    {
        $codes = [];

        while (count($codes) < $this->config->backupCodes) {
            $code = '';

            for ($place = 0; $place < 10; $place++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }

            $codes[substr($code, 0, 5) . '-' . substr($code, 5)] = true;
        }

        return array_keys($codes);
    }

    /**
     * @return string What is kept of a code, in hex
     */
    public function hash(#[SensitiveParameter] string $code): string
    {
        return bin2hex($this->signer->mac(self::plain($code), self::PURPOSE));
    }

    /**
     * Whether the code is the one kept, also when it was kept under a key since rotated.
     */
    public function matches(#[SensitiveParameter] string $code, string $kept): bool
    {
        $plain = self::plain($code);
        $mac = $plain === '' || !ctype_xdigit($kept) || strlen($kept) % 2 !== 0 ? false : hex2bin($kept);

        return is_string($mac) && $this->signer->verifies($mac, $plain, self::PURPOSE);
    }

    private static function plain(#[SensitiveParameter] string $code): string
    {
        return preg_replace('/[^a-z0-9]+/', '', mb_strtolower($code)) ?? '';
    }
}
