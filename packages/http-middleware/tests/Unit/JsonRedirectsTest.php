<?php

declare(strict_types=1);

/**
 * JsonRedirects turns a redirect into a JSON answer for a caller that asked for JSON, keeping its cookies.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Unit;

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\HttpMiddleware\JsonRedirects;
use PHPdot\HttpMiddleware\Tests\Support\CallbackHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class JsonRedirectsTest extends TestCase
{
    #[Test]
    public function aRedirectBecomesJsonAndKeepsItsCookies(): void
    {
        $asked = $this->ask('application/json', 303, ['Location' => '/welcome']);

        self::assertSame(200, $asked->getStatusCode());
        self::assertSame('application/json', $asked->getHeaderLine('Content-Type'));
        self::assertSame(['redirect' => '/welcome'], json_decode((string) $asked->getBody(), true));
        self::assertSame(['__Host-remember=kept; Path=/; Secure', 'session=abc; Path=/'], $asked->getHeader('Set-Cookie'));
        self::assertFalse($asked->hasHeader('Location'));
        self::assertSame('no-store', $asked->getHeaderLine('Cache-Control'));
        self::assertSame('Accept', $asked->getHeaderLine('Vary'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notAskingForJson(): array
    {
        return ['a page' => ['text/html'], 'nothing' => [''], 'anything' => ['*/*']];
    }

    #[Test]
    #[DataProvider('notAskingForJson')]
    public function aCallerThatDidNotAskForJsonIsRedirectedAsUsual(string $accept): void
    {
        $plain = $this->ask($accept, 303, ['Location' => '/welcome']);

        self::assertSame([303, '/welcome'], [$plain->getStatusCode(), $plain->getHeaderLine('Location')]);
        self::assertSame('Accept', $plain->getHeaderLine('Vary'));
    }

    #[Test]
    public function aScriptAskingForAPageStillFollowsTheRedirect(): void
    {
        $request = new ServerRequest('GET', '/account', ['Accept' => 'text/html', 'X-Requested-With' => 'XMLHttpRequest']);
        $answer = $this->middleware()->process($request, $this->answering(302, ['Location' => '/login']));

        self::assertSame(302, $answer->getStatusCode());
    }

    #[Test]
    public function jsonAmongOtherAcceptedTypesCounts(): void
    {
        self::assertSame(200, $this->ask('application/json, text/plain, */*', 302, ['Location' => '/login'])->getStatusCode());
        self::assertSame(200, $this->ask('Application/JSON', 302, ['Location' => '/login'])->getStatusCode());
    }

    /**
     * @return array<string, array{int, array<string, string>}>
     */
    public static function notRedirects(): array
    {
        return [
            'a page' => [200, []],
            'not modified' => [304, []],
            'a 3xx without a location' => [300, []],
            'an error naming a location' => [401, ['Location' => '/login']],
            'created, with a location' => [201, ['Location' => '/orders/7']],
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    #[Test]
    #[DataProvider('notRedirects')]
    public function whatIsNotARedirectIsLeftAlone(int $status, array $headers): void
    {
        $answer = $this->ask('application/json', $status, $headers);

        self::assertSame($status, $answer->getStatusCode());
        self::assertSame('', (string) $answer->getBody());
    }

    #[Test]
    public function theAddressIsEncodedSoItCannotLeaveItsString(): void
    {
        $answer = $this->ask('application/json', 302, ['Location' => '/search?q="</script>&next=/a/b']);

        self::assertSame(['redirect' => '/search?q="</script>&next=/a/b'], json_decode((string) $answer->getBody(), true));
        self::assertStringNotContainsString('</script>', (string) $answer->getBody());
    }

    #[Test]
    public function itTellsWhetherARequestAsksForJson(): void
    {
        self::assertTrue(JsonRedirects::wantsJson(new ServerRequest('GET', '/', ['Accept' => 'application/json'])));
        self::assertFalse(JsonRedirects::wantsJson(new ServerRequest('GET', '/', ['Accept' => 'text/html'])));
        self::assertFalse(JsonRedirects::wantsJson(new ServerRequest('GET', '/')));
    }

    /**
     * @param array<string, string> $headers
     */
    private function ask(string $accept, int $status, array $headers): ResponseInterface
    {
        $request = new ServerRequest('POST', '/sign-in', $accept === '' ? [] : ['Accept' => $accept]);

        return $this->middleware()->process($request, $this->answering($status, $headers));
    }

    private function middleware(): JsonRedirects
    {
        return new JsonRedirects(new ResponseFactory(), new ResponseFactory());
    }

    /**
     * @param array<string, string> $headers
     */
    private function answering(int $status, array $headers): CallbackHandler
    {
        return new CallbackHandler(static function () use ($status, $headers): ResponseInterface {
            $response = new ResponseFactory()->createResponse($status)
                ->withAddedHeader('Set-Cookie', '__Host-remember=kept; Path=/; Secure')
                ->withAddedHeader('Set-Cookie', 'session=abc; Path=/');

            foreach ($headers as $name => $value) {
                $response = $response->withHeader($name, $value);
            }

            return $response;
        });
    }
}
