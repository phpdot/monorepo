<?php

declare(strict_types=1);

/**
 * The encryptor of `->secure()` records, bound only when config/tracelog.php gives a key: without one nothing binds
 * it, and secure records are dropped, never written in plaintext.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\TraceLog;

use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Logs\EncryptorInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\TraceLog\Encryption\ChaChaEncryptor;

#[Definitions]
final class TraceLogDefinitions implements DefinitionsProviderInterface
{
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $key = $config->dto('tracelog', TraceLogConfig::class)->encryptionKey;

        if ($key === null) {
            return [];
        }

        return [EncryptorInterface::class => singleton(static fn(): EncryptorInterface => new ChaChaEncryptor($key))];
    }
}
