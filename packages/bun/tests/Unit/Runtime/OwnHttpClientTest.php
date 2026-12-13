<?php

declare(strict_types=1);

namespace PHPdot\Bun\Tests\Unit\Runtime;

use PHPdot\Bun\Config\BunConfig;
use PHPdot\Bun\Http\HttpClient;
use PHPdot\Bun\Registry\NpmRegistryClient;
use PHPdot\Bun\Runtime\BinaryDownloader;
use PHPdot\Bun\Tests\Support\FakeHttpClient;
use PHPdot\Container\ContainerBuilder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use ReflectionProperty;

/**
 * The application's own outbound client never reaches bun, and bun's never becomes the application's.
 */
final class OwnHttpClientTest extends TestCase
{
    #[Test]
    public function bunDownloadsWithItsOwnClientWhateverTheApplicationBinds(): void
    {
        $container = (new ContainerBuilder())
            ->scanAttributesIn(dirname(__DIR__, 3) . '/src')
            ->addDefinitions([
                ClientInterface::class => static fn(): FakeHttpClient => new FakeHttpClient(),
                BunConfig::class => static fn(): BunConfig => new BunConfig(resourcesDir: '/tmp/r', outputDir: '/tmp/r/public/build'),
            ])
            ->build();

        foreach ([BinaryDownloader::class, NpmRegistryClient::class] as $user) {
            $service = $container->get($user);
            self::assertInstanceOf($user, $service);

            self::assertInstanceOf(HttpClient::class, new ReflectionProperty($user, 'http')->getValue($service), $user);
            self::assertInstanceOf(HttpClient::class, new ReflectionProperty($user, 'requestFactory')->getValue($service), $user);
        }

        self::assertInstanceOf(FakeHttpClient::class, $container->get(ClientInterface::class), 'the application keeps its own binding');
    }
}
