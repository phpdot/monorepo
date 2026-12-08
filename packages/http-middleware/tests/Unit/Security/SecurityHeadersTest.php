<?php

declare(strict_types=1);

/**
 * SecurityHeaders adds every header by default, lets each be changed or disabled, and never overwrites one already set.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Unit\Security;

use PHPdot\Container\Attribute\Scoped;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\HttpMiddleware\Exception\InvalidCspSourceException;
use PHPdot\HttpMiddleware\Security\Csp;
use PHPdot\HttpMiddleware\Security\CspNonce;
use PHPdot\HttpMiddleware\Security\Headers;
use PHPdot\HttpMiddleware\Security\Hsts;
use PHPdot\HttpMiddleware\Security\SecurityHeaders;
use PHPdot\HttpMiddleware\Tests\Support\ArrayContainer;
use PHPdot\HttpMiddleware\Tests\Support\HeaderedHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use ReflectionClass;

final class SecurityHeadersTest extends TestCase
{
    #[Test]
    public function everyHeaderIsOnByDefault(): void
    {
        $response = $this->ask(new SecurityHeaders(), ['Content-Type' => 'text/html; charset=utf-8']);

        self::assertSame('DENY', $response->getHeaderLine('X-Frame-Options'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('same-origin', $response->getHeaderLine('Referrer-Policy'));
        self::assertSame('same-origin', $response->getHeaderLine('Cross-Origin-Opener-Policy'));
        self::assertSame('same-origin', $response->getHeaderLine('Cross-Origin-Resource-Policy'));
        self::assertSame('camera=(), microphone=(), geolocation=(), payment=()', $response->getHeaderLine('Permissions-Policy'));
        self::assertSame('max-age=31536000', $response->getHeaderLine('Strict-Transport-Security'));
        self::assertSame(new Csp()->render('', null), $response->getHeaderLine('Content-Security-Policy'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function aHeaderTheResponseAlreadyCarriesIsNeverOverwritten(): void
    {
        $response = $this->ask(new SecurityHeaders(), [
            'Content-Type' => 'image/png',
            'Cross-Origin-Resource-Policy' => 'cross-origin',
            'Cache-Control' => 'public, max-age=86400',
            'Content-Security-Policy' => "default-src 'none'",
            'X-Frame-Options' => 'SAMEORIGIN',
        ]);

        self::assertSame(['cross-origin'], $response->getHeader('Cross-Origin-Resource-Policy'));
        self::assertSame(['public, max-age=86400'], $response->getHeader('Cache-Control'));
        self::assertSame(["default-src 'none'"], $response->getHeader('Content-Security-Policy'));
        self::assertSame(['SAMEORIGIN'], $response->getHeader('X-Frame-Options'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
    }

    #[Test]
    public function eachHeaderCanBeSwitchedOff(): void
    {
        $response = $this->ask(new SecurityHeaders(static fn(Headers $headers): Headers => $headers
            ->csp(false)
            ->hsts(false)
            ->frameOptions(false)
            ->contentTypeOptions(false)
            ->referrerPolicy(false)
            ->openerPolicy(false)
            ->resourcePolicy(false)
            ->permissionsPolicy(false)
            ->noStore(false)), ['Content-Type' => 'text/html']);

        self::assertSame(['Content-Type' => ['text/html']], $response->getHeaders());
    }

    #[Test]
    public function eachHeaderCanBeGivenAnotherValue(): void
    {
        $response = $this->ask(new SecurityHeaders(static fn(Headers $headers): Headers => $headers
            ->hsts(static fn(Hsts $hsts): Hsts => $hsts->maxAge(600)->includeSubDomains()->preload())
            ->frameOptions('SAMEORIGIN')
            ->referrerPolicy('strict-origin-when-cross-origin')
            ->openerPolicy('same-origin-allow-popups')
            ->resourcePolicy('same-site')
            ->permissionsPolicy('camera=(), usb=()')));

        self::assertSame('max-age=600; includeSubDomains; preload', $response->getHeaderLine('Strict-Transport-Security'));
        self::assertSame('SAMEORIGIN', $response->getHeaderLine('X-Frame-Options'));
        self::assertSame('strict-origin-when-cross-origin', $response->getHeaderLine('Referrer-Policy'));
        self::assertSame('same-origin-allow-popups', $response->getHeaderLine('Cross-Origin-Opener-Policy'));
        self::assertSame('same-site', $response->getHeaderLine('Cross-Origin-Resource-Policy'));
        self::assertSame('camera=(), usb=()', $response->getHeaderLine('Permissions-Policy'));
    }

    #[Test]
    public function thePolicyCarriesTheRequestsNonceAndItsOwnSocket(): void
    {
        $nonce = new CspNonce();
        $guard = new SecurityHeaders(
            static fn(Headers $headers): Headers => $headers->csp(static fn(Csp $csp): Csp => $csp->connect(Csp::SAME_HOST_WSS)->nonce()),
            new ArrayContainer([CspNonce::class => static fn(): CspNonce => $nonce]),
        );

        $policy = $this->ask($guard, host: 'mail.example.com')->getHeaderLine('Content-Security-Policy');

        self::assertStringContainsString("script-src 'self' 'nonce-{$nonce->value()}';", $policy);
        self::assertStringContainsString("connect-src 'self' wss://mail.example.com;", $policy);
    }

    #[Test]
    public function aHostThatIsNotAHostIsLeftOutOfThePolicy(): void
    {
        $guard = new SecurityHeaders(static fn(Headers $headers): Headers => $headers->csp(static fn(Csp $csp): Csp => $csp->connect(Csp::SAME_HOST_WSS)));

        $policy = $this->ask($guard, host: "evil.example; script-src 'unsafe-inline'")->getHeaderLine('Content-Security-Policy');

        self::assertStringContainsString("connect-src 'self';", $policy);
        self::assertStringNotContainsString('evil.example', $policy);
    }

    #[Test]
    public function aNonceWithoutAContainerIsRefusedWhenTheMiddlewareIsBuilt(): void
    {
        $this->expectException(InvalidCspSourceException::class);

        new SecurityHeaders(static fn(Headers $headers): Headers => $headers->csp(static fn(Csp $csp): Csp => $csp->nonce()));
    }

    /**
     * @return array<string, array{int, array<string, string>, bool}>
     */
    public static function responses(): array
    {
        return [
            'a page' => [200, ['Content-Type' => 'text/html; charset=utf-8'], true],
            'json' => [200, ['Content-Type' => 'application/json'], true],
            'problem json' => [422, ['Content-Type' => 'application/problem+json'], true],
            'a redirect' => [302, ['Content-Type' => 'text/plain'], true],
            'no type at all' => [200, [], true],
            'an image' => [200, ['Content-Type' => 'image/png'], false],
            'a stylesheet' => [200, ['Content-Type' => 'text/css'], false],
            'a plain text error' => [404, ['Content-Type' => 'text/plain'], false],
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    #[Test]
    #[DataProvider('responses')]
    public function pagesJsonAndRedirectsAreNotStoredAndFilesAreLeftAlone(int $status, array $headers, bool $stored): void
    {
        $response = $this->ask(new SecurityHeaders(), $headers, $status);

        self::assertSame($stored ? 'no-store' : '', $response->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function theNonceIsMadeOnceAndIsUrlSafe(): void
    {
        $nonce = new CspNonce();

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{24}$/', $nonce->value());
        self::assertSame($nonce->value(), $nonce->value());
        self::assertNotSame($nonce->value(), new CspNonce()->value());
    }

    #[Test]
    public function theNonceIsPerRequestAndInheritedByChildCoroutines(): void
    {
        $attributes = new ReflectionClass(CspNonce::class)->getAttributes(Scoped::class);

        self::assertTrue(($attributes[0] ?? null)?->newInstance()->inherit);
    }

    /**
     * @param array<string, string> $headers
     */
    private function ask(SecurityHeaders $guard, array $headers = [], int $status = 200, string $host = ''): ResponseInterface
    {
        $request = new ServerRequest('GET', '/');

        return $guard->process(
            $host === '' ? $request : $request->withUri($request->getUri()->withHost($host)),
            new HeaderedHandler(new ResponseFactory(), $status, $headers),
        );
    }
}
