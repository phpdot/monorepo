<?php

declare(strict_types=1);

/**
 * TraceparentMiddleware opens the request's root span, continuing the caller's trace when one was sent,
 * and names that span on the response.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Unit;

use PHPdot\Container\Context\ArrayContextProvider;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\HttpMiddleware\Tests\Support\CallbackHandler;
use PHPdot\HttpMiddleware\Tests\Support\RecordingWriter;
use PHPdot\HttpMiddleware\TraceparentMiddleware;
use PHPdot\Logs\CoreTracer;
use PHPdot\Logs\ScopeManager;
use PHPdot\Logs\TraceKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

final class TraceparentMiddlewareTest extends TestCase
{
    private const string CALLER = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    private RecordingWriter $writer;

    private ScopeManager $scope;

    private CoreTracer $tracer;

    private TraceparentMiddleware $middleware;

    protected function setUp(): void
    {
        $this->writer = new RecordingWriter();
        $this->scope = new ScopeManager(new ArrayContextProvider());
        $this->tracer = new CoreTracer($this->scope, $this->writer);
        $this->middleware = new TraceparentMiddleware(new TraceKernel($this->scope, $this->writer), $this->tracer);
    }

    #[Test]
    public function withoutACallersTraceItStartsOneAndNamesItOnTheResponse(): void
    {
        $response = $this->ask(new ServerRequest('GET', '/orders'));
        $root = $this->rootSpan();
        self::assertIsString($root['trace_id']);
        self::assertIsString($root['span_id']);

        self::assertMatchesRegularExpression('/^00-[0-9a-f]{32}-[0-9a-f]{16}-0[01]$/', $response->getHeaderLine('traceparent'));
        self::assertStringContainsString("-{$root['trace_id']}-{$root['span_id']}-", $response->getHeaderLine('traceparent'));
        self::assertSame('GET /orders', $root['name']);
        self::assertSame('server', $root['kind']);
        self::assertNull($root['parent_span_id']);
    }

    #[Test]
    public function aCallersTraceIsContinuedUnderANewSpan(): void
    {
        $response = $this->ask(new ServerRequest('POST', '/orders')->withHeader('traceparent', self::CALLER));
        $root = $this->rootSpan();

        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $root['trace_id']);
        self::assertSame('00f067aa0ba902b7', $root['parent_span_id']);
        self::assertNotSame('00f067aa0ba902b7', $root['span_id']);
        self::assertIsString($root['span_id']);
        self::assertSame("00-4bf92f3577b34da6a3ce929d0e0e4736-{$root['span_id']}-01", $response->getHeaderLine('traceparent'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusable(): array
    {
        return [
            'not a traceparent' => ['hello'],
            'a short trace id' => ['00-4bf92f35-00f067aa0ba902b7-01'],
            'an all-zero trace id' => ['00-00000000000000000000000000000000-00f067aa0ba902b7-01'],
            'an all-zero span id' => ['00-4bf92f3577b34da6a3ce929d0e0e4736-0000000000000000-01'],
        ];
    }

    #[Test]
    #[DataProvider('unusable')]
    public function aTraceparentThatCannotBeReadStartsAFreshTrace(string $header): void
    {
        $response = $this->ask(new ServerRequest('GET', '/orders')->withHeader('traceparent', $header));
        $root = $this->rootSpan();

        self::assertNull($root['parent_span_id']);
        self::assertNotSame('4bf92f3577b34da6a3ce929d0e0e4736', $root['trace_id']);
        self::assertIsString($root['trace_id']);
        self::assertStringContainsString($root['trace_id'], $response->getHeaderLine('traceparent'));
    }

    #[Test]
    public function everythingInsideRunsInTheRequestsTrace(): void
    {
        $seen = null;

        $this->ask(new ServerRequest('GET', '/orders'), function () use (&$seen): ResponseInterface {
            $seen = $this->tracer->context()->traceId();
            $this->tracer->info('inside');

            return new ResponseFactory()->createResponse(200);
        });

        self::assertSame($this->rootSpan()['trace_id'], $seen);
        self::assertSame($seen, $this->writer->logs()[0]['trace_id']);
    }

    #[Test]
    public function aSpanLeftOpenInsideNeverBecomesTheOneTheResponseNames(): void
    {
        $response = $this->ask(new ServerRequest('GET', '/orders'), function (): ResponseInterface {
            $this->tracer->span('db.query', 'client');

            return new ResponseFactory()->createResponse(200);
        });

        $spanId = $this->rootSpan()['span_id'];
        self::assertIsString($spanId);
        self::assertStringContainsString("-{$spanId}-", $response->getHeaderLine('traceparent'));
    }

    #[Test]
    public function anErrorResponseCarriesItToo(): void
    {
        $response = $this->ask(new ServerRequest('GET', '/boom'), static fn(): ResponseInterface => new ResponseFactory()->createResponse(500));

        self::assertSame(500, $response->getStatusCode());
        $traceId = $this->rootSpan()['trace_id'];
        self::assertIsString($traceId);
        self::assertStringContainsString($traceId, $response->getHeaderLine('traceparent'));
    }

    #[Test]
    public function aFailureThatEscapesClosesTheSpanAsAnErrorAndIsRethrown(): void
    {
        try {
            $this->ask(new ServerRequest('GET', '/boom'), static fn(): ResponseInterface => throw new RuntimeException('broken'));
            self::fail('The failure must escape.');
        } catch (RuntimeException $failure) {
            self::assertSame('broken', $failure->getMessage());
        }

        self::assertSame('error', $this->rootSpan()['status']);
        self::assertNull($this->scope->current());
    }

    #[Test]
    public function theTraceEndsWithTheRequest(): void
    {
        $this->ask(new ServerRequest('GET', '/orders'));

        self::assertNull($this->scope->current());
        self::assertSame('ok', $this->rootSpan()['status']);
    }

    /**
     * @param (callable(ServerRequestInterface): ResponseInterface)|null $answer
     */
    private function ask(ServerRequestInterface $request, callable|null $answer = null): ResponseInterface
    {
        return $this->middleware->process(
            $request,
            new CallbackHandler(($answer ?? static fn(): ResponseInterface => new ResponseFactory()->createResponse(200))(...)),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function rootSpan(): array
    {
        $roots = array_values(array_filter(
            $this->writer->records,
            static fn(array $record): bool => ($record['type'] ?? null) === 'span' && ($record['kind'] ?? null) === 'server',
        ));

        self::assertCount(1, $roots);

        return $roots[0];
    }
}
