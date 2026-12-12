<?php

declare(strict_types=1);

/**
 * The two commands, and the services as a container builds them.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Tests\Integration;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Crypto\Config\CryptoConfig;
use PHPdot\Crypto\Crypto;
use PHPdot\Crypto\Key;
use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Migration\Migration;
use PHPdot\Database\Migration\MigrationFiles;
use PHPdot\Database\Migration\MigrationWriter;
use PHPdot\Jwt\KeySet\RemoteKeySet;
use PHPdot\OAuth2\Client\Access\Connections;
use PHPdot\OAuth2\Client\Access\Refresher;
use PHPdot\OAuth2\Client\Cli\MigrationCommand;
use PHPdot\OAuth2\Client\Cli\RefreshCommand;
use PHPdot\OAuth2\Client\Config\OAuth2ClientConfig;
use PHPdot\OAuth2\Client\Contract\ConnectionStoreInterface;
use PHPdot\OAuth2\Client\Contract\KeySourcesInterface;
use PHPdot\OAuth2\Client\Contract\ProviderRepositoryInterface;
use PHPdot\OAuth2\Client\Contract\TransportInterface;
use PHPdot\OAuth2\Client\Flow\AuthorizationFlow;
use PHPdot\OAuth2\Client\Flow\TokenSet;
use PHPdot\OAuth2\Client\Identity\RemoteKeySources;
use PHPdot\OAuth2\Client\Provider\ConfigProviderRepository;
use PHPdot\OAuth2\Client\Store\ConnectionsMigration;
use PHPdot\OAuth2\Client\Store\DatabaseConnectionStore;
use PHPdot\OAuth2\Client\Tests\Support\FakeProvider;
use PHPdot\OAuth2\Client\Tests\Support\FixedProviders;
use PHPdot\OAuth2\Client\Tests\Support\TemporaryProject;
use PHPdot\OAuth2\Client\Transport\Answer;
use PHPdot\OAuth2\Client\Transport\Psr18Transport;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class CommandsTest extends TestCase
{
    #[Test]
    public function theWrittenMigrationMakesTheTableAndOnePassRenewsWhatIsDue(): void
    {
        $project = new TemporaryProject();
        $config = new OAuth2ClientConfig();
        $connection = new DatabaseConnection(new SqliteConfig(database: ':memory:'));
        $provider = new FakeProvider();
        $providers = new FixedProviders($provider->definition('storage'));
        $store = new DatabaseConnectionStore($connection, $config);
        $cipher = new Crypto(new CryptoConfig(key: Key::generate()));
        $connections = new Connections($store, $cipher, $providers, $provider);

        $app = new Application('oauth test', '0.1.0');
        $app->setAutoExit(false);
        $app->addCommands([
            new MigrationCommand(new MigrationWriter($project), $config),
            new RefreshCommand(new Refresher($store, $cipher, $providers, $provider, $config, null), $config),
        ]);

        $said = new BufferedOutput();

        try {
            self::assertSame(0, $app->run(new StringInput('oauth:migration'), new BufferedOutput()));
            self::assertSame(0, $app->run(new StringInput('oauth:migration'), $said));

            $written = new MigrationFiles()->under($project->get('database') . '/migrations');
            $file = (string) reset($written);

            self::assertCount(1, $written, 'a second run writes nothing');
            self::assertStringContainsString('Already there: ' . $file, $said->fetch());
            self::assertStringEndsWith('_' . ConnectionsMigration::NAME . '.php', $file);
            self::assertSame(ConnectionsMigration::source($config), file_get_contents($file));
            self::assertFalse($connection->schema()->hasTable($config->table), 'the command never touches the database');

            $migration = require $file;
            self::assertInstanceOf(Migration::class, $migration);
            $migration->up($connection->schema());
        } finally {
            $project->remove();
        }

        $tokens = TokenSet::from(new Answer(200, ['access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_in' => 60]), time());
        self::assertNotNull($tokens);
        $id = $connections->connect('owner-1', 'storage', 'acct-1', $tokens, time());
        $provider->refreshes = [new Answer(200, ['access_token' => 'access-2', 'expires_in' => 3600])];

        $output = new BufferedOutput();

        self::assertSame(0, $app->run(new StringInput('oauth:refresh'), $output));
        self::assertStringContainsString('Renewed 1.', $output->fetch());
        self::assertSame('access-2', $connections->accessToken($id, time() + 600)->reveal());
        self::assertSame(1, $app->run(new StringInput('oauth:refresh --interval=soon'), new BufferedOutput()));
        self::assertEqualsWithDelta(time(), $store->find($id)?->refreshedAt, 5);
    }

    #[Test]
    public function aFailedPassSaysWhatKindOfFailureAndNothingMore(): void
    {
        $config = new OAuth2ClientConfig();
        $connection = new DatabaseConnection(new SqliteConfig(database: ':memory:'));
        $provider = new FakeProvider();
        $refresher = new Refresher(new DatabaseConnectionStore($connection, $config), new Crypto(new CryptoConfig(key: Key::generate())), new FixedProviders(), $provider, $config, null);

        $app = new Application('oauth test', '0.1.0');
        $app->setAutoExit(false);
        $app->addCommands([new RefreshCommand($refresher, $config)]);
        $output = new BufferedOutput();

        self::assertSame(1, $app->run(new StringInput('oauth:refresh'), $output), 'the table was never installed');

        $shown = $output->fetch();

        self::assertStringContainsString('pass failed', $shown);
        self::assertStringNotContainsString('oauth_connections', $shown);
    }

    #[Test]
    public function theContainerBuildsTheServicesAndEachDefaultNamesTheContractItBinds(): void
    {
        $factory = new Psr17Factory();
        $http = new class implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new RuntimeException('no request is expected');
            }
        };
        $config = new OAuth2ClientConfig(redirect: 'https://app.test/oauth/{provider}/callback', providers: ['acme' => [
            'authorize' => 'https://provider.test/authorize',
            'token' => 'https://provider.test/token',
            'keys' => 'https://provider.test/keys',
            'issuer' => 'https://provider.test',
            'scopes' => ['openid'],
            'client_id' => 'the-client',
            'client_secret' => 'the-client-secret',
        ]]);

        $container = new ContainerBuilder()->scanAttributesIn(dirname(__DIR__, 2) . '/src')->addDefinitions([
            OAuth2ClientConfig::class => $config,
            ClientInterface::class => $http,
            RequestFactoryInterface::class => $factory,
            StreamFactoryInterface::class => $factory,
            ProviderRepositoryInterface::class => static fn(ContainerInterface $c): mixed => $c->get(ConfigProviderRepository::class),
            TransportInterface::class => static fn(ContainerInterface $c): mixed => $c->get(Psr18Transport::class),
            KeySourcesInterface::class => static fn(ContainerInterface $c): mixed => $c->get(RemoteKeySources::class),
        ])->build();

        foreach ([ConfigProviderRepository::class => ProviderRepositoryInterface::class, Psr18Transport::class => TransportInterface::class, RemoteKeySources::class => KeySourcesInterface::class, DatabaseConnectionStore::class => ConnectionStoreInterface::class] as $class => $contract) {
            $binds = new ReflectionClass($class)->getAttributes(Binds::class);

            self::assertCount(1, $binds, $class);
            self::assertSame([$contract], $binds[0]->getArguments());
        }

        self::assertInstanceOf(ConfigProviderRepository::class, $container->get(ProviderRepositoryInterface::class));
        self::assertInstanceOf(Psr18Transport::class, $container->get(TransportInterface::class));
        self::assertInstanceOf(RemoteKeySources::class, $container->get(KeySourcesInterface::class));
        self::assertInstanceOf(AuthorizationFlow::class, $container->get(AuthorizationFlow::class));

        $providers = $container->get(ProviderRepositoryInterface::class);
        $sources = $container->get(KeySourcesInterface::class);

        self::assertInstanceOf(ProviderRepositoryInterface::class, $providers);
        self::assertInstanceOf(KeySourcesInterface::class, $sources);

        $definition = $providers->find('acme');

        self::assertNotNull($definition);
        self::assertInstanceOf(RemoteKeySet::class, $sources->of($definition));
        self::assertSame($sources->of($definition), $sources->of($definition), 'one key set per address, so its keys are kept');
    }
}
