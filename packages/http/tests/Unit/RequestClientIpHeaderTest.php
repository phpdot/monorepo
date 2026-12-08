<?php

declare(strict_types=1);

/**
 * Request::ip() reads a configured single-value client header, only when a trusted proxy sent the request.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Http\Tests\Unit;

use PHPdot\Http\Config\HttpConfig;
use PHPdot\Http\Message\Request;
use PHPdot\Http\Message\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RequestClientIpHeaderTest extends TestCase
{
    private const string PROXY = '173.245.48.7';
    private const array PROXIES = ['173.245.48.0/20', '2400:cb00::/32'];

    #[Test]
    public function theHeaderIsHonouredWhenATrustedProxySentTheRequest(): void
    {
        self::assertSame('203.0.113.50', $this->ip(self::PROXY, ['CF-Connecting-IP' => '203.0.113.50']));
    }

    #[Test]
    public function theHeaderIsIgnoredWhenThePeerIsNotATrustedProxy(): void
    {
        self::assertSame('198.51.100.9', $this->ip('198.51.100.9', ['CF-Connecting-IP' => '203.0.113.50']));
    }

    #[Test]
    public function theHeaderIsIgnoredWhenNoProxyIsTrusted(): void
    {
        $config = new HttpConfig(clientIpHeader: 'CF-Connecting-IP');

        self::assertSame(self::PROXY, $this->ip(self::PROXY, ['CF-Connecting-IP' => '203.0.113.50'], $config));
    }

    #[Test]
    public function withoutAConfiguredHeaderNothingChanges(): void
    {
        $config = new HttpConfig(trustedProxies: self::PROXIES, trustedHeaders: Request::HEADER_X_FORWARDED_FOR);
        $headers = ['CF-Connecting-IP' => '203.0.113.50', 'X-Forwarded-For' => '192.0.2.1, 10.0.0.1'];

        self::assertNull($config->clientIpHeader);
        self::assertSame('192.0.2.1', $this->ip(self::PROXY, $headers, $config));
        self::assertSame(self::PROXY, $this->ip(self::PROXY, ['CF-Connecting-IP' => '203.0.113.50'], new HttpConfig(trustedProxies: self::PROXIES)));
    }

    #[Test]
    public function theConfiguredHeaderWinsOverTheForwardedHeaders(): void
    {
        $config = new HttpConfig(
            trustedProxies: self::PROXIES,
            trustedHeaders: Request::HEADER_X_FORWARDED_ALL | Request::HEADER_FORWARDED,
            clientIpHeader: 'CF-Connecting-IP',
        );
        $headers = ['CF-Connecting-IP' => '203.0.113.50', 'X-Forwarded-For' => '192.0.2.1', 'Forwarded' => 'for=192.0.2.2'];

        self::assertSame('203.0.113.50', $this->ip(self::PROXY, $headers, $config));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableValues(): array
    {
        return [
            'empty' => [''],
            'spaces' => ['   '],
            'not an address' => ['not-an-ip'],
            'a list' => ['203.0.113.50, 198.51.100.1'],
            'an address with a port' => ['203.0.113.50:443'],
            'markup' => ['<script>'],
        ];
    }

    #[Test]
    #[DataProvider('unusableValues')]
    public function aValueThatIsNotOneAddressFallsBackToThePeer(string $value): void
    {
        self::assertSame(self::PROXY, $this->ip(self::PROXY, ['CF-Connecting-IP' => $value]));
    }

    #[Test]
    public function aMissingHeaderFallsBackToTheForwardedHeaders(): void
    {
        $config = new HttpConfig(
            trustedProxies: self::PROXIES,
            trustedHeaders: Request::HEADER_X_FORWARDED_FOR,
            clientIpHeader: 'CF-Connecting-IP',
        );

        self::assertSame('192.0.2.1', $this->ip(self::PROXY, ['X-Forwarded-For' => '192.0.2.1'], $config));
    }

    #[Test]
    public function theValueIsTrimmed(): void
    {
        self::assertSame('203.0.113.50', $this->ip(self::PROXY, ['True-Client-IP' => '  203.0.113.50 '], $this->config('True-Client-IP')));
    }

    #[Test]
    public function anIpv6AddressIsHonouredFromAnIpv6Proxy(): void
    {
        self::assertSame('2001:db8::1', $this->ip('2400:cb00::5', ['CF-Connecting-IP' => '2001:db8::1']));
    }

    #[Test]
    public function theHeaderNameIsMatchedWhateverItsCase(): void
    {
        self::assertSame('203.0.113.50', $this->ip(self::PROXY, ['x-real-ip' => '203.0.113.50'], $this->config('X-Real-IP')));
    }

    /**
     * @param array<string, string> $headers
     */
    private function ip(string $peer, array $headers, HttpConfig|null $config = null): string
    {
        $inner = new ServerRequest('GET', '/', [], null, '1.1', ['REMOTE_ADDR' => $peer]);

        foreach ($headers as $name => $value) {
            $inner = $inner->withHeader($name, $value);
        }

        return new Request($inner, $config ?? $this->config('CF-Connecting-IP'))->ip();
    }

    private function config(string $header): HttpConfig
    {
        return new HttpConfig(trustedProxies: self::PROXIES, clientIpHeader: $header);
    }
}
