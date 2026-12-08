<?php

declare(strict_types=1);

/**
 * Whether the peer that connected is one of the configured proxies.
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

final class TrustedProxyTest extends TestCase
{
    #[Test]
    public function aCallerCanAskWhetherTheRequestCameThroughATrustedProxy(): void
    {
        $config = new HttpConfig(trustedProxies: ['203.0.113.0/24', '2001:db8::/32']);
        $from = static fn(string $peer, HttpConfig $config): bool => new Request(new ServerRequest('GET', 'https://app.test/', ['X-Forwarded-For' => '198.51.100.7'], null, '1.1', ['REMOTE_ADDR' => $peer]), $config)->isTrustedProxy();

        self::assertTrue($from('203.0.113.9', $config));
        self::assertTrue($from('2001:db8::1', $config));
        self::assertFalse($from('198.51.100.7', $config), 'a header that names a trusted address does not make the peer trusted');
        self::assertFalse($from('', $config));
        self::assertFalse($from('203.0.113.9', new HttpConfig()), 'no proxy is trusted until one is configured');
    }
}
