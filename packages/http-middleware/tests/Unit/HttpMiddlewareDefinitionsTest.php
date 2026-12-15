<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Unit;

use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Container\Context\ArrayContextProvider;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Routing\CurrentRouteNameInterface;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\HttpMiddleware\AccessLogMiddleware;
use PHPdot\HttpMiddleware\Exception\InvalidCspSourceException;
use PHPdot\HttpMiddleware\HttpMiddlewareDefinitions;
use PHPdot\HttpMiddleware\Security\SecurityHeaders;
use PHPdot\HttpMiddleware\Tests\Support\CallbackHandler;
use PHPdot\HttpMiddleware\Tests\Support\RecordingWriter;
use PHPdot\Logs\CoreTracer;
use PHPdot\Logs\ScopeManager;
use PHPdot\Package\PackageManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;

final class HttpMiddlewareDefinitionsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdot_http_middleware_definitions_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        if (is_file($this->dir . '/http-middleware.php')) {
            unlink($this->dir . '/http-middleware.php');
        }

        rmdir($this->dir);
    }

    #[Test]
    public function theAccessLineNamesTheRouteTheRouterAnswers(): void
    {
        $writer = new RecordingWriter();
        $route = new class implements CurrentRouteNameInterface {
            public function name(): string
            {
                return 'shop:orders.view';
            }
        };

        $this->logged($this->container([], $writer, [CurrentRouteNameInterface::class => $route]));
        $context = $writer->logs()[0]['context'] ?? null;

        self::assertIsArray($context);
        self::assertSame(['shop:orders.view', 'shop'], [$context['route'] ?? null, $context['app'] ?? null]);
    }

    #[Test]
    public function withoutARouterTheAccessLineNamesNoRoute(): void
    {
        $writer = new RecordingWriter();

        $this->logged($this->container(['accessLogChannel' => 'web'], $writer, []));
        $line = $writer->logs()[0];

        self::assertSame('web', $line['channel'] ?? null);
        self::assertIsArray($line['context']);
        self::assertArrayNotHasKey('route', $line['context']);
    }

    #[Test]
    public function theHeadersKeepToHttpsUnlessTheConfigTurnsItOff(): void
    {
        self::assertNotSame('', $this->secured([])->getHeaderLine('Strict-Transport-Security'));
        self::assertSame('', $this->secured(['hsts' => false])->getHeaderLine('Strict-Transport-Security'));
    }

    #[Test]
    public function theNonceIsInThePolicyOnlyWhenTheConfigAsksForIt(): void
    {
        self::assertStringNotContainsString("'nonce-", $this->secured([])->getHeaderLine('Content-Security-Policy'));
        self::assertStringContainsString("'nonce-", $this->secured(['cspNonce' => true])->getHeaderLine('Content-Security-Policy'));
    }

    #[Test]
    public function formsMayPostToTheSourcesTheConfigNamesBesidesThisSite(): void
    {
        $policy = $this->secured(['cspForms' => ['https://accounts.example', 'https://login.example'], 'cspNonce' => true])->getHeaderLine('Content-Security-Policy');

        self::assertStringContainsString("form-action 'self' https://accounts.example https://login.example;", $policy);
        self::assertStringContainsString("'nonce-", $policy);
        self::assertStringContainsString("form-action 'self';", $this->secured([])->getHeaderLine('Content-Security-Policy'));
    }

    #[Test]
    public function aFormSourceThePolicyCannotCarryStopsTheBoot(): void
    {
        $this->expectException(InvalidCspSourceException::class);

        $this->container(['cspForms' => ['https://accounts.example; script-src *']], new RecordingWriter(), []);
    }

    private function logged(ContainerInterface $container): void
    {
        $access = $container->get(AccessLogMiddleware::class);
        self::assertInstanceOf(AccessLogMiddleware::class, $access);

        $access->process(new ResponseFactory()->createServerRequest('GET', '/orders/7'), new CallbackHandler(static fn(): ResponseInterface => new ResponseFactory()->createResponse(200)));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function secured(array $config): ResponseInterface
    {
        $headers = $this->container($config, new RecordingWriter(), [])->get(SecurityHeaders::class);
        self::assertInstanceOf(SecurityHeaders::class, $headers);

        return $headers->process(
            new ResponseFactory()->createServerRequest('GET', 'https://example.com/'),
            new CallbackHandler(static fn(): ResponseInterface => new ResponseFactory()->createResponse(200)),
        );
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $bound
     */
    private function container(array $config, RecordingWriter $writer, array $bound): ContainerInterface
    {
        file_put_contents($this->dir . '/http-middleware.php', '<?php return ' . var_export($config, true) . ';');

        return new ContainerBuilder()
            ->addDefinitions([
                ...HttpMiddlewareDefinitions::definitions(new Configuration($this->dir), new PackageManager($this->dir)->loadedManifest()),
                TracerInterface::class => new CoreTracer(new ScopeManager(new ArrayContextProvider()), $writer),
                ...$bound,
            ])
            ->build();
    }
}
