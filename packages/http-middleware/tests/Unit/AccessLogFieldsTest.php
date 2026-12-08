<?php

declare(strict_types=1);

/**
 * AccessLogMiddleware logs the host, the client address a resolver judged, and the signed-in user when told how.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Unit;

use PHPdot\Container\Context\ArrayContextProvider;
use PHPdot\Http\Config\HttpConfig;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\Request;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\HttpMiddleware\AccessLogMiddleware;
use PHPdot\HttpMiddleware\Tests\Support\RecordingWriter;
use PHPdot\HttpMiddleware\Tests\Support\StatusHandler;
use PHPdot\Logs\CoreTracer;
use PHPdot\Logs\ScopeManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

final class AccessLogFieldsTest extends TestCase
{
    private RecordingWriter $writer;

    private CoreTracer $tracer;

    protected function setUp(): void
    {
        $this->writer = new RecordingWriter();
        $this->tracer = new CoreTracer(new ScopeManager(new ArrayContextProvider()), $this->writer);
    }

    #[Test]
    public function theHostIsLogged(): void
    {
        self::assertSame('shop.example.com', $this->fields(new AccessLogMiddleware($this->tracer))['url.host']);
    }

    #[Test]
    public function withoutAResolverTheConnectedPeerIsTheClient(): void
    {
        self::assertSame('10.0.0.7', $this->fields(new AccessLogMiddleware($this->tracer))['client.address']);
    }

    #[Test]
    public function theResolverDecidesTheClientAddress(): void
    {
        $config = new HttpConfig(trustedProxies: ['10.0.0.0/8'], clientIpHeader: 'X-Client-Ip');
        $log = new AccessLogMiddleware(
            $this->tracer,
            clientIp: static fn(ServerRequestInterface $request): string => new Request($request, $config)->ip(),
        );

        self::assertSame('203.0.113.9', $this->fields($log)['client.address']);
    }

    #[Test]
    public function aResolverThatFindsNothingOrFailsLeavesThePeer(): void
    {
        $nothing = new AccessLogMiddleware($this->tracer, clientIp: static fn(): string|null => null);
        $failing = new AccessLogMiddleware($this->tracer, clientIp: static fn(): string => throw new RuntimeException('no scope'));

        self::assertSame('10.0.0.7', $this->fields($nothing)['client.address']);
        self::assertSame('10.0.0.7', $this->fields($failing)['client.address']);
    }

    #[Test]
    public function theSignedInUserIsLoggedWhenThereIsOne(): void
    {
        $log = new AccessLogMiddleware($this->tracer, user: static fn(): string => 'u_42');

        self::assertSame('u_42', $this->fields($log)['user.id']);
    }

    #[Test]
    public function noUserFieldWithoutAUserOrWhenAskingFails(): void
    {
        $anonymous = new AccessLogMiddleware($this->tracer, user: static fn(): string|null => null);
        $failing = new AccessLogMiddleware($this->tracer, user: static fn(): string => throw new RuntimeException('no identity'));

        self::assertArrayNotHasKey('user.id', $this->fields(new AccessLogMiddleware($this->tracer)));
        self::assertArrayNotHasKey('user.id', $this->fields($anonymous));
        self::assertArrayNotHasKey('user.id', $this->fields($failing));
    }

    #[Test]
    public function theSameFieldsAreStampedOnTheRootSpan(): void
    {
        $span = $this->tracer->span('GET /orders', 'server');
        $this->fields(new AccessLogMiddleware($this->tracer, user: static fn(): string => 'u_42'));
        $span->end();

        $spans = array_values(array_filter($this->writer->records, static fn(array $record): bool => ($record['type'] ?? null) === 'span'));
        $attributes = $spans[0]['attributes'] ?? null;

        self::assertIsArray($attributes);
        self::assertSame('u_42', $attributes['user.id']);
        self::assertSame('shop.example.com', $attributes['url.host']);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function fields(AccessLogMiddleware $log): array
    {
        $before = count($this->writer->logs());
        $request = new ServerRequest('GET', 'https://shop.example.com/orders', ['X-Client-Ip' => '203.0.113.9'], null, '1.1', ['REMOTE_ADDR' => '10.0.0.7']);

        $log->process($request, new StatusHandler(new ResponseFactory(), 200));

        $context = $this->writer->logs()[$before]['context'] ?? null;
        self::assertIsArray($context);

        return $context;
    }
}
