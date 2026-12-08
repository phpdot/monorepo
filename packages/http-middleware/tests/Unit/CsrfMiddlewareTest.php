<?php

declare(strict_types=1);

/**
 * CsrfMiddleware lets a request through only when it reads, or carries the session's token; otherwise it throws.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Unit;

use PHPdot\Container\Context\ArrayContextProvider;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\HttpMiddleware\CsrfMiddleware;
use PHPdot\HttpMiddleware\Exception\CsrfTokenMismatch;
use PHPdot\HttpMiddleware\Exception\HttpMiddlewareException;
use PHPdot\HttpMiddleware\Tests\Support\RecordingWriter;
use PHPdot\HttpMiddleware\Tests\Support\StatusHandler;
use PHPdot\Logs\CoreTracer;
use PHPdot\Logs\ScopeManager;
use PHPdot\Session\Session;
use PHPdot\Session\SessionId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

final class CsrfMiddlewareTest extends TestCase
{
    private Session $session;

    protected function setUp(): void
    {
        $this->session = new Session(SessionId::generate(), time(), time());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function reading(): array
    {
        return ['GET' => ['GET'], 'HEAD' => ['HEAD'], 'OPTIONS' => ['OPTIONS']];
    }

    #[Test]
    #[DataProvider('reading')]
    public function aReadingRequestPassesWithoutAToken(string $method): void
    {
        self::assertSame(200, $this->answer($this->request($method)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function writing(): array
    {
        return ['POST' => ['POST'], 'PUT' => ['PUT'], 'PATCH' => ['PATCH'], 'DELETE' => ['DELETE'], 'an unknown method' => ['PURGE']];
    }

    #[Test]
    #[DataProvider('writing')]
    public function everyOtherMethodIsRefusedWithoutTheToken(string $method): void
    {
        $this->expectException(CsrfTokenMismatch::class);

        $this->answer($this->request($method));
    }

    #[Test]
    #[DataProvider('writing')]
    public function everyOtherMethodPassesWithTheTokenInTheHeader(string $method): void
    {
        self::assertSame(200, $this->answer($this->request($method)->withHeader('X-CSRF-Token', $this->session->token())));
    }

    #[Test]
    public function theTokenIsAlsoReadFromTheBodyField(): void
    {
        self::assertSame(200, $this->answer($this->request('POST')->withParsedBody(['_token' => $this->session->token()])));
    }

    #[Test]
    public function theHeaderIsReadBeforeTheBodyField(): void
    {
        $request = $this->request('POST')
            ->withHeader('X-CSRF-Token', $this->session->token())
            ->withParsedBody(['_token' => 'wrong']);

        self::assertSame(200, $this->answer($request));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function wrongTokens(): array
    {
        return [
            'another token' => [str_repeat('a', 64)],
            'empty' => [''],
            'a list' => [['x']],
            'a number' => [42],
            'null' => [null],
        ];
    }

    #[Test]
    #[DataProvider('wrongTokens')]
    public function aTokenThatIsNotTheSessionsIsRefused(mixed $given): void
    {
        $this->session->token();

        $this->expectException(CsrfTokenMismatch::class);

        $this->answer($this->request('POST')->withParsedBody(['_token' => $given]));
    }

    #[Test]
    public function aRequestWithoutASessionIsRefusedEvenWithAToken(): void
    {
        $this->expectException(CsrfTokenMismatch::class);

        $this->answer(new ServerRequest('POST', '/save')->withHeader('X-CSRF-Token', str_repeat('a', 64)));
    }

    #[Test]
    public function aRefusalWithoutATokenMintsNoneSoAStrangerLeavesNoSessionToKeep(): void
    {
        try {
            $this->answer($this->request('POST'));
            self::fail('The request must be refused.');
        } catch (CsrfTokenMismatch) {
            self::assertTrue($this->session->isEmpty());
        }
    }

    #[Test]
    public function theRefusalIsAForbiddenWithItsOwnCode(): void
    {
        $refusal = new CsrfTokenMismatch();

        self::assertInstanceOf(HttpMiddlewareException::class, $refusal);
        self::assertSame(403, $refusal->getStatusCode());
        self::assertSame('csrf_token_mismatch', $refusal->getErrorCode());
    }

    #[Test]
    public function aRefusalIsLoggedWhenATracerIsGiven(): void
    {
        $writer = new RecordingWriter();
        $tracer = new CoreTracer(new ScopeManager(new ArrayContextProvider()), $writer);
        $request = $this->request('POST', '/account/email')->withHeader('Sec-Fetch-Site', 'cross-site');

        try {
            $this->answer($request, new CsrfMiddleware($tracer));
        } catch (CsrfTokenMismatch) {
        }

        $logs = $writer->logs();

        self::assertCount(1, $logs);
        self::assertSame('notice', $logs[0]['level']);
        self::assertSame('access.csrf_refused', $logs[0]['message']);
        self::assertSame(
            ['method' => 'POST', 'path' => '/account/email', 'fetch_site' => 'cross-site', 'had_session' => true],
            $logs[0]['context'],
        );
    }

    #[Test]
    public function theSessionIsReadFromTheConfiguredAttribute(): void
    {
        $request = new ServerRequest('POST', '/save')
            ->withAttribute('visit', $this->session)
            ->withHeader('X-CSRF-Token', $this->session->token());

        self::assertSame(200, $this->answer($request, new CsrfMiddleware(attribute: 'visit')));
    }

    private function request(string $method, string $path = '/save'): ServerRequest
    {
        return new ServerRequest($method, $path)->withAttribute('session', $this->session);
    }

    private function answer(ServerRequestInterface $request, CsrfMiddleware $guard = new CsrfMiddleware()): int
    {
        return $guard->process($request, new StatusHandler(new ResponseFactory(), 200))->getStatusCode();
    }
}
