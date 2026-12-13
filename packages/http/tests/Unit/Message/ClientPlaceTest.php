<?php

declare(strict_types=1);

/**
 * Where the client is, as a trusted proxy names it, and only then.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Http\Tests\Unit\Message;

use Nyholm\Psr7\ServerRequest;
use PHPdot\Http\Config\HttpConfig;
use PHPdot\Http\Message\Request;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ClientPlaceTest extends TestCase
{
    private const array CLOUDFLARE = ['trustedProxies' => ['203.0.113.0/24'], 'cityHeader' => 'CF-IPCity', 'countryHeader' => 'CF-IPCountry'];

    #[Test]
    public function aTrustedProxyNamesTheCityAndTheCountry(): void
    {
        $request = self::from('203.0.113.9', ['CF-IPCity' => '  Amman ', 'CF-IPCountry' => 'jo'], new HttpConfig(...self::CLOUDFLARE));

        self::assertSame(['Amman', 'JO'], [$request->city(), $request->country()]);
    }

    #[Test]
    public function anyoneElseSendingTheHeadersIsNotBelieved(): void
    {
        $headers = ['CF-IPCity' => 'Amman', 'CF-IPCountry' => 'JO'];

        foreach ([
            'a peer that is not a trusted proxy' => self::from('198.51.100.7', $headers, new HttpConfig(...self::CLOUDFLARE)),
            'no proxy trusted' => self::from('203.0.113.9', $headers, new HttpConfig(cityHeader: 'CF-IPCity', countryHeader: 'CF-IPCountry')),
            'no header configured' => self::from('203.0.113.9', $headers, new HttpConfig(trustedProxies: ['203.0.113.0/24'])),
        ] as $case => $request) {
            self::assertSame([null, null], [$request->city(), $request->country()], $case);
        }
    }

    #[Test]
    public function aPlaceTheProxyCannotTellIsNone(): void
    {
        $config = new HttpConfig(...self::CLOUDFLARE);

        foreach (['XX', 'T1', 'JOR', '', 'j0'] as $country) {
            self::assertNull(self::from('203.0.113.9', ['CF-IPCountry' => $country], $config)->country(), $country);
        }

        self::assertNull(self::from('203.0.113.9', ['CF-IPCity' => '   '], $config)->city());
        self::assertSame(100, mb_strlen((string) self::from('203.0.113.9', ['CF-IPCity' => str_repeat('é', 300)], $config)->city()));
        self::assertSame("Am?an", self::from('203.0.113.9', ['CF-IPCity' => "Am\xFFan"], $config)->city(), 'a broken byte is never passed on');
        self::assertSame('Amman', self::from('203.0.113.9', ['CF-IPCity' => "\u{202E}Am\tman\u{200B}"], $config)->city(), 'no control or direction mark is passed on');
    }

    /**
     * @param array<string, string> $headers
     */
    private static function from(string $peer, array $headers, HttpConfig $config): Request
    {
        return new Request(new ServerRequest('GET', 'https://app.test/', $headers, null, '1.1', ['REMOTE_ADDR' => $peer]), $config);
    }
}
