<?php

declare(strict_types=1);

namespace PHPdot\Container\Tests;

use PHPdot\Container\Scanner\AttributeScanner;
use PHPdot\Container\Scope;
use PHPdot\Container\Tests\Fixtures\Attribute\ScopedFixture;
use PHPdot\Container\Tests\Fixtures\Attribute\SingletonFixture;
use PHPdot\Container\Tests\Fixtures\Attribute\TransientFixture;
use PHPdot\Container\Tests\Fixtures\Attribute\UntaggedFixture;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AttributeTest extends TestCase
{
    private AttributeScanner $scanner;

    protected function setUp(): void
    {
        $this->scanner = new AttributeScanner();
    }

    #[Test]
    public function scansSingletonScopedAndTransientFromDirectory(): void
    {
        $results = $this->scanner->scanDirectory(__DIR__ . '/Fixtures/Attribute');

        self::assertSame(Scope::SINGLETON, $results[SingletonFixture::class] ?? null);
        self::assertSame(Scope::SCOPED, $results[ScopedFixture::class] ?? null);
        self::assertSame(Scope::TRANSIENT, $results[TransientFixture::class] ?? null);
    }

    #[Test]
    public function ignoresClassesWithoutLifecycleAttributes(): void
    {
        $results = $this->scanner->scanDirectory(__DIR__ . '/Fixtures/Attribute');

        self::assertArrayNotHasKey(UntaggedFixture::class, $results);
    }
}
