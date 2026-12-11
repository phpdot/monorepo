<?php

declare(strict_types=1);

namespace PHPdot\Package\Tests\Generator;

use PHPdot\Container\Scope;
use PHPdot\Package\Generator\DefinitionGenerator;
use PHPdot\Package\Scanner\PackageMeta;
use PHPdot\Package\Scanner\ScannedClass;
use PHPdot\Package\Tests\Fixtures\BuiltinFirstService;
use PHPdot\Package\Tests\Fixtures\InheritedService;
use PHPdot\Package\Tests\Fixtures\IntersectionService;
use PHPdot\Package\Tests\Fixtures\SampleConfig;
use PHPdot\Package\Tests\Fixtures\SampleInstallHook;
use PHPdot\Package\Tests\Fixtures\SampleInterface;
use PHPdot\Package\Tests\Fixtures\SecondInterface;
use PHPdot\Package\Tests\Fixtures\SimpleService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DefinitionGeneratorTest extends TestCase
{
    private DefinitionGenerator $generator;

    protected function setUp(): void
    {
        $this->generator = new DefinitionGenerator();
    }

    #[Test]
    public function it_generates_simple_definition(): void
    {
        $output = $this->generator->generate([
            new ScannedClass(SimpleService::class, Scope::SINGLETON, [], [], null, 'app/pkg'),
        ]);

        self::assertStringContainsString('Scope::SINGLETON', $output);
        self::assertMatchesRegularExpression(
            '/\\\\PHPdot\\\\Package\\\\Tests\\\\Fixtures\\\\SimpleService::class\s*=>\s*new ScopedDefinition\(\s*scope:\s*Scope::SINGLETON,\s*\),/',
            $output,
        );
    }

    #[Test]
    public function marksAnInheritedClassAndItsBindingsInherited(): void
    {
        $output = $this->generator->generate([
            new ScannedClass(InheritedService::class, Scope::SCOPED, [], [SampleInterface::class], null, 'app/pkg', inherit: true),
        ]);

        self::assertMatchesRegularExpression(
            '/\\\\PHPdot\\\\Package\\\\Tests\\\\Fixtures\\\\InheritedService::class\s*=>\s*new ScopedDefinition\(\s*scope:\s*Scope::SCOPED, inherit: true,\s*\),/',
            $output,
        );
        self::assertMatchesRegularExpression(
            '/\\\\PHPdot\\\\Package\\\\Tests\\\\Fixtures\\\\SampleInterface::class\s*=>\s*new ScopedDefinition\(\s*scope:\s*Scope::SCOPED, inherit: true,/',
            $output,
        );
    }

    #[Test]
    public function leavesInheritOutOfAnOrdinaryScopedClass(): void
    {
        $output = $this->generator->generate([
            new ScannedClass(SimpleService::class, Scope::SCOPED, [], [], null, 'app/pkg'),
        ]);

        self::assertStringNotContainsString('inherit', $output);
    }

    #[Test]
    public function it_generates_factory_with_params(): void
    {
        $output = $this->generator->generate([
            new ScannedClass(IntersectionService::class, Scope::SCOPED, ['depA' => SampleInterface::class, 'depB' => SecondInterface::class], [], null, 'app/pkg'),
        ]);

        self::assertStringContainsString('Scope::SCOPED', $output);
        self::assertStringContainsString('depA: $c->get(\\' . SampleInterface::class . '::class)', $output);
        self::assertStringContainsString('depB: $c->get(\\' . SecondInterface::class . '::class)', $output);
        self::assertStringContainsString('new \\' . IntersectionService::class . '(', $output);
    }

    #[Test]
    public function it_generates_config_dto(): void
    {
        $output = $this->generator->generate([
            new ScannedClass(SampleConfig::class, Scope::SINGLETON, [], [], 'sample', 'app/pkg'),
        ]);

        self::assertStringContainsString("->dto('sample', \\" . SampleConfig::class . '::class)', $output);
        self::assertStringContainsString('\\PHPdot\\Config\\Configuration::class', $output);
    }

    #[Test]
    public function it_skips_classes_without_a_scope(): void
    {
        // An install-hook-only class carries no scope and gets no definition.
        $output = $this->generator->generate([
            new ScannedClass(SampleInstallHook::class, null, [], [], null, 'app/pkg', [], true),
        ]);

        self::assertStringNotContainsString(SampleInstallHook::class, $output);
    }

    #[Test]
    public function it_generates_interface_binding(): void
    {
        $output = $this->generator->generate([
            new ScannedClass(SimpleService::class, Scope::SINGLETON, [], [SampleInterface::class], null, 'app/pkg'),
        ]);

        self::assertStringContainsString('\\' . SampleInterface::class . '::class', $output);
        self::assertStringContainsString('$c->get(\\' . SimpleService::class . '::class)', $output);
    }

    #[Test]
    public function it_groups_by_package(): void
    {
        $output = $this->generator->generate([
            new ScannedClass(SimpleService::class, Scope::SINGLETON, [], [], null, 'vendor/alpha'),
            new ScannedClass(InheritedService::class, Scope::SINGLETON, [], [], null, 'vendor/beta'),
        ]);

        self::assertStringContainsString('vendor/alpha', $output);
        self::assertStringContainsString('vendor/beta', $output);
    }

    #[Test]
    public function it_generates_valid_php(): void
    {
        $output = $this->generator->generate([
            new ScannedClass(SimpleService::class, Scope::SINGLETON, ['dep' => InheritedService::class], [SampleInterface::class], 'svc', 'app/pkg'),
        ]);

        $tokens = token_get_all($output);
        self::assertNotEmpty($tokens);
    }

    #[Test]
    public function it_generates_multiple_binds(): void
    {
        $output = $this->generator->generate([
            new ScannedClass(SimpleService::class, Scope::SINGLETON, [], [SampleInterface::class, SecondInterface::class], null, 'app/pkg'),
        ]);

        self::assertStringContainsString('\\' . SampleInterface::class . '::class', $output);
        self::assertStringContainsString('\\' . SecondInterface::class . '::class', $output);
    }

    #[Test]
    public function it_uses_correct_scope_strings(): void
    {
        $output = $this->generator->generate([
            new ScannedClass(SimpleService::class, Scope::SINGLETON, [], [], null, 'a'),
            new ScannedClass(InheritedService::class, Scope::SCOPED, [], [], null, 'a'),
            new ScannedClass(BuiltinFirstService::class, Scope::TRANSIENT, [], [], null, 'a'),
        ]);

        self::assertStringContainsString('Scope::SINGLETON', $output);
        self::assertStringContainsString('Scope::SCOPED', $output);
        self::assertStringContainsString('Scope::TRANSIENT', $output);
    }

    #[Test]
    public function it_uses_leading_backslash(): void
    {
        $output = $this->generator->generate([
            new ScannedClass(SimpleService::class, Scope::SINGLETON, ['dep' => InheritedService::class], [], null, 'app/pkg'),
        ]);

        self::assertStringContainsString('\\' . SimpleService::class . '::class', $output);
        self::assertStringContainsString('\\' . InheritedService::class . '::class', $output);
    }

    #[Test]
    public function it_handles_empty_input(): void
    {
        $output = $this->generator->generate([]);

        self::assertStringContainsString('return [', $output);
        self::assertStringContainsString('];', $output);

        $tokens = token_get_all($output);
        self::assertNotEmpty($tokens);
    }

    #[Test]
    public function it_emits_self_bindings_for_package_manager_and_manifest(): void
    {
        $output = $this->generator->generate([]);

        self::assertStringContainsString('\\PHPdot\\Package\\PackageManager::class', $output);
        self::assertStringContainsString('\\PHPdot\\Package\\Manifest::class', $output);
        self::assertStringContainsString('->manifest()', $output);
    }

    #[Test]
    public function self_bindings_appear_even_with_scanned_classes(): void
    {
        $output = $this->generator->generate([
            new ScannedClass(SimpleService::class, Scope::SINGLETON, [], [], null, 'app/pkg'),
        ]);

        self::assertStringContainsString('\\PHPdot\\Package\\Manifest::class', $output);
        self::assertStringContainsString('\\PHPdot\\Package\\PackageManager::class', $output);
    }

    #[Test]
    public function it_has_professional_header(): void
    {
        $output = $this->generator->generate([
            new ScannedClass(SimpleService::class, Scope::SINGLETON, [], [], null, 'app/pkg'),
        ]);

        self::assertStringContainsString('PHPdot Container Definitions', $output);
        self::assertStringContainsString('@generated   phpdot/package', $output);
        self::assertStringContainsString('@date', $output);
        self::assertStringContainsString('Do not edit', $output);
    }

    #[Test]
    public function it_uses_docblock_section_headers(): void
    {
        $packages = [
            'vendor/alpha' => new PackageMeta(
                name: 'vendor/alpha',
                description: 'Alpha package description.',
                url: 'https://github.com/vendor/alpha',
            ),
        ];

        $output = $this->generator->generate([
            new ScannedClass(SimpleService::class, Scope::SINGLETON, [], [], null, 'vendor/alpha'),
        ], $packages);

        self::assertStringContainsString('/**', $output);
        self::assertStringContainsString('vendor/alpha', $output);
        self::assertStringContainsString('Alpha package description.', $output);
        self::assertStringContainsString('@see https://github.com/vendor/alpha', $output);
        self::assertStringNotContainsString('// ───', $output);
    }
}
