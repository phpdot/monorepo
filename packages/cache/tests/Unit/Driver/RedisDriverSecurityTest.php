<?php

declare(strict_types=1);

/**
 * RedisDriver reads back only plain data it wrote: a planted object is a miss, and so is a signed value moved or forged.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cache\Tests\Unit\Driver;

use ArrayObject;
use PHPdot\Cache\Driver\RedisDriver;
use PHPdot\Cache\Exception\InvalidNamespaceException;
use PHPdot\Cache\Tests\Support\HmacSigner;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Redis;
use RedisException;

final class RedisDriverSecurityTest extends TestCase
{
    private const string PREFIX = 'phpdot:test-cache:';
    private const array WORDS = ['hello' => 'Hello, {name}', 'nested' => ['a' => 'é'], 'price' => 1.0, 'url' => 'a/b'];

    private Redis $redis;
    private RedisDriver $plain;
    private RedisDriver $signed;

    protected function setUp(): void
    {
        if (!extension_loaded('redis')) {
            self::markTestSkipped('ext-redis not available');
        }

        $this->redis = new Redis();

        try {
            $host = getenv('REDIS_HOST');
            $port = getenv('REDIS_PORT');
            $this->redis->connect(is_string($host) && $host !== '' ? $host : '127.0.0.1', is_string($port) && $port !== '' ? (int) $port : 6379);
            $this->redis->select(15);
            $this->redis->flushDB();
        } catch (RedisException) {
            self::markTestSkipped('Redis server not available');
        }

        $this->plain = new RedisDriver(fn(): \Redis => $this->redis, self::PREFIX);
        $this->signed = new RedisDriver(fn(): \Redis => $this->redis, self::PREFIX, new HmacSigner('a-test-key-of-thirty-two-bytes-ok'));
    }

    protected function tearDown(): void
    {
        if (isset($this->redis) && $this->redis->isConnected()) {
            $this->redis->flushDB();
        }
    }

    #[Test]
    public function plainDataComesBackWithItsLifetime(): void
    {
        self::assertTrue($this->signed->set('words', self::WORDS, 60));
        self::assertSame(self::WORDS, $this->signed->get('words'));
        self::assertTrue($this->signed->has('words'));
        self::assertGreaterThan(0, $this->redis->ttl(self::PREFIX . 'words'));
    }

    #[Test]
    public function aStoredValueIsJsonAndNeverPhpSerialization(): void
    {
        $this->plain->set('words', self::WORDS);

        self::assertSame(
            '{"hello":"Hello, {name}","nested":{"a":"é"},"price":1.0,"url":"a/b"}',
            $this->redis->get(self::PREFIX . 'words'),
        );
    }

    #[Test]
    public function aPlantedSerializedObjectIsAMiss(): void
    {
        $this->redis->set(self::PREFIX . 'planted', serialize(new ArrayObject(['x' => 1])));
        $this->redis->set(self::PREFIX . 'std', 'O:8:"stdClass":1:{s:1:"x";i:1;}');
        $this->redis->set(self::PREFIX . 'igbinary', "\x00\x00\x00\x02\x17\x08stdClass\x14\x01\x11\x01x\x06\x01");

        foreach ([$this->plain, $this->signed] as $driver) {
            self::assertNull($driver->get('planted'));
            self::assertNull($driver->get('std'));
            self::assertNull($driver->get('igbinary'));
            self::assertFalse($driver->has('planted'));
            self::assertSame([], $driver->getMultiple(['planted', 'std', 'igbinary']));
        }
    }

    #[Test]
    public function anObjectIsStoredAsThePlainDataItExposes(): void
    {
        $this->plain->set('object', new ArrayObject(['x' => 1]));

        self::assertSame(['x' => 1], $this->plain->get('object'));
    }

    #[Test]
    public function aValueThatIsNotJsonIsRefused(): void
    {
        self::assertFalse($this->plain->set('binary', "\xB1\x31"));
        self::assertNull($this->plain->get('binary'));
        self::assertFalse($this->plain->setMultiple(['binary' => "\xB1\x31", 'fine' => 'ok']));
        self::assertSame('ok', $this->plain->get('fine'));
    }

    #[Test]
    public function aSignedValueMovedToAnotherKeyIsAMiss(): void
    {
        $this->signed->set('words', self::WORDS);
        $stored = $this->redis->get(self::PREFIX . 'words');
        self::assertIsString($stored);
        $this->redis->set(self::PREFIX . 'moved', $stored);

        self::assertNull($this->signed->get('moved'));
        self::assertSame(['words' => self::WORDS], $this->signed->getMultiple(['words', 'moved']));
    }

    #[Test]
    public function aSignedValueMovedToAnotherPrefixIsAMiss(): void
    {
        $this->signed->set('words', self::WORDS);
        $stored = $this->redis->get(self::PREFIX . 'words');
        self::assertIsString($stored);
        $this->redis->set('phpdot:other-cache:words', $stored);

        $other = new RedisDriver(fn(): \Redis => $this->redis, 'phpdot:other-cache:', new HmacSigner('a-test-key-of-thirty-two-bytes-ok'));

        self::assertNull($other->get('words'));
    }

    #[Test]
    public function aValueSignedWithAnotherKeyIsAMiss(): void
    {
        $this->signed->set('words', self::WORDS);

        $other = new RedisDriver(fn(): \Redis => $this->redis, self::PREFIX, new HmacSigner('another-key-of-thirty-two-bytes-x'));

        self::assertNull($other->get('words'));
    }

    #[Test]
    public function aForgedOrMalformedSignatureIsAMiss(): void
    {
        $this->redis->set(self::PREFIX . 'forged', 'json2:' . str_repeat('0', 64) . ':{"a":"b"}');
        $this->redis->set(self::PREFIX . 'not-hex', 'json2:zz:{"a":"b"}');
        $this->redis->set(self::PREFIX . 'odd', 'json2:abc:{"a":"b"}');
        $this->redis->set(self::PREFIX . 'empty', 'json2::{"a":"b"}');
        $this->redis->set(self::PREFIX . 'bare', 'json2:');

        foreach (['forged', 'not-hex', 'odd', 'empty', 'bare', 'nothing'] as $key) {
            self::assertNull($this->signed->get($key), $key);
        }
    }

    #[Test]
    public function withASignerAnUnsignedValueIsAMiss(): void
    {
        $this->plain->set('words', self::WORDS);

        self::assertNull($this->signed->get('words'));
    }

    #[Test]
    public function withoutASignerASignedValueIsAMiss(): void
    {
        $this->signed->set('words', self::WORDS);

        self::assertNull($this->plain->get('words'));
    }

    #[Test]
    public function clearRemovesWhatWasPlantedUnderThePrefixAndNothingElse(): void
    {
        $this->signed->set('words', self::WORDS);
        $this->redis->set(self::PREFIX . 'planted', 'anything');
        $this->redis->set('someone-else', 'kept');

        self::assertTrue($this->signed->clear());
        self::assertNull($this->signed->get('words'));
        self::assertSame(0, $this->redis->exists(self::PREFIX . 'planted'));
        self::assertSame('kept', $this->redis->get('someone-else'));
    }

    #[Test]
    public function anEmptyPrefixIsRefused(): void
    {
        $this->expectException(InvalidNamespaceException::class);

        new RedisDriver(fn(): \Redis => $this->redis, '');
    }
}
