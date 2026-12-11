<?php

declare(strict_types=1);

namespace PHPdot\Cache\Tests\Unit;

use PHPdot\Cache\Serializer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SerializerTest extends TestCase
{
    private Serializer $serializer;

    protected function setUp(): void
    {
        $this->serializer = new Serializer();
    }

    #[Test]
    public function serializesAndUnserializesString(): void
    {
        $data = $this->serializer->serialize('hello');
        self::assertNotNull($data);
        $result = $this->serializer->unserialize($data);

        self::assertSame('hello', $result);
    }

    #[Test]
    public function serializesAndUnserializesInteger(): void
    {
        $data = $this->serializer->serialize(42);
        self::assertNotNull($data);
        $result = $this->serializer->unserialize($data);

        self::assertSame(42, $result);
    }

    #[Test]
    public function serializesAndUnserializesArray(): void
    {
        $array = ['key' => 'value', 'nested' => [1, 2, 3]];
        $data = $this->serializer->serialize($array);
        self::assertNotNull($data);
        $result = $this->serializer->unserialize($data);

        self::assertSame($array, $result);
    }

    #[Test]
    public function anObjectComesBackAsThePlainDataItExposes(): void
    {
        $obj = new \stdClass();
        $obj->name = 'test';
        $obj->value = 123;

        $data = $this->serializer->serialize($obj);

        self::assertSame('{"name":"test","value":123}', $data);
        self::assertSame(['name' => 'test', 'value' => 123], $this->serializer->unserialize($data));
    }

    #[Test]
    public function phpSerializationIsNeverReadBack(): void
    {
        self::assertNull($this->serializer->unserialize(serialize(new \stdClass())));
        self::assertNull($this->serializer->unserialize('O:8:"stdClass":0:{}'));
        self::assertNull($this->serializer->unserialize(''));
    }

    #[Test]
    public function aValueThatCannotBeJsonIsNotEncoded(): void
    {
        self::assertNull($this->serializer->serialize("\xB1\x31"));
    }

    #[Test]
    public function aValueNestedDeeperThanCanBeReadBackIsNotEncoded(): void
    {
        $deep = 'leaf';

        for ($level = 0; $level < 70; $level++) {
            $deep = [$deep];
        }

        self::assertNull($this->serializer->serialize($deep));
    }

    #[Test]
    public function theDeepestValueThatIsEncodedIsReadBack(): void
    {
        $deep = 'leaf';
        $deepest = null;

        for ($level = 0; $level < 70; $level++) {
            $deep = [$deep];

            if ($this->serializer->serialize($deep) !== null) {
                $deepest = $deep;
            }
        }

        self::assertIsArray($deepest);
        self::assertSame($deepest, $this->serializer->unserialize((string) $this->serializer->serialize($deepest)));
    }

    #[Test]
    public function aFloatKeepsBeingAFloat(): void
    {
        self::assertSame(1.0, $this->serializer->unserialize((string) $this->serializer->serialize(1.0)));
    }

    #[Test]
    public function serializesAndUnserializesNull(): void
    {
        $data = $this->serializer->serialize(null);
        self::assertNotNull($data);
        $result = $this->serializer->unserialize($data);

        self::assertNull($result);
    }

    #[Test]
    public function roundTripPreservesTypes(): void
    {
        $values = [
            'string' => 'hello',
            'int' => 42,
            'float' => 3.14,
            'bool' => true,
            'array' => [1, 'two', 3.0],
            'null' => null,
        ];

        foreach ($values as $label => $value) {
            $serialized = $this->serializer->serialize($value);
            self::assertNotNull($serialized);
            $unserialized = $this->serializer->unserialize($serialized);

            self::assertSame($value, $unserialized, "Round-trip failed for type: {$label}");
        }
    }
}
