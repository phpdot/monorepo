<?php

declare(strict_types=1);

/**
 * Csp is strict until a directive is widened, and resolves the nonce and the same-host socket per request.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Unit\Security;

use PHPdot\HttpMiddleware\Exception\InvalidCspSourceException;
use PHPdot\HttpMiddleware\Security\Csp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CspTest extends TestCase
{
    private const string STRICT = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
        . "font-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    #[Test]
    public function untouchedItIsStrict(): void
    {
        self::assertSame(self::STRICT, new Csp()->render('example.com', null));
    }

    #[Test]
    public function eachMethodWidensItsOwnDirective(): void
    {
        $policy = new Csp()
            ->scripts('https://cdn.example')
            ->styles('https://fonts.example')
            ->images('blob:', 'https:')
            ->fonts('https://fonts.example')
            ->connect('https://api.example')
            ->media('blob:')
            ->frames('blob:')
            ->workers('blob:')
            ->forms('https://accounts.example', 'https://login.example')
            ->render('example.com', null);

        self::assertSame(
            "default-src 'self'; script-src 'self' https://cdn.example; style-src 'self' 'unsafe-inline' https://fonts.example; "
            . "img-src 'self' data: blob: https:; font-src 'self' data: https://fonts.example; connect-src 'self' https://api.example; "
            . "media-src 'self' blob:; frame-src 'self' blob:; worker-src 'self' blob:; object-src 'none'; base-uri 'none'; "
            . "form-action 'self' https://accounts.example https://login.example; frame-ancestors 'none'",
            $policy,
        );
    }

    #[Test]
    public function theNonceIsAddedToScriptsOnlyWhenAskedFor(): void
    {
        self::assertStringContainsString("script-src 'self' 'nonce-abc123';", new Csp()->nonce()->render('example.com', 'abc123'));
        self::assertStringNotContainsString('nonce', new Csp()->render('example.com', 'abc123'));
        self::assertStringNotContainsString('nonce', new Csp()->nonce()->render('example.com', null));
    }

    #[Test]
    public function theSameHostSocketFollowsTheRequest(): void
    {
        $policy = new Csp()->connect(Csp::SAME_HOST_WSS);

        self::assertStringContainsString("connect-src 'self' wss://mail.example.com:8443;", $policy->render('mail.example.com:8443', null));
        self::assertStringContainsString("connect-src 'self';", $policy->render('', null));
    }

    #[Test]
    public function aSourceGivenTwiceIsWrittenOnce(): void
    {
        self::assertStringContainsString("img-src 'self' data: blob:;", new Csp()->images('blob:', 'data:', 'blob:')->render('', null));
    }

    #[Test]
    public function aDirectiveCalledWithNothingStillAppearsWithThisSite(): void
    {
        self::assertStringContainsString("worker-src 'self';", new Csp()->workers()->render('', null));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function breakingSources(): array
    {
        return [
            'empty' => [''],
            'a second directive' => ["https://a.example; script-src 'unsafe-inline'"],
            'two sources in one' => ['https://a.example https://b.example'],
            'a comma' => ['https://a.example,https://b.example'],
            'a line break' => ["https://a.example\r\nX-Injected: 1"],
        ];
    }

    #[Test]
    #[DataProvider('breakingSources')]
    public function aSourceThatWouldLeaveItsDirectiveIsRefused(string $source): void
    {
        $this->expectException(InvalidCspSourceException::class);

        new Csp()->forms($source);
    }
}
