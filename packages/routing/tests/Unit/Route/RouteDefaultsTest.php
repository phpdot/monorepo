<?php

declare(strict_types=1);

/**
 * A route parameter with a default is linked with it when the caller passes none.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\Tests\Unit\Route;

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\Response;
use PHPdot\Routing\Exception\RoutingException;
use PHPdot\Routing\Router;
use PHPdot\Routing\Tests\Stubs\StubContainer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class RouteDefaultsTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $this->router = new Router(new StubContainer(), new ResponseFactory());
    }

    #[Test]
    public function aFixedDefaultFillsAMissingParameter(): void
    {
        $this->router->get('/docs/{version}/{page}', static fn(): ResponseInterface => new Response())->name('docs')->default('version', 'v2');

        self::assertSame('/docs/v2/intro', $this->router->url('docs', ['page' => 'intro']));
    }

    #[Test]
    public function aGivenValueWinsOverTheDefault(): void
    {
        $this->router->get('/docs/{version}', static fn(): ResponseInterface => new Response())->name('docs')->default('version', 'v2');

        self::assertSame('/docs/v1', $this->router->url('docs', ['version' => 'v1']));
    }

    #[Test]
    public function aClosureDefaultSeesWhatTheCallerPassedAndIsAskedOnEachLink(): void
    {
        $asked = 0;
        $this->router->get('/i18n/{file}', static fn(): ResponseInterface => new Response())->name('words')
            ->default('file', static function (array $given) use (&$asked): string {
                $asked++;

                return ($given['lang'] ?? 'en') . '-abc.js';
            });

        self::assertSame('/i18n/ar-abc.js', $this->router->url('words', ['lang' => 'ar']));
        self::assertSame('/i18n/en-abc.js', $this->router->url('words'));
        self::assertSame(2, $asked);
    }

    #[Test]
    public function aDefaultIsEncodedLikeAnyValue(): void
    {
        $this->router->get('/files/{name}', static fn(): ResponseInterface => new Response())->name('file')->default('name', 'a b/c');

        self::assertSame('/files/a%20b%2Fc', $this->router->url('file'));
    }

    #[Test]
    public function withoutADefaultAMissingParameterIsStillAnError(): void
    {
        $this->router->get('/docs/{version}', static fn(): ResponseInterface => new Response())->name('docs');

        $this->expectException(RoutingException::class);

        $this->router->url('docs');
    }
}
