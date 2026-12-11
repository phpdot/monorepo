<?php

declare(strict_types=1);

namespace PHPdot\Attribute\Tests\Unit\Discovery;

use PHPdot\Attribute\Discovery\ComposerDiscovery;
use PHPdot\Attribute\Enum\StructureType;
use PHPdot\Attribute\Tests\Fixtures\Attributes\Route;
use PHPdot\Attribute\Tests\Fixtures\Classes\AnnotatedController;
use PHPdot\Attribute\Tests\Fixtures\Classes\AnnotatedEnum;
use PHPdot\Attribute\Tests\Fixtures\Classes\PlainClass;
use PHPdot\Attribute\Tests\Fixtures\Unmapped\UnmappedClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ComposerDiscoveryTest extends TestCase
{
    private ComposerDiscovery $discovery;

    private string $projectRoot;

    protected function setUp(): void
    {
        $this->discovery = new ComposerDiscovery();
        $this->projectRoot = dirname(__DIR__, 2) . '/Fixtures/ComposerProject';
    }

    #[Test]
    public function readsClassmap(): void
    {
        $classes = $this->discovery->discover($this->projectRoot);

        self::assertSame([
            ComposerDiscovery::class,
            StructureType::class,
            Route::class,
            AnnotatedController::class,
            AnnotatedEnum::class,
            PlainClass::class,
            UnmappedClass::class,
        ], $classes);
    }

    #[Test]
    public function filtersByDirectory(): void
    {
        $srcDir = dirname(__DIR__, 3) . '/src';
        $classes = $this->discovery->discover(
            $this->projectRoot,
            directories: [$srcDir],
        );

        self::assertSame([
            ComposerDiscovery::class,
            StructureType::class,
        ], $classes);
    }

    #[Test]
    public function filtersByNamespace(): void
    {
        $classes = $this->discovery->discover(
            $this->projectRoot,
            namespaces: ['PHPdot\\Attribute\\Tests\\Fixtures\\Classes\\'],
        );

        self::assertSame([
            AnnotatedController::class,
            AnnotatedEnum::class,
            PlainClass::class,
        ], $classes);
    }

    #[Test]
    public function excludesPatterns(): void
    {
        $classes = $this->discovery->discover(
            $this->projectRoot,
            namespaces: ['PHPdot\\Attribute\\'],
            excludePatterns: ['*Enum*'],
        );

        self::assertSame([
            ComposerDiscovery::class,
            Route::class,
            AnnotatedController::class,
            PlainClass::class,
            UnmappedClass::class,
        ], $classes);
    }

    #[Test]
    public function returnsEmptyWhenClassmapDoesNotExist(): void
    {
        $classes = $this->discovery->discover('/tmp/nonexistent-project-' . uniqid());

        self::assertSame([], $classes);
    }
}
