<?php

declare(strict_types=1);

/**
 * What the middleware answers when the application throws.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\ErrorHandler\Tests\Unit\Middleware;

use PHPdot\ErrorHandler\ExceptionHandler;
use PHPdot\ErrorHandler\Middleware\ErrorHandlerMiddleware;
use PHPdot\ErrorHandler\Renderer\HtmlDevRenderer;
use PHPdot\ErrorHandler\Renderer\HtmlProdRenderer;
use PHPdot\ErrorHandler\Renderer\JsonRenderer;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Throwable;

final class ErrorHandlerMiddlewareTest extends TestCase
{
    #[Test]
    public function theStatusComesFromTheException(): void
    {
        $response = $this->thrown(new class ('slow down') extends RuntimeException {
            public function getStatusCode(): int
            {
                return 429;
            }
        });

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('application/problem+json; charset=UTF-8', $response->getHeaderLine('Content-Type'));
    }

    #[Test]
    public function theExceptionsHeadersAreSentWithTheAnswer(): void
    {
        $response = $this->thrown(new class ('slow down') extends RuntimeException {
            public function getStatusCode(): int
            {
                return 429;
            }

            /**
             * @return array<string, string>
             */
            public function getHeaders(): array
            {
                return ['Retry-After' => '37'];
            }
        });

        self::assertSame('37', $response->getHeaderLine('Retry-After'));
    }

    #[Test]
    public function anExceptionNeverChangesTheContentTypeNorSendsAMalformedHeader(): void
    {
        $response = $this->thrown(new class ('slow down') extends RuntimeException {
            /**
             * @return array<int|string, mixed>
             */
            public function getHeaders(): array
            {
                return [
                    'Content-Type' => 'text/plain',
                    'content-length' => '3',
                    'X-Split' => "a\r\nSet-Cookie: stolen=1",
                    "X-Bad\r\nName" => 'a',
                    'X Space' => 'a',
                    '' => 'a',
                    7 => 'a',
                    'X-Number' => 12,
                    'X-List' => ['a'],
                    'X-Kept' => 'kept',
                ];
            }
        });

        self::assertSame('application/problem+json; charset=UTF-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('kept', $response->getHeaderLine('X-Kept'));
        self::assertSame('12', $response->getHeaderLine('X-Number'));

        foreach (['Content-Length', 'X-Split', 'Set-Cookie', 'X-List', 'X Space'] as $absent) {
            self::assertFalse($response->hasHeader($absent), $absent);
        }
    }

    #[Test]
    public function aHeadersMethodThatAnswersSomethingElseOrThrowsIsIgnored(): void
    {
        $notAList = $this->thrown(new class ('broke') extends RuntimeException {
            public function getHeaders(): string
            {
                return 'Retry-After: 3';
            }
        });
        $throwing = $this->thrown(new class ('broke') extends RuntimeException {
            /**
             * @return array<string, string>
             */
            public function getHeaders(): array
            {
                throw new RuntimeException('no headers');
            }
        });

        self::assertSame(500, $notAList->getStatusCode());
        self::assertFalse($notAList->hasHeader('Retry-After'));
        self::assertSame(500, $throwing->getStatusCode());
    }

    private function thrown(Throwable $failure): ResponseInterface
    {
        $middleware = new ErrorHandlerMiddleware(
            new ExceptionHandler('production', new HtmlDevRenderer(), new HtmlProdRenderer(), new JsonRenderer()),
            new ResponseFactory(),
            new ResponseFactory(),
        );

        return $middleware->process(
            new ServerRequest('GET', '/oauth/start', ['Accept' => 'application/json']),
            new class ($failure) implements RequestHandlerInterface {
                public function __construct(private readonly Throwable $failure) {}

                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    throw $this->failure;
                }
            },
        );
    }
}
