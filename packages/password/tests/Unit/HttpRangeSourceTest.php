<?php

declare(strict_types=1);

/**
 * The range source that asks over HTTP: only the five-character prefix leaves the server, and
 * anything but a plain answer means "could not ask".
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Tests\Unit;

use Closure;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPdot\Password\Breach\HttpRangeSource;
use PHPdot\Password\Breach\RangeBreachLookup;
use PHPdot\Password\Config\PasswordConfig;
use PHPdot\Password\Exception\PasswordException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

final class HttpRangeSourceTest extends TestCase
{
    /**
     * @var list<RequestInterface>
     */
    private array $sent = [];

    #[Test]
    public function onlyThePrefixIsAskedForWithPaddingAndTheApplicationsName(): void
    {
        $source = $this->source(new Response(200, [], "0018A45C4D1DEF81644B54AB7F969B88D65:3\r\n00D4F6E8FA6EECAD2A3AA415EEC418D38EC:0\r\n"), new PasswordConfig(breachUrl: 'https://ranges.example.test/range/', breachUserAgent: 'example-app'));

        self::assertSame("0018A45C4D1DEF81644B54AB7F969B88D65:3\r\n00D4F6E8FA6EECAD2A3AA415EEC418D38EC:0\r\n", $source->range('5BAA6'));
        self::assertCount(1, $this->sent);
        self::assertSame(['GET', 'https://ranges.example.test/range/5BAA6', 'true', 'example-app'], [$this->sent[0]->getMethod(), (string) $this->sent[0]->getUri(), $this->sent[0]->getHeaderLine('Add-Padding'), $this->sent[0]->getHeaderLine('User-Agent')]);
        self::assertSame('', (string) $this->sent[0]->getBody(), 'nothing of the password travels but the prefix in the address');

        $this->source(new Response(200, [], ''), new PasswordConfig(breachUrl: 'https://ranges.example.test/range'))->range('ABCDE');

        self::assertSame('https://ranges.example.test/range/ABCDE', (string) $this->sent[1]->getUri(), 'with or without the closing slash');
        self::assertFalse($this->sent[1]->hasHeader('User-Agent'), 'no name is sent until one is configured');
    }

    #[Test]
    public function aPasswordIsFoundThroughItWithoutEverLeavingTheServer(): void
    {
        $hash = strtoupper(sha1('correct horse battery staple'));
        $lookup = new RangeBreachLookup($this->source(new Response(200, [], substr($hash, 5) . ":12\r\n" . str_repeat('0', 35) . ":0\r\n"), self::config()));

        self::assertTrue($lookup->breached('correct horse battery staple'));
        self::assertStringEndsWith('/' . substr($hash, 0, 5), (string) $this->sent[0]->getUri());
        self::assertStringNotContainsString(substr($hash, 5), (string) $this->sent[0]->getUri());
        self::assertFalse($lookup->breached('another password entirely'));
    }

    #[Test]
    public function anythingButAPlainAnswerMeansTheServiceCouldNotBeAsked(): void
    {
        foreach ([
            'too many requests' => new Response(429, [], 'slow down'),
            'a server error' => new Response(503),
            'a redirect' => new Response(302, ['Location' => 'https://elsewhere.example.test/']),
            'not found' => new Response(404),
            'an answer far too large' => new Response(200, [], str_repeat('A', 1_048_577)),
            'a client that fails' => new class extends RuntimeException implements ClientExceptionInterface {},
        ] as $what => $outcome) {
            self::assertNull($this->source($outcome, self::config())->range('5BAA6'), $what);
        }

        self::assertSame('', $this->source(new Response(200), self::config())->range('5BAA6'), 'an empty range is an answer: nothing is listed');
    }

    #[Test]
    public function nothingIsAskedWithoutAnAddressOrForAPrefixThatIsNotOne(): void
    {
        self::assertNull($this->source(new Response(200, [], 'x'), new PasswordConfig())->range('5BAA6'));

        foreach (['', '5BAA', '5BAA6F', '5baa6', '5BAAG', '../..', "5BAA6\n", '5BAA6?x=1'] as $prefix) {
            self::assertNull($this->source(new Response(200, [], 'x'), self::config())->range($prefix), json_encode($prefix, JSON_THROW_ON_ERROR));
        }

        self::assertSame([], $this->sent);
    }

    #[Test]
    public function anAddressThatIsNotHttpsOrANameThatIsNotPlainIsRefused(): void
    {
        foreach ([['breachUrl' => 'http://ranges.example.test/range/'], ['breachUrl' => 'ranges.example.test'], ['breachUrl' => 'https://ranges.example.test/range/?k=1'], ['breachUrl' => 'https://ranges.example.test/range/#x'], ['breachUserAgent' => "app\r\nX-Injected: 1"], ['breachUserAgent' => ' app'], ['breachUserAgent' => str_repeat('a', 201)]] as $wrong) {
            try {
                new PasswordConfig(...$wrong);
                self::fail('an unusable setting was accepted: ' . json_encode($wrong));
            } catch (PasswordException $refused) {
                self::assertStringContainsString(array_key_first($wrong), $refused->getMessage());
            }
        }

        self::assertSame(['', ''], [new PasswordConfig()->breachUrl, new PasswordConfig()->breachUserAgent], 'no service is named until the application names one');
    }

    private function source(ResponseInterface|ClientExceptionInterface $outcome, PasswordConfig $config): HttpRangeSource
    {
        $record = function (RequestInterface $request): void {
            $this->sent[] = $request;
        };

        return new HttpRangeSource(new class ($outcome, $record) implements ClientInterface {
            /**
             * @param Closure(RequestInterface): void $record
             */
            public function __construct(
                private readonly ResponseInterface|ClientExceptionInterface $outcome,
                private readonly Closure $record,
            ) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                ($this->record)($request);

                return $this->outcome instanceof ResponseInterface ? $this->outcome : throw $this->outcome;
            }
        }, new Psr17Factory(), $config);
    }

    private static function config(): PasswordConfig
    {
        return new PasswordConfig(breachUrl: 'https://ranges.example.test/range/');
    }
}
