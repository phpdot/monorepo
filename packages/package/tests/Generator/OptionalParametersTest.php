<?php

declare(strict_types=1);

namespace PHPdot\Package\Tests\Generator;

use PHPdot\Container\ContainerBuilder;
use PHPdot\Container\Scope;

use function PHPdot\Container\scoped;
use function PHPdot\Container\singleton;

use PHPdot\Container\Validation\ScopeMismatchException;
use PHPdot\Package\Generator\DefinitionGenerator;
use PHPdot\Package\Scanner\PackageScanner;
use PHPdot\Package\Scanner\ScannedClass;
use PHPdot\Package\Tests\Fixtures\NamedDependencyService;
use PHPdot\Package\Tests\Fixtures\OptionalDependencyService;
use PHPdot\Package\Tests\Fixtures\OptionalEveryKindService;
use PHPdot\Package\Tests\Fixtures\SampleInterface;
use PHPdot\Package\Tests\Fixtures\SecondInterface;
use PHPdot\Package\Tests\Fixtures\SimpleService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The generated file, loaded into a real container: an optional argument is the bound one, else the default.
 */
final class OptionalParametersTest extends TestCase
{
    private string $file = '';

    protected function tearDown(): void
    {
        if ($this->file !== '') {
            unlink($this->file);
        }
    }

    #[Test]
    public function aBoundTypeIsInjected(): void
    {
        $bound = self::createStub(SampleInterface::class);

        self::assertSame($bound, $this->service([SampleInterface::class => singleton(static fn(): SampleInterface => $bound)])->optional);
    }

    #[Test]
    public function anUnboundTypeLeavesTheDefault(): void
    {
        self::assertNull($this->service([])->optional);
    }

    #[Test]
    public function aBoundTypeThatFailsToBuildThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('broken');

        $this->service([SampleInterface::class => singleton(static fn(): SampleInterface => throw new RuntimeException('broken'))]);
    }

    #[Test]
    public function aNamedEntryAndAUnionAreWrittenAsTheContainerReadsThem(): void
    {
        $output = new DefinitionGenerator()->generate([
            new ScannedClass(
                OptionalEveryKindService::class,
                Scope::SINGLETON,
                ['service' => SimpleService::class],
                [],
                null,
                'app/pkg',
                optionalParams: ['named' => ['sample.named'], 'either' => [SampleInterface::class, SecondInterface::class]],
            ),
        ]);

        self::assertStringContainsString("'named' => 'sample.named',", $output);
        self::assertStringContainsString("'either' => [\\" . SampleInterface::class . '::class, \\' . SecondInterface::class . '::class],', $output);
    }

    #[Test]
    public function aRequiredParameterReceivesTheEntryItNames(): void
    {
        $scanned = array_values(array_filter(
            new PackageScanner()->scanDirectory(dirname(__DIR__) . '/Fixtures', 'PHPdot\\Package\\Tests\\Fixtures\\', 'app/pkg'),
            static fn(ScannedClass $class): bool => $class->class === NamedDependencyService::class,
        ));
        $reports = new SimpleService();
        $this->file = (string) tempnam(sys_get_temp_dir(), 'definitions');
        file_put_contents($this->file, new DefinitionGenerator()->generate($scanned));

        $service = new ContainerBuilder()
            ->addDefinitionsFromFile($this->file)
            ->addDefinitions([SimpleService::class => singleton(), 'sample.reports' => singleton(static fn(): SimpleService => $reports)])
            ->build()
            ->get(NamedDependencyService::class);

        self::assertInstanceOf(NamedDependencyService::class, $service);
        self::assertSame($reports, $service->reports);
        self::assertNotSame($reports, $service->default);
    }

    #[Test]
    public function aGeneratedSingletonIsRefusedAScopedEntryItNames(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'definitions');
        file_put_contents($this->file, new DefinitionGenerator()->generate([
            new ScannedClass(NamedDependencyService::class, Scope::SINGLETON, ['default' => SimpleService::class, 'reports' => 'sample.reports'], [], null, 'app/pkg'),
        ]));

        $this->expectException(ScopeMismatchException::class);

        new ContainerBuilder()
            ->addDefinitionsFromFile($this->file)
            ->addDefinitions([SimpleService::class => singleton(), 'sample.reports' => scoped(SimpleService::class)])
            ->build();
    }

    /**
     * @param array<string, mixed> $definitions
     */
    private function service(array $definitions): OptionalDependencyService
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'definitions');
        file_put_contents($this->file, new DefinitionGenerator()->generate([
            new ScannedClass(SimpleService::class, Scope::SINGLETON, [], [], null, 'app/pkg'),
            new ScannedClass(
                OptionalDependencyService::class,
                Scope::SINGLETON,
                ['service' => SimpleService::class],
                [],
                null,
                'app/pkg',
                optionalParams: ['optional' => [SampleInterface::class]],
            ),
        ]));

        $service = new ContainerBuilder()
            ->addDefinitionsFromFile($this->file)
            ->addDefinitions($definitions)
            ->build()
            ->get(OptionalDependencyService::class);

        self::assertInstanceOf(OptionalDependencyService::class, $service);

        return $service;
    }
}
