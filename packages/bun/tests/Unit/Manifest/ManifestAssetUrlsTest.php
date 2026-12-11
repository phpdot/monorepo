<?php

declare(strict_types=1);

namespace PHPdot\Bun\Tests\Unit\Manifest;

use PHPdot\Bun\Bun;
use PHPdot\Bun\Config\BunConfig;
use PHPdot\Bun\Manifest\ManifestAssetUrls;
use PHPdot\Bun\Manifest\ManifestEntryNotFoundException;
use PHPdot\Bun\Manifest\ManifestNotReadableException;
use PHPdot\Bun\Resources\AssetPipeline;
use PHPdot\Container\ContainerBuilder;

use function PHPdot\Container\singleton;

use PHPdot\Contracts\Asset\AssetUrlsInterface;
use PHPdot\Package\Generator\DefinitionGenerator;
use PHPdot\Package\Scanner\PackageScanner;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ManifestAssetUrlsTest extends TestCase
{
    private string $root;

    private AssetPipeline $pipeline;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/phpdot-bun-urls-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/public/build', 0o755, true);

        $config = new BunConfig(resourcesDir: $this->root . '/resources', outputDir: $this->root . '/public/build', baseUrl: 'https://cdn.example/build');
        $this->pipeline = new AssetPipeline(new ReflectionClass(Bun::class)->newInstanceWithoutConstructor(), $config);
    }

    protected function tearDown(): void
    {
        foreach ([$this->root . '/public/build/manifest.json', $this->root . '/definitions.php'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        rmdir($this->root . '/public/build');
        rmdir($this->root . '/public');
        rmdir($this->root);
    }

    #[Test]
    public function itGivesTheAddressesTheManifestGives(): void
    {
        $this->build(['js/app-BX.js' => 'app.ts', 'css/app-QZ.css' => 'app.css']);
        $urls = new ManifestAssetUrls($this->pipeline);

        self::assertSame('https://cdn.example/build/css/app-QZ.css', $urls->css('app.css'));
        self::assertSame('https://cdn.example/build/js/app-BX.js', $urls->js('app.ts'));
        self::assertSame($this->pipeline->manifest()->css('app.css'), $urls->css('app.css'));
        self::assertSame($this->pipeline->manifest()->js('app.ts'), $urls->js('app.ts'));
    }

    #[Test]
    public function anEntryTheBuildDoesNotHaveIsRefusedAsBefore(): void
    {
        $this->build(['js/app-BX.js' => 'app.ts']);

        $this->expectException(ManifestEntryNotFoundException::class);

        new ManifestAssetUrls($this->pipeline)->css('missing.css');
    }

    #[Test]
    public function withoutABuildTheManifestCannotBeRead(): void
    {
        $this->expectException(ManifestNotReadableException::class);

        new ManifestAssetUrls($this->pipeline)->js('app.ts');
    }

    #[Test]
    public function aRebuildIsPickedUpWithoutANewInstance(): void
    {
        $urls = new ManifestAssetUrls($this->pipeline);

        $this->build(['js/app-BX.js' => 'app.ts']);
        $before = $urls->js('app.ts');

        $this->build(['js/app-NEW.js' => 'app.ts']);

        self::assertSame('https://cdn.example/build/js/app-BX.js', $before);
        self::assertSame('https://cdn.example/build/js/app-NEW.js', $urls->js('app.ts'));
    }

    #[Test]
    public function theContractResolvesToTheManifestThroughThePackageDefinitions(): void
    {
        $classes = (new PackageScanner())->scanDirectory(\dirname(__DIR__, 3) . '/src', 'PHPdot\\Bun\\', 'phpdot/bun');
        file_put_contents($this->root . '/definitions.php', (new DefinitionGenerator())->generate($classes));

        $pipeline = $this->pipeline;
        $container = (new ContainerBuilder())
            ->addDefinitionsFromFile($this->root . '/definitions.php')
            ->addDefinitions([AssetPipeline::class => singleton(static fn(): AssetPipeline => $pipeline)])
            ->build();

        self::assertInstanceOf(ManifestAssetUrls::class, $container->get(AssetUrlsInterface::class));
    }

    /**
     * @param array<string, string> $outputs Output path => the entry that produced it
     */
    private function build(array $outputs): void
    {
        $map = [];

        foreach ($outputs as $output => $entry) {
            $map[$output] = ['entryPoint' => $entry];
        }

        file_put_contents($this->root . '/public/build/manifest.json', json_encode(['outputs' => $map], JSON_THROW_ON_ERROR));
    }
}
