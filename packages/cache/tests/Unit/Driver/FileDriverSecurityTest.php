<?php

declare(strict_types=1);

/**
 * FileDriver reads back only plain data it wrote: a planted object is a miss, and so is a signed file moved or forged.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cache\Tests\Unit\Driver;

use ArrayObject;
use PHPdot\Cache\Driver\FileDriver;
use PHPdot\Cache\Exception\InvalidNamespaceException;
use PHPdot\Cache\Tests\Support\HmacSigner;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FileDriverSecurityTest extends TestCase
{
    private const array WORDS = ['hello' => 'Hello, {name}', 'nested' => ['a' => 'é']];

    private string $directory;
    private FileDriver $plain;
    private FileDriver $signed;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phpdot-cache-' . bin2hex(random_bytes(6));
        $this->plain = new FileDriver($this->directory);
        $this->signed = new FileDriver($this->directory, new HmacSigner('a-test-key-of-thirty-two-bytes-ok'));
    }

    protected function tearDown(): void
    {
        $this->plain->clear();

        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    #[Test]
    public function plainDataComesBack(): void
    {
        self::assertTrue($this->signed->set('words', self::WORDS, 60));
        self::assertSame(self::WORDS, $this->signed->get('words'));
        self::assertTrue($this->signed->has('words'));
    }

    #[Test]
    public function aStoredFileIsTheExpiryHeaderThenJson(): void
    {
        $this->plain->set('words', self::WORDS);

        self::assertSame(
            pack('J', 0) . '{"hello":"Hello, {name}","nested":{"a":"é"}}',
            file_get_contents($this->path('words')),
        );
    }

    #[Test]
    public function aPlantedSerializedObjectIsAMiss(): void
    {
        $this->plant('planted', serialize(new ArrayObject(['x' => 1])));
        $this->plant('std', 'O:8:"stdClass":1:{s:1:"x";i:1;}');
        $this->plant('igbinary', "\x00\x00\x00\x02\x17\x08stdClass\x14\x01\x11\x01x\x06\x01");

        foreach ([$this->plain, $this->signed] as $driver) {
            self::assertNull($driver->get('planted'));
            self::assertNull($driver->get('std'));
            self::assertNull($driver->get('igbinary'));
            self::assertFalse($driver->has('planted'));
        }
    }

    #[Test]
    public function anObjectIsStoredAsThePlainDataItExposes(): void
    {
        $this->plain->set('object', new ArrayObject(['x' => 1]));

        self::assertSame(['x' => 1], $this->plain->get('object'));
    }

    #[Test]
    public function aValueThatIsNotJsonIsRefusedAndWritesNoFile(): void
    {
        self::assertFalse($this->plain->set('binary', "\xB1\x31"));
        self::assertFileDoesNotExist($this->path('binary'));
    }

    #[Test]
    public function aSignedFileMovedToAnotherKeyIsAMiss(): void
    {
        $this->signed->set('words', self::WORDS);
        $this->plant('moved', substr((string) file_get_contents($this->path('words')), 8));

        self::assertNull($this->signed->get('moved'));
    }

    #[Test]
    public function aFileSignedWithAnotherKeyIsAMiss(): void
    {
        $this->signed->set('words', self::WORDS);

        self::assertNull(new FileDriver($this->directory, new HmacSigner('another-key-of-thirty-two-bytes-x'))->get('words'));
    }

    #[Test]
    public function aForgedOrMalformedSignatureIsAMiss(): void
    {
        $this->plant('forged', 'json2:' . str_repeat('0', 64) . ':{"a":"b"}');
        $this->plant('not-hex', 'json2:zz:{"a":"b"}');

        self::assertNull($this->signed->get('forged'));
        self::assertNull($this->signed->get('not-hex'));
    }

    #[Test]
    public function withASignerAnUnsignedFileIsAMiss(): void
    {
        $this->plain->set('words', self::WORDS);

        self::assertNull($this->signed->get('words'));
    }

    #[Test]
    public function anExpiredSignedFileIsAMiss(): void
    {
        $this->signed->set('words', self::WORDS);
        file_put_contents($this->path('words'), pack('J', time() - 1) . substr((string) file_get_contents($this->path('words')), 8));

        self::assertNull($this->signed->get('words'));
        self::assertFalse($this->signed->has('words'));
    }

    #[Test]
    public function anEmptyDirectoryIsRefused(): void
    {
        $this->expectException(InvalidNamespaceException::class);

        new FileDriver('');
    }

    private function plant(string $key, string $payload): void
    {
        $path = $this->path($key);

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o700, true);
        }

        file_put_contents($path, pack('J', 0) . $payload);
    }

    private function path(string $key): string
    {
        return $this->directory . '/' . substr(md5($key), 0, 2) . '/' . md5($key);
    }
}
