<?php

declare(strict_types=1);

/**
 * Tokens, their stored hash, and the key the command prints.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Crypto\Tests\Unit;

use PHPdot\Crypto\Cli\KeyCommand;
use PHPdot\Crypto\Config\CryptoConfig;
use PHPdot\Crypto\Crypto;
use PHPdot\Crypto\Exception\InvalidTokenException;
use PHPdot\Crypto\Key;
use PHPdot\Crypto\Keyring;
use PHPdot\Crypto\Token;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class TokenTest extends TestCase
{
    #[Test]
    public function aTokenIsUrlSafeAndNeverTheSameTwice(): void
    {
        $token = Token::generate();

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token);
        self::assertNotSame($token, Token::generate());
        self::assertSame(22, strlen(Token::generate(16)));
    }

    #[Test]
    public function aTokenTooShortToBeSafeIsRefused(): void
    {
        $this->expectException(InvalidTokenException::class);
        $this->expectExceptionMessage('A token is at least 16 random bytes.');

        Token::generate(15);
    }

    #[Test]
    public function onlyTheHashIsStoredAndTheTokenMatchesIt(): void
    {
        $token = Token::generate();
        $stored = Token::hash($token);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $stored);
        self::assertSame(hash('sha256', $token), $stored);
        self::assertTrue(Token::matches($token, $stored));
        self::assertFalse(Token::matches(Token::generate(), $stored));
        self::assertFalse(Token::matches($token, ''));
    }

    #[Test]
    public function twoSecretTextsAreComparedWhole(): void
    {
        self::assertTrue(Token::equals('abc', 'abc'));
        self::assertFalse(Token::equals('abc', 'abd'));
        self::assertFalse(Token::equals('abc', 'ab'));
        self::assertFalse(Token::equals('', 'abc'));
    }

    #[Test]
    public function aGeneratedKeyIsLongEnoughToUse(): void
    {
        $key = Key::generate();

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $key);
        self::assertNotSame($key, Key::generate());
        self::assertGreaterThanOrEqual(Keyring::KEY_BYTES, strlen($key));
        self::assertSame('x', new Crypto(new CryptoConfig(key: $key))->decrypt(new Crypto(new CryptoConfig(key: $key))->encrypt('x', 'p'), 'p'));
    }

    #[Test]
    public function theCommandPrintsAKeyAndNothingElse(): void
    {
        $tester = new CommandTester(new KeyCommand());

        self::assertSame(0, $tester->execute([]));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}\n$/', $tester->getDisplay());
    }

    #[Test]
    public function olderKeysAreReadFromText(): void
    {
        self::assertSame([], Keyring::parse(''));
        self::assertSame([], Keyring::parse(' , '));
        self::assertSame([1 => 'first:with:colons', 12 => 'second'], Keyring::parse('12:second, 1:first:with:colons'));
    }
}
