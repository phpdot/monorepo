<?php

declare(strict_types=1);

/**
 * How an account is read out of an ID token's claims, by the provider's own rules.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Tests\Unit;

use PHPdot\OAuth2\Client\Identity\ProviderAccounts;
use PHPdot\OAuth2\Client\Provider\ProviderDefinition;
use PHPdot\OAuth2\Client\Tests\Support\FakeProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ProviderAccountsTest extends TestCase
{
    /**
     * @return array<string, array{string, array<string, mixed>, bool}>
     */
    public static function words(): array
    {
        return [
            'a provider that verifies, an address it verified' => ['verifying', ['email' => 'ada@mail.test', 'email_verified' => true], true],
            'a provider that verifies, an address hosted elsewhere that it verified' => ['verifying', ['email' => 'ada@elsewhere.test', 'email_verified' => true], true],
            'a provider that verifies, the mark as text' => ['verifying', ['email' => 'ada@mail.test', 'email_verified' => 'true'], true],
            'a provider that verifies, an address it did not verify' => ['verifying', ['email' => 'ada@mail.test', 'email_verified' => false], false],
            'a provider that verifies, no word at all' => ['verifying', ['email' => 'ada@mail.test'], false],
            'a provider with its own mark, a domain its tenant owns' => ['tenanted', ['email' => 'ada@company.test', 'domain_owned' => true], true],
            'a provider with its own mark, no such mark' => ['tenanted', ['email' => 'ada@company.test', 'email_verified' => true], false],
            'a provider with its own mark, the mark as text' => ['tenanted', ['email' => 'ada@company.test', 'domain_owned' => 'true'], false],
            'a provider whose word never counts, whatever it says' => ['plain', ['email' => 'ada@mail.test', 'email_verified' => true], false],
        ];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[Test]
    #[DataProvider('words')]
    public function aProvidersWordAboutAnEmailCountsOnlyWhereItCanVouch(string $provider, array $claims, bool $vouched): void
    {
        self::assertSame($vouched, new ProviderAccounts()->read(self::provider($provider), ['sub' => 's', 'tid' => 't', 'oid' => 'o'] + $claims)?->vouched);
    }

    #[Test]
    public function thePersonIsKnownByTheProvidersOwnPermanentSubject(): void
    {
        $accounts = new ProviderAccounts();

        self::assertSame('s-1', $accounts->read(self::provider('verifying'), ['sub' => 's-1'])?->subject);
        self::assertSame('s-1', $accounts->read(self::provider('plain'), ['sub' => 's-1'])?->subject);
        self::assertSame('t-1:o-1', $accounts->read(self::provider('tenanted'), ['sub' => 'pairwise', 'tid' => 't-1', 'oid' => 'o-1'])?->subject);
        self::assertNull($accounts->read(self::provider('tenanted'), ['sub' => 'pairwise', 'tid' => 't-1']));
        self::assertNull($accounts->read(self::provider('tenanted'), ['sub' => 'pairwise', 'oid' => 'o-1']));
        self::assertNull($accounts->read(self::provider('verifying'), ['email' => 'ada@mail.test']));
        self::assertNull($accounts->read(self::provider('verifying'), ['sub' => 42]));
        self::assertSame('plain', $accounts->read(self::provider('plain'), ['sub' => 's-1'])?->provider);
    }

    #[Test]
    public function theNameIsTheFullOneTheProviderGivesAndAnEmailIsKeptOnlyWhenItIsOne(): void
    {
        $accounts = new ProviderAccounts();
        $provider = self::provider('verifying');
        $whole = $accounts->read($provider, ['sub' => 's', 'name' => 'Ada King Lovelace', 'given_name' => 'Ada', 'picture' => 'https://img.test/a.png']);
        $joined = $accounts->read($provider, ['sub' => 's', 'given_name' => 'Ada', 'family_name' => 'Lovelace']);
        $none = $accounts->read($provider, ['sub' => 's', 'email' => ' Ada.L@Mail.test ', 'email_verified' => true]);
        $nothing = $accounts->read($provider, ['sub' => 's', 'email' => 'not an email', 'email_verified' => true]);

        self::assertSame(['Ada King Lovelace', 'https://img.test/a.png'], [$whole?->name, $whole?->avatar]);
        self::assertSame('Ada Lovelace', $joined?->name);
        self::assertSame('Ada Lovelace Click here', $accounts->read($provider, ['sub' => 's', 'name' => "Ada\tLovelace\r\n\nClick\u{200B} here"])?->name);
        self::assertSame(['ada.l', 'ada.l@mail.test', true], [$none?->name, $none?->email, $none?->vouched]);
        self::assertSame([null, false, '', null], [$nothing?->email, $nothing?->vouched, $nothing?->name, $nothing?->avatar]);
    }

    private static function provider(string $kind): ProviderDefinition
    {
        $fake = new FakeProvider();

        return match ($kind) {
            'tenanted' => $fake->definition('tenanted', subject: ['tid', 'oid'], vouches: ['domain_owned' => [true]]),
            'plain' => $fake->definition('plain', vouches: []),
            default => $fake->definition('verifying'),
        };
    }
}
