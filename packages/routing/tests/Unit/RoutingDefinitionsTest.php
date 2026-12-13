<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\Tests\Unit;

use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Contracts\Package\KeptDiscovery;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Package\PackageManager;
use PHPdot\Routing\Exception\RoutingException;
use PHPdot\Routing\RouteDiscovery;
use PHPdot\Routing\RouteProviders;
use PHPdot\Routing\Router;
use PHPdot\Routing\RoutingDefinitions;
use PHPdot\Routing\Tests\Stubs\More\BetaRoutes;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use RuntimeException;

final class RoutingDefinitionsTest extends TestCase
{
    private const string MORE = __DIR__ . '/../Stubs/More';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdot_routing_definitions_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[Test]
    public function theRouterIsMountedFromTheConfiguredPathsAtTheConfiguredAddress(): void
    {
        $router = $this->router($this->container(['url' => 'https://example.com', 'basePath' => '/app', 'paths' => [self::MORE]]));

        self::assertSame('https://example.com', $router->getBaseUrl());
        self::assertSame('/app', $router->getBasePath());
        self::assertSame(['/beta'], array_column($router->list(), 'pattern'));
    }

    #[Test]
    public function routingListReadsTheDiscoveryThatMountedTheRouter(): void
    {
        $container = $this->container(['paths' => [self::MORE]]);
        $this->router($container);
        $discovery = $container->get(RouteDiscovery::class);

        self::assertInstanceOf(RouteDiscovery::class, $discovery);
        self::assertNotSame([], $discovery->provenance(), 'the provider of each route is known to routing:list');
    }

    #[Test]
    public function twoRoutesSharingANameStopTheBootByDefault(): void
    {
        $container = $this->container(['paths' => [dirname(__DIR__) . '/Stubs/Providers']]);

        $this->expectException(RoutingException::class);
        $this->expectExceptionMessage('alpha');

        $this->router($container);
    }

    #[Test]
    public function theUniqueNamesCheckIsOffOnlyByName(): void
    {
        $router = $this->router($this->container(['paths' => [dirname(__DIR__) . '/Stubs/Providers'], 'uniqueNames' => false]));

        self::assertSame(['alpha', 'alpha'], array_values(array_filter(array_column($router->list(), 'name'), static fn(mixed $name): bool => $name === 'alpha')));
    }

    #[Test]
    public function optimizeKeepsWhatAScanFinds(): void
    {
        file_put_contents($this->dir . '/routing.php', '<?php return ' . var_export(['paths' => [self::MORE]], true) . ';');

        self::assertSame(['paths' => [self::MORE], 'found' => [BetaRoutes::class]], new RouteProviders()->discover(new Configuration($this->dir), new PackageManager($this->dir)->loadedManifest()));
    }

    #[Test]
    public function aKeptListMountsTheRouterWithoutScanning(): void
    {
        new PackageManager($this->dir)->cache(RouteProviders::NAME, KeptDiscovery::of([$this->dir . '/no-such-folder'], [BetaRoutes::class]));

        $router = $this->router($this->container(['paths' => [$this->dir . '/no-such-folder']]));

        self::assertSame(['/beta'], array_column($router->list(), 'pattern'));
    }

    #[Test]
    public function routesKeptForOtherFoldersAreNeverServed(): void
    {
        new PackageManager($this->dir)->cache(RouteProviders::NAME, KeptDiscovery::of([self::MORE, $this->dir . '/Demo'], [BetaRoutes::class]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('than config names now (' . self::MORE . ')');

        $this->router($this->container(['paths' => [self::MORE]]));
    }

    /**
     * @param array<string, mixed> $routing
     */
    private function container(array $routing): ContainerInterface
    {
        file_put_contents($this->dir . '/routing.php', '<?php return ' . var_export($routing, true) . ';');

        return new ContainerBuilder()
            ->addDefinitions([
                ...RoutingDefinitions::definitions(new Configuration($this->dir), new PackageManager($this->dir)->loadedManifest()),
                ResponseFactoryInterface::class => new ResponseFactory(),
            ])
            ->build();
    }

    private function router(ContainerInterface $container): Router
    {
        $router = $container->get(Router::class);
        self::assertInstanceOf(Router::class, $router);

        return $router;
    }
}
