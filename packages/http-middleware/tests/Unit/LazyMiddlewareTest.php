<?php

declare(strict_types=1);

/**
 * LazyMiddleware contract: the container is asked inside each request, and only a PSR-15 middleware is accepted.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Unit;

use Closure;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\HttpMiddleware\Exception\HttpMiddlewareException;
use PHPdot\HttpMiddleware\Exception\InvalidMiddlewareException;
use PHPdot\HttpMiddleware\LazyMiddleware;
use PHPdot\HttpMiddleware\Pipeline;
use PHPdot\HttpMiddleware\Tests\Support\ArrayContainer;
use PHPdot\HttpMiddleware\Tests\Support\SpyHandler;
use PHPdot\HttpMiddleware\Tests\Support\TaggingMiddleware;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use stdClass;

final class LazyMiddlewareTest extends TestCase
{
    private ResponseFactory $psr17;

    protected function setUp(): void
    {
        $this->psr17 = new ResponseFactory();
    }

    #[Test]
    public function constructionDoesNotTouchTheContainer(): void
    {
        $container = $this->containerOf(static fn(): TaggingMiddleware => new TaggingMiddleware('a'));

        $lazy = new LazyMiddleware($container, TaggingMiddleware::class);

        self::assertSame(0, $container->resolutions);

        $lazy->process($this->request(), new SpyHandler($this->psr17));

        self::assertSame(1, $container->resolutions);
    }

    #[Test]
    public function resolvesTheMiddlewareWhenTheRequestArrives(): void
    {
        $container = $this->containerOf(static fn(): TaggingMiddleware => new TaggingMiddleware('a'));
        $lazy = new LazyMiddleware($container, TaggingMiddleware::class);

        $response = $lazy->process($this->request(), new SpyHandler($this->psr17));

        self::assertSame(1, $container->resolutions);
        self::assertSame('a', $response->getHeaderLine('X-Tag'));
    }

    #[Test]
    public function asksTheContainerAgainOnEveryRequest(): void
    {
        $container = $this->containerOf(static fn(): TaggingMiddleware => new TaggingMiddleware('a'));
        $lazy = new LazyMiddleware($container, TaggingMiddleware::class);

        $lazy->process($this->request(), new SpyHandler($this->psr17));
        $lazy->process($this->request(), new SpyHandler($this->psr17));

        self::assertSame(2, $container->resolutions);
    }

    #[Test]
    public function eachRequestIsServedByTheInstanceTheContainerHandsOutForIt(): void
    {
        $first = new TaggingMiddleware('first');
        $second = new TaggingMiddleware('second');
        $queue = [$first, $second];
        $container = $this->containerOf(static function () use (&$queue): TaggingMiddleware {
            return array_shift($queue) ?? new TaggingMiddleware('extra');
        });
        $lazy = new LazyMiddleware($container, TaggingMiddleware::class);

        $one = $lazy->process($this->request(), new SpyHandler($this->psr17));
        $two = $lazy->process($this->request(), new SpyHandler($this->psr17));

        self::assertSame('first', $one->getHeaderLine('X-Tag'));
        self::assertSame('second', $two->getHeaderLine('X-Tag'));
        self::assertSame(1, $first->served);
        self::assertSame(1, $second->served);
    }

    #[Test]
    public function handsTheSameRequestAndHandlerToTheResolvedMiddleware(): void
    {
        $container = $this->containerOf(static fn(): TaggingMiddleware => new TaggingMiddleware('a'));
        $lazy = new LazyMiddleware($container, TaggingMiddleware::class);
        $request = $this->request();
        $spy = new SpyHandler($this->psr17);

        $response = $lazy->process($request, $spy);

        self::assertSame($request, $spy->received);
        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function refusesAnythingThatIsNotAMiddleware(): void
    {
        $container = $this->containerOf(static fn(): stdClass => new stdClass());
        $lazy = new LazyMiddleware($container, TaggingMiddleware::class);
        $spy = new SpyHandler($this->psr17);

        try {
            $lazy->process($this->request(), $spy);
            self::fail('A non-middleware resolution must throw.');
        } catch (InvalidMiddlewareException $error) {
            self::assertSame(
                "The container resolved '" . TaggingMiddleware::class . "' to something else.",
                $error->getMessage(),
            );
        }

        self::assertNull($spy->received);
    }

    #[Test]
    public function theRefusalBelongsToThePackageHierarchyAndIsARuntimeException(): void
    {
        $error = InvalidMiddlewareException::resolvedFrom('x');

        self::assertInstanceOf(HttpMiddlewareException::class, $error);
        self::assertInstanceOf(RuntimeException::class, $error);
    }

    #[Test]
    public function worksAsAPipelineEntry(): void
    {
        $container = $this->containerOf(static fn(): TaggingMiddleware => new TaggingMiddleware('piped'));
        $pipeline = new Pipeline(
            [new LazyMiddleware($container, TaggingMiddleware::class)],
            new SpyHandler($this->psr17),
        );

        self::assertSame(0, $container->resolutions);

        $first = $pipeline->handle($this->request());
        $second = $pipeline->handle($this->request());

        self::assertSame('piped', $first->getHeaderLine('X-Tag'));
        self::assertSame('piped', $second->getHeaderLine('X-Tag'));
        self::assertSame(2, $container->resolutions);
    }

    /**
     * @param Closure(): mixed $factory
     */
    private function containerOf(Closure $factory): ArrayContainer
    {
        return new ArrayContainer([TaggingMiddleware::class => $factory]);
    }

    private function request(): ServerRequestInterface
    {
        return $this->psr17->createServerRequest('GET', 'https://example.test/');
    }
}
