<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\TraceLog\Tests;

use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Contracts\Logs\EncryptorInterface;
use PHPdot\Package\PackageManager;
use PHPdot\TraceLog\Encryption\ChaChaEncryptor;
use PHPdot\TraceLog\TraceLogDefinitions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TraceLogDefinitionsTest extends TestCase
{
    #[Test]
    public function anEncryptorIsBoundOnlyWhenAKeyIsGiven(): void
    {
        self::assertSame([], $this->definitions(['encryptionKey' => '']));

        $definitions = $this->definitions(['encryptionKey' => base64_encode(str_repeat('k', 32))]);

        self::assertSame([EncryptorInterface::class], array_keys($definitions));
    }

    #[Test]
    public function theBoundEncryptorIsChaChaOnTheConfiguredKey(): void
    {
        $key = base64_encode(random_bytes(32));
        $definitions = $this->definitions(['encryptionKey' => $key]);

        $encryptor = new ContainerBuilder()->addDefinitions($definitions)->build()->get(EncryptorInterface::class);

        self::assertInstanceOf(ChaChaEncryptor::class, $encryptor);
        self::assertSame('secret', new ChaChaEncryptor($key)->decrypt($encryptor->encrypt('secret')));
    }

    /**
     * @param array<string, mixed> $tracelog
     *
     * @return array<string, mixed>
     */
    private function definitions(array $tracelog): array
    {
        $dir = sys_get_temp_dir() . '/phpdot_tracelog_definitions_' . uniqid();
        mkdir($dir);
        file_put_contents($dir . '/tracelog.php', '<?php return ' . var_export($tracelog, true) . ';');

        try {
            return TraceLogDefinitions::definitions(new Configuration($dir), new PackageManager($dir)->loadedManifest());
        } finally {
            unlink($dir . '/tracelog.php');
            rmdir($dir);
        }
    }
}
