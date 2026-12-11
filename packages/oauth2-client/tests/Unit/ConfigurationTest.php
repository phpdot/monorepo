<?php

declare(strict_types=1);

/**
 * Provider definitions as data, the transport, and what never shows a secret.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Tests\Unit;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPdot\OAuth2\Client\Config\OAuth2ClientConfig;
use PHPdot\OAuth2\Client\Exception\InvalidConfigurationException;
use PHPdot\OAuth2\Client\Provider\ConfigProviderRepository;
use PHPdot\OAuth2\Client\Transport\Psr18Transport;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

final class ConfigurationTest extends TestCase
{
    private const array KNOWN = [
        'authorize' => 'https://provider.test/authorize',
        'token' => 'https://provider.test/token',
        'keys' => 'https://provider.test/keys',
        'issuer' => 'https://provider.test',
        'scopes' => 'openid email, profile',
        'client_id' => 'the-client',
        'client_secret' => 'the-client-secret',
    ];

    #[Test]
    public function aProviderIsReadFromConfigurationWithItsQuirksAsValues(): void
    {
        $providers = new ConfigProviderRepository(new OAuth2ClientConfig(providers: [
            'usual' => self::KNOWN,
            'quirky' => [
                'pkce' => false,
                'nonce' => false,
                'extras' => ['access_type' => 'offline', 'ignored' => ['nested']],
                'choose' => ['prompt' => 'select_account'],
                'subject' => ['tid', 'oid'],
                'vouches' => ['domain_owned' => [true], 'email_verified' => 'true'],
                'algorithms' => ['ES256'],
                'revoke' => 'https://provider.test/revoke',
                'assertion' => ['key' => 'a-private-key', 'key_id' => 'k1', 'algorithm' => 'ES256', 'issuer' => 'team-1', 'audience' => 'https://provider.test', 'seconds' => 60],
            ] + self::KNOWN,
            'off' => ['enabled' => false] + self::KNOWN,
        ]));

        $usual = $providers->find('usual');
        $quirky = $providers->find('quirky');

        self::assertNotNull($usual);
        self::assertNotNull($quirky);
        self::assertSame(['usual', ['openid', 'email', 'profile'], true, true, [], [], ['sub'], [], ['RS256'], null, null], [$usual->code, $usual->scopes, $usual->pkce, $usual->nonce, $usual->extras, $usual->choose, $usual->subject, $usual->vouches, $usual->algorithms, $usual->revoke, $usual->assertion]);
        self::assertSame('the-client-secret', $usual->clientSecret->reveal());
        self::assertSame([false, false, ['access_type' => 'offline'], ['prompt' => 'select_account'], ['tid', 'oid'], ['domain_owned' => [true], 'email_verified' => ['true']], ['ES256'], 'https://provider.test/revoke'], [$quirky->pkce, $quirky->nonce, $quirky->extras, $quirky->choose, $quirky->subject, $quirky->vouches, $quirky->algorithms, $quirky->revoke]);
        self::assertSame(['a-private-key', 'k1', 'ES256', 'team-1', 'https://provider.test', 60], [$quirky->assertion?->key->reveal(), $quirky->assertion?->keyId, $quirky->assertion?->algorithm, $quirky->assertion?->issuer, $quirky->assertion?->audience, $quirky->assertion?->seconds]);
        self::assertNull($providers->find('off'), 'switched off');
        self::assertNull($providers->find('unknown'));
    }

    #[Test]
    public function aDefinitionThatCannotBeUsedIsRefusedWithoutShowingItsSecret(): void
    {
        foreach ([
            ['authorize' => 'http://provider.test/authorize'],
            ['token' => '/token'],
            ['keys' => 'https://provider.test/keys#fragment'],
            ['revoke' => 'ftp://provider.test/revoke'],
            ['client_id' => ''],
            ['issuer' => ''],
            ['subject' => []],
            ['algorithms' => []],
        ] as $wrong) {
            try {
                ConfigProviderRepository::read('acme', $wrong + self::KNOWN);
                self::fail('an unusable definition was read: ' . json_encode($wrong));
            } catch (InvalidConfigurationException $refused) {
                self::assertStringNotContainsString('the-client-secret', $refused->getMessage() . $refused->getTraceAsString());
            }
        }

        foreach (['', 'Acme', 'a b', '../x', str_repeat('a', 65)] as $code) {
            try {
                ConfigProviderRepository::read($code, self::KNOWN);
                self::fail("the code '{$code}' was accepted");
            } catch (InvalidConfigurationException $refused) {
                self::assertStringContainsString('provider code', $refused->getMessage());
            }
        }
    }

    #[Test]
    public function aSecretNeverShowsWhenADefinitionOrTheConfigurationIsDumped(): void
    {
        $definition = ConfigProviderRepository::read('acme', ['assertion' => ['key' => 'a-private-key', 'key_id' => 'k1', 'algorithm' => 'ES256', 'issuer' => 't', 'audience' => 'a']] + self::KNOWN);
        $shown = print_r($definition, true) . json_encode($definition) . var_export($definition, true);

        self::assertStringNotContainsString('the-client-secret', $shown);
        self::assertStringNotContainsString('a-private-key', $shown);
    }

    #[Test]
    public function settingsThatCannotBeUsedAreRefused(): void
    {
        foreach (self::unusableSettings() as $wrong) {
            try {
                new OAuth2ClientConfig(...$wrong);
                self::fail('an unusable setting was accepted: ' . json_encode($wrong));
            } catch (InvalidConfigurationException $refused) {
                self::assertNotSame('', $refused->getMessage());
            }
        }

        self::assertSame('auth.oauth_connections', new OAuth2ClientConfig(table: 'auth.oauth_connections')->table);
    }

    #[Test]
    public function theTransportPostsAFormAndReadsTheJsonWhateverTheStatus(): void
    {
        $http = self::http(new Response(400, [], '{"error":"invalid_grant","error_description":"gone"}'));
        $answer = new Psr18Transport($http, new Psr17Factory(), new Psr17Factory())->post('https://provider.test/token', ['grant_type' => 'refresh_token', 'refresh_token' => 'a b&c']);

        self::assertSame([400, 'invalid_grant'], [$answer?->status, $answer?->error()]);
        self::assertSame(['POST', 'https://provider.test/token', 'application/json', 'application/x-www-form-urlencoded', 'grant_type=refresh_token&refresh_token=a+b%26c'], [
            $http->asked[0]->getMethod(),
            (string) $http->asked[0]->getUri(),
            $http->asked[0]->getHeaderLine('Accept'),
            $http->asked[0]->getHeaderLine('Content-Type'),
            (string) $http->asked[0]->getBody(),
        ]);
        self::assertSame(['accept', 'content-type', 'host'], self::headerNames($http->asked[0]), 'nothing that names the client or the site is sent');
    }

    #[Test]
    public function aProviderThatCannotBeReachedOrDoesNotSpeakJsonIsNoAnswer(): void
    {
        $factory = new Psr17Factory();

        self::assertNull(new Psr18Transport(self::http(null), $factory, $factory)->post('https://provider.test/token', []));
        self::assertNull(new Psr18Transport(self::http(new Response(200, [], '<html>down</html>')), $factory, $factory)->post('https://provider.test/token', []));
        self::assertNull(new Psr18Transport(self::http(new Response(200, [], '"text"')), $factory, $factory)->post('https://provider.test/token', []));
        self::assertNull(new Psr18Transport(self::http(new Response(200, [], str_repeat(' ', 300000) . '{}')), $factory, $factory)->post('https://provider.test/token', []));

        $plain = self::http(new Response(200, [], '{}'));

        self::assertNull(new Psr18Transport($plain, $factory, $factory)->post('http://provider.test/token', ['client_secret' => 's']), 'a secret is never sent in the clear');
        self::assertSame([], $plain->asked);
    }

    /**
     * @return list<string>
     */
    private static function headerNames(RequestInterface $request): array
    {
        $names = array_map(strtolower(...), array_keys($request->getHeaders()));
        sort($names);

        return array_values(array_unique([...$names, 'host']));
    }

    private static function http(ResponseInterface|null $response): ClientInterface&RecordsRequests
    {
        return new class ($response) implements ClientInterface, RecordsRequests {
            /**
             * @var list<RequestInterface>
             */
            public array $asked = [];

            public function __construct(
                private readonly ResponseInterface|null $response,
            ) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->asked[] = $request;

                return $this->response ?? throw new class ('unreachable') extends RuntimeException implements ClientExceptionInterface {};
            }
        };
    }

    /**
     * @return list<array{table?: string, leaseSeconds?: int, batch?: int, refreshAhead?: int, retrySeconds?: int, intervalMs?: int}>
     */
    private static function unusableSettings(): array
    {
        return [['table' => 'oauth; DROP TABLE x'], ['table' => ''], ['leaseSeconds' => 0], ['batch' => 0], ['refreshAhead' => -1], ['retrySeconds' => 0], ['intervalMs' => 0]];
    }
}
