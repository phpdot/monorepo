<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Mcp\Tests\Unit;

use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Contracts\Package\KeptDiscovery;
use PHPdot\Iam\Authorization\Contract\AuthorizerInterface;
use PHPdot\Mcp\Bridge\IamActorResolver;
use PHPdot\Mcp\Contract\ActorResolverInterface;
use PHPdot\Mcp\Contract\McpSessionStoreInterface;
use PHPdot\Mcp\Exception\ConfigurationException;
use PHPdot\Mcp\McpDefinitions;
use PHPdot\Mcp\Server\McpConfig;
use PHPdot\Mcp\Tests\Support\FakeAuthorizer;
use PHPdot\Mcp\Tests\Support\Scan\Clean\CatalogTools;
use PHPdot\Mcp\Tool\ToolClasses;
use PHPdot\Mcp\Tool\ToolRegistry;
use PHPdot\Package\PackageManager;
use PHPdot\Redis\Exception\RedisException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use stdClass;

final class McpDefinitionsTest extends TestCase
{
    private const string CLEAN = __DIR__ . '/../Support/Scan/Clean';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdot_mcp_definitions_' . uniqid();
        mkdir($this->dir . '/sessions', 0o755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[Test]
    public function sessionsAreKeptInFilesOfTheirOwnByDefault(): void
    {
        $sessions = $this->container([])->get(McpSessionStoreInterface::class);

        self::assertInstanceOf(McpSessionStoreInterface::class, $sessions);

        $sessions->set('a-session', ['initialized' => true]);

        self::assertSame(['initialized' => true], $sessions->get('a-session'));
        $written = scandir($this->dir . '/sessions');

        self::assertIsArray($written);
        self::assertGreaterThan(2, count($written), 'the store writes under mcp.sessionPath');
    }

    #[Test]
    public function aStoreTheConfigDoesNotKnowStopsTheBoot(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("a session store of file or redis (mcp.sessions), not 'memcached'");

        $this->container(['sessions' => 'memcached']);
    }

    #[Test]
    public function aFileStoreWithoutAFolderStopsTheBoot(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('the directory of the file session store (mcp.sessionPath)');

        new McpConfig(name: 'dot', version: '1.0.0');
    }

    #[Test]
    public function aRedisStoreRunsOnTheNamedConnection(): void
    {
        file_put_contents($this->dir . '/redis.php', '<?php return ' . var_export(['connections' => ['default' => [], 'mcp' => []]], true) . ';');
        $sessions = $this->container(['sessions' => 'redis', 'sessionConnection' => 'mcp'], ['redis.mcp' => new stdClass()])->get(McpSessionStoreInterface::class);

        self::assertInstanceOf(McpSessionStoreInterface::class, $sessions);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("a Redis connection under the container entry 'redis.mcp'");

        $sessions->get('a-session');
    }

    #[Test]
    public function iamAnswersWhoIsActing(): void
    {
        $resolver = $this->container([], [AuthorizerInterface::class => new FakeAuthorizer([], true)])->get(ActorResolverInterface::class);

        self::assertInstanceOf(IamActorResolver::class, $resolver);
    }

    #[Test]
    public function aConnectionRedisDoesNotDefineStopsTheBoot(): void
    {
        $this->expectException(RedisException::class);
        $this->expectExceptionMessage("config/mcp.php names the Redis connection 'mpc'");

        $this->container(['sessions' => 'redis', 'sessionConnection' => 'mpc']);
    }

    #[Test]
    public function optimizeKeepsTheClassesAScanReadsToolsFrom(): void
    {
        file_put_contents($this->dir . '/mcp.php', '<?php return ' . var_export(['name' => 'dot', 'version' => '1.0.0', 'sessionPath' => $this->dir . '/sessions', 'discoveryDirs' => [self::CLEAN]], true) . ';');

        self::assertSame(KeptDiscovery::of([self::CLEAN], [CatalogTools::class]), new ToolClasses()->discover(new Configuration($this->dir), new PackageManager($this->dir)->loadedManifest()));
    }

    #[Test]
    public function keptToolsAreTheOnesAScanFinds(): void
    {
        new PackageManager($this->dir)->cache(ToolClasses::NAME, KeptDiscovery::of([$this->dir . '/no-such-folder'], [CatalogTools::class]));
        $container = $this->container(['discoveryDirs' => [$this->dir . '/no-such-folder']], [AuthorizerInterface::class => new FakeAuthorizer([], true)]);
        $kept = $container->get(ToolRegistry::class);
        self::assertInstanceOf(ToolRegistry::class, $kept);

        $scanned = new ToolRegistry($container, new McpConfig(name: 'dot', version: '1.0.0', discoveryDirs: [self::CLEAN], sessionPath: $this->dir . '/sessions'));

        self::assertEquals($scanned->all(), $kept->all());
        self::assertNotSame([], $kept->all());
    }

    #[Test]
    public function toolsKeptForOtherFoldersAreNeverServed(): void
    {
        new PackageManager($this->dir)->cache(ToolClasses::NAME, KeptDiscovery::of([self::CLEAN, '/app/Demo'], [CatalogTools::class]));
        $container = $this->container(['discoveryDirs' => [self::CLEAN]], [AuthorizerInterface::class => new FakeAuthorizer([], true)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('than config names now (' . self::CLEAN . ')');

        $container->get(ToolRegistry::class);
    }

    /**
     * @param array<string, mixed> $mcp
     * @param array<string, mixed> $bound
     */
    private function container(array $mcp, array $bound = []): ContainerInterface
    {
        $mcp = ['name' => 'dot', 'version' => '1.0.0', 'sessionPath' => $this->dir . '/sessions', ...$mcp];
        file_put_contents($this->dir . '/mcp.php', '<?php return ' . var_export($mcp, true) . ';');

        return new ContainerBuilder()
            ->addDefinitions([...McpDefinitions::definitions(new Configuration($this->dir), new PackageManager($this->dir)->loadedManifest()), ...$bound])
            ->build();
    }
}
