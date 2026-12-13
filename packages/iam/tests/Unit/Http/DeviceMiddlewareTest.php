<?php

declare(strict_types=1);

/**
 * Every browser gets a signed device cookie, and the request's device is believed only as far
 * as the request can vouch for it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\Http;

use Closure;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPdot\Crypto\Config\CryptoConfig;
use PHPdot\Crypto\Crypto;
use PHPdot\Crypto\Key;
use PHPdot\Http\Config\HttpConfig;
use PHPdot\Http\Message\Request;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\DeviceCookie;
use PHPdot\Iam\Devices\DeviceScope;
use PHPdot\Iam\Http\DeviceMiddleware;
use PHPdot\Iam\Identities\IdentityContext;
use PHPdot\Iam\Identities\Request\WebRequestDetails;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class DeviceMiddlewareTest extends TestCase
{
    private const string DEVICE = '01a1d13d-3514-4cba-b6d9-bacef2bba0b2';

    private const array PROXIES = ['203.0.113.0/24', '2001:db8::/32'];

    private DeviceScope $scope;

    private IdentityContext $context;

    private Crypto $signer;

    private IamConfig $config;

    private DeviceMiddleware $middleware;

    protected function setUp(): void
    {
        $this->scope = new DeviceScope();
        $this->context = new IdentityContext();
        $this->signer = new Crypto(new CryptoConfig(key: Key::generate()));
        $this->config = new IamConfig();
        $this->middleware = new DeviceMiddleware($this->scope, $this->context, $this->signer, $this->config, new HttpConfig(
            trustedProxies: self::PROXIES,
            trustedHeaders: Request::HEADER_X_FORWARDED_FOR,
            cityHeader: 'X-Visitor-City',
            countryHeader: 'X-Visitor-Country',
        ));
    }

    #[Test]
    public function aBrowserThatIsNotKnownIsGivenASignedDeviceCookie(): void
    {
        $response = $this->send(self::request('198.51.100.7'));
        $device = (string) $this->scope->current()?->id;

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $device);
        self::assertSame([DeviceCookie::header($this->signer, $this->config, $device)], $response->getHeader('Set-Cookie'));
        self::assertStringEndsWith('; Max-Age=34560000; Path=/; Secure; HttpOnly; SameSite=Lax', $response->getHeaderLine('Set-Cookie'));
    }

    #[Test]
    public function aBrowserThatPresentsItsCookieKeepsItsIdAndIsSentNothing(): void
    {
        $response = $this->send(self::request('198.51.100.7', cookie: DeviceCookie::value($this->signer, self::DEVICE)));

        self::assertSame(self::DEVICE, $this->scope->current()?->id);
        self::assertSame([], $response->getHeader('Set-Cookie'));
    }

    #[Test]
    public function onlyASignedValueNamesADevice(): void
    {
        $signed = DeviceCookie::value($this->signer, self::DEVICE);

        foreach ([
            'the bare id' => self::DEVICE,
            'another signature' => self::DEVICE . '.' . str_repeat('A', 43),
            'another id under this signature' => '11111111-1111-4111-8111-111111111111' . substr($signed, 36),
            'a value signed with another key' => DeviceCookie::value(new Crypto(new CryptoConfig(key: Key::generate())), self::DEVICE),
        ] as $what => $forged) {
            $response = $this->send(self::request('198.51.100.7', cookie: $forged));
            $given = (string) $this->scope->current()?->id;

            self::assertNotSame(self::DEVICE, $given, $what);
            self::assertNotSame('11111111-1111-4111-8111-111111111111', $given, $what);
            self::assertSame([DeviceCookie::header($this->signer, $this->config, $given)], $response->getHeader('Set-Cookie'), $what . ': the browser is given an id of its own');
        }
    }

    #[Test]
    public function aBrowserThatBecameTrustedDuringTheRequestIsSentItsFreshId(): void
    {
        $fresh = '';
        $response = $this->send(
            self::request('198.51.100.7', cookie: DeviceCookie::value($this->signer, self::DEVICE)),
            function () use (&$fresh): Response {
                $fresh = $this->scope->freshDevice();

                return new Response(204, ['Set-Cookie' => ['other=1; Path=/', '__Host-device=stale; Path=/']]);
            },
        );

        self::assertNotSame(self::DEVICE, $fresh);
        self::assertSame(['other=1; Path=/', DeviceCookie::header($this->signer, $this->config, $fresh)], $response->getHeader('Set-Cookie'), 'the fresh id replaces any device cookie already on the response');

        $kept = $this->send(
            self::request('198.51.100.7', cookie: DeviceCookie::value($this->signer, self::DEVICE)),
            function (): Response {
                $this->scope->freshDevice();
                $this->scope->keepDevice();

                return new Response(204);
            },
        );

        self::assertSame([], $kept->getHeader('Set-Cookie'), 'a fresh id that was taken back is not sent');
        self::assertSame(self::DEVICE, $this->scope->current()?->id);
    }

    #[Test]
    public function aDeviceCookieTheApplicationSetItselfIsLeftAsItIs(): void
    {
        $response = $this->send(self::request('198.51.100.7'), static fn(): Response => new Response(204, ['Set-Cookie' => '__Host-device=own; Path=/']));

        self::assertSame(['__Host-device=own; Path=/'], $response->getHeader('Set-Cookie'));
    }

    #[Test]
    public function aVisitorsAddressAndPlaceAreBelievedOnlyFromATrustedProxy(): void
    {
        $headers = ['X-Forwarded-For' => '198.51.100.7', 'X-Visitor-City' => ' Amman ', 'X-Visitor-Country' => 'jo'];

        $this->send(self::request('203.0.113.9', $headers));
        $through = $this->scope->current();

        self::assertSame(['198.51.100.7', 'Amman', 'JO'], [$through?->ip, $through?->city, $through?->country]);

        $this->send(self::request('192.0.2.50', $headers));
        $direct = $this->scope->current();

        self::assertSame(['192.0.2.50', null, null], [$direct?->ip, $direct?->city, $direct?->country], 'anybody can type these headers; only a trusted proxy is believed');

        $this->send(self::request('2001:db8::1', ['X-Forwarded-For' => 'not-an-address', 'X-Visitor-Country' => 'XX', 'X-Visitor-City' => '']));
        $odd = $this->scope->current();

        self::assertSame(['', null, null], [$odd?->ip, $odd?->city, $odd?->country], 'an address that is not one is no address, and XX is no country');

        foreach (['J', 'JOR', 'J0', 'J O'] as $country) {
            $this->send(self::request('203.0.113.9', ['X-Visitor-Country' => $country]));
            self::assertNull($this->scope->current()?->country, json_encode($country, JSON_THROW_ON_ERROR));
        }

        $this->send(self::request('203.0.113.9', ['X-Visitor-City' => str_repeat('م', 150)]));
        self::assertSame(100, mb_strlen((string) $this->scope->current()?->city));
    }

    #[Test]
    public function noPlaceHeaderIsReadUntilOneIsConfigured(): void
    {
        $middleware = new DeviceMiddleware($this->scope, $this->context, $this->signer, new IamConfig(), new HttpConfig(trustedProxies: self::PROXIES));

        $middleware->process(self::request('203.0.113.9', ['X-Visitor-City' => 'Amman', 'X-Visitor-Country' => 'JO', 'City' => 'Amman', 'Country' => 'JO']), self::handler());

        self::assertSame([null, null], [$this->scope->current()?->city, $this->scope->current()?->country]);
    }

    #[Test]
    public function theBrowsersDescriptionOfItselfIsKeptShortAndPutOnTheIdentityContext(): void
    {
        $this->send(self::request('198.51.100.7', ['User-Agent' => str_repeat('a', 480) . str_repeat('م', 40) . "\xff"]));
        $device = $this->scope->current();
        $details = $this->context->request();

        self::assertSame(500, mb_strlen((string) $device?->agent));
        self::assertTrue(mb_check_encoding((string) $device?->agent, 'UTF-8'));
        self::assertInstanceOf(WebRequestDetails::class, $details);
        self::assertSame(['198.51.100.7', $device?->agent], [$details->ip(), $details->userAgent()]);

        $this->send(self::request('198.51.100.7'));
        self::assertSame('', $this->scope->current()?->agent);
    }

    #[Test]
    public function withoutTheHttpConfigurationTheAddressIsThePeerAndThereIsNoPlace(): void
    {
        $plain = new ServerRequest('GET', 'https://app.test/', ['X-Forwarded-For' => '198.51.100.7', 'X-Visitor-City' => 'Amman', 'X-Visitor-Country' => 'JO'], null, '1.1', ['REMOTE_ADDR' => '203.0.113.9']);
        $middleware = new DeviceMiddleware($this->scope, $this->context, $this->signer, $this->config);

        $middleware->process($plain, self::handler());

        self::assertSame(['203.0.113.9', null, null], [$this->scope->current()?->ip, $this->scope->current()?->city, $this->scope->current()?->country]);

        $middleware->process(new ServerRequest('GET', 'https://app.test/', [], null, '1.1', ['REMOTE_ADDR' => 'garbage']), self::handler());

        self::assertSame('', $this->scope->current()?->ip);
    }

    /**
     * @param array<string, string> $headers
     */
    private static function request(string $peer, array $headers = [], string|null $cookie = null): ServerRequestInterface
    {
        $request = new ServerRequest('GET', 'https://app.test/', $headers, null, '1.1', ['REMOTE_ADDR' => $peer]);

        return $cookie === null ? $request : $request->withCookieParams(['__Host-device' => $cookie]);
    }

    private function send(ServerRequestInterface $request, Closure|null $answer = null): ResponseInterface
    {
        return $this->middleware->process($request, self::handler($answer));
    }

    private static function handler(Closure|null $answer = null): RequestHandlerInterface
    {
        return new class ($answer) implements RequestHandlerInterface {
            public function __construct(
                private readonly Closure|null $answer,
            ) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $response = $this->answer === null ? new Response(204) : ($this->answer)();

                return $response instanceof ResponseInterface ? $response : new Response(500);
            }
        };
    }
}
