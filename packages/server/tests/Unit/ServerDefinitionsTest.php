<?php

declare(strict_types=1);

namespace PHPdot\Server\Tests\Unit;

use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;

use function PHPdot\Container\scoped;

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Package\PackageManager;
use PHPdot\Server\Cli\StartCommand;
use PHPdot\Server\Config\ServerConfig;
use PHPdot\Server\Exception\ServerException;
use PHPdot\Server\ServerDefinitions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionParameter;

final class ServerDefinitionsTest extends TestCase
{
    #[Test]
    public function theStartCommandServesServerHandlerWhichIsTheProjectsPipeline(): void
    {
        $pipeline = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new ResponseFactory()->createResponse(204);
            }
        };
        $dir = sys_get_temp_dir() . '/phpdot_server_definitions_' . uniqid();
        mkdir($dir);
        $config = new Configuration($dir);

        $container = new ContainerBuilder()
            ->addDefinitions([RequestHandlerInterface::class => $pipeline])
            ->addDefinitions(ServerDefinitions::definitions($config, new PackageManager($dir)->loadedManifest()))
            ->build();
        rmdir($dir);

        self::assertSame($pipeline, $container->get(ServerDefinitions::HANDLER));

        $inject = new ReflectionParameter([StartCommand::class, '__construct'], 'handler')->getAttributes()[0]->getArguments();
        self::assertSame([ServerDefinitions::HANDLER], $inject, 'the start command asks for server.handler, which a wrapping package replaces');
    }

    #[Test]
    public function aPipelineBoundPerRequestStopsTheBoot(): void
    {
        $dir = sys_get_temp_dir() . '/phpdot_server_definitions_' . uniqid();
        mkdir($dir);
        $config = new Configuration($dir);

        $container = new ContainerBuilder()
            ->addDefinitions([RequestHandlerInterface::class => scoped(static fn(): RequestHandlerInterface => new class implements RequestHandlerInterface {
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return new ResponseFactory()->createResponse(204);
                }
            })])
            ->addDefinitions(ServerDefinitions::definitions($config, new PackageManager($dir)->loadedManifest()))
            ->build();
        rmdir($dir);

        $this->expectException(ServerException::class);
        $this->expectExceptionMessage('with singleton()');

        $container->get(ServerDefinitions::HANDLER);
    }

    #[Test]
    public function theClusterRegistryIsOffByDefault(): void
    {
        $master = new ServerConfig();

        self::assertFalse($master->cluster, 'a single server needs nothing outside');
        self::assertNull($master->clusterConnection);
    }
}
