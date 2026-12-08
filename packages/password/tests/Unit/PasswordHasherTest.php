<?php

declare(strict_types=1);

/**
 * Hashing, verifying and pepper rotation — and the hashes the applications already store.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Tests\Unit;

use PHPdot\Contracts\Security\PasswordHasherInterface;
use PHPdot\Password\Config\PasswordConfig;
use PHPdot\Password\Exception\PasswordException;
use PHPdot\Password\PasswordHasher;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PasswordHasherTest extends TestCase
{
    /**
     * Made by the hashers this package replaces, for 'correct horse battery': an application's
     * peppered hasher under pepper 1 and, after a rotation, pepper 2; the same hasher before it
     * wrote pepper ids; and the plain Argon2id hasher.
     */
    private const string STORED_P1 = 'p1:$argon2id$v=19$m=65536,t=4,p=1$c3lWclE2U2dKTEVhQVVqRg$Xd/BNiO/VtoaQbpJ9W9p4+ARhIM7n7IgnM5PWuXBxLI';

    private const string STORED_P2 = 'p2:$argon2id$v=19$m=65536,t=4,p=1$OFFsczZNVUFLTkVIOXpqVg$fMk4FbgFuSAp7pUoPKy63+17QtyzZB84titxQs+sP6A';

    private const string STORED_BEFORE_IDS = '$argon2id$v=19$m=65536,t=4,p=1$MGJFMXpINFptWEFKUkNtZQ$UPKqGJS46ypVREMwjEPw8o0HLiCgNVHy5NVREdReGuY';

    private const string STORED_PLAIN = '$argon2id$v=19$m=65536,t=4,p=1$UDBUV2ZRVllvVnhjMFBQMQ$S6xbLeEIW5vhF84LSPU2PTWxWDa8RAKxqDbGuxcNdnk';

    #[Test]
    public function itIsThePasswordHasherOtherPackagesAskFor(): void
    {
        self::assertInstanceOf(PasswordHasherInterface::class, self::hasher());
    }

    #[Test]
    public function aPasswordVerifiesOnlyUnderThePepperThatHashedIt(): void
    {
        $hasher = self::hasher('a-pepper');
        $hash = $hasher->hash('correct horse battery');

        self::assertStringStartsWith('p1:$argon2id$', $hash);
        self::assertTrue($hasher->verify('correct horse battery', $hash));
        self::assertFalse($hasher->verify('correct horse batterx', $hash));
        self::assertFalse(self::hasher('another-pepper')->verify('correct horse battery', $hash));
        self::assertFalse(password_verify('correct horse battery', $hash));
        self::assertFalse(password_verify('correct horse battery', substr($hash, 3)), 'without the pepper the hash is no use');
        self::assertNotSame($hash, $hasher->hash('correct horse battery'));
        self::assertFalse($hasher->needsRehash($hash));
    }

    #[Test]
    public function withoutAPepperItIsPlainArgon2id(): void
    {
        $hasher = self::hasher();
        $hash = $hasher->hash('correct horse battery');

        self::assertStringStartsWith('$argon2id$', $hash);
        self::assertTrue(password_verify('correct horse battery', $hash));
        self::assertTrue($hasher->verify('correct horse battery', $hash));
        self::assertFalse($hasher->verify('correct horse batterx', $hash));
        self::assertFalse($hasher->needsRehash($hash));
    }

    #[Test]
    public function theHashesAnApplicationAlreadyStoresStillVerify(): void
    {
        $first = new PasswordHasher(new PasswordConfig(pepper: 'the-first-pepper'));
        $rotated = new PasswordHasher(new PasswordConfig(pepper: 'the-second-pepper', pepperId: 2, olderPeppers: [1 => 'the-first-pepper']));

        self::assertTrue($first->verify('correct horse battery', self::STORED_P1));
        self::assertFalse($first->verify('correct horse batterx', self::STORED_P1));
        self::assertFalse($first->needsRehash(self::STORED_P1), 'same pepper, same cost: nothing to redo');

        self::assertTrue($rotated->verify('correct horse battery', self::STORED_P1), 'made with pepper 1, verified after the rotation');
        self::assertTrue($rotated->verify('correct horse battery', self::STORED_P2));
        self::assertTrue($rotated->needsRehash(self::STORED_P1), 'and made again with the current pepper at the next sign-in');
        self::assertFalse($rotated->needsRehash(self::STORED_P2));

    }

    #[Test]
    public function aHashFromBeforeIdsWereWrittenIsPepperOneWhereTheApplicationSaysSo(): void
    {
        $first = new PasswordHasher(new PasswordConfig(pepper: 'the-first-pepper', bareHashesKeyed: true));
        $rotated = new PasswordHasher(new PasswordConfig(pepper: 'the-second-pepper', pepperId: 2, olderPeppers: [1 => 'the-first-pepper'], bareHashesKeyed: true));

        self::assertTrue($first->verify('correct horse battery', self::STORED_BEFORE_IDS), 'a hash from before ids existed is pepper 1');
        self::assertTrue($rotated->verify('correct horse battery', self::STORED_BEFORE_IDS));
        self::assertFalse($rotated->verify('correct horse batterx', self::STORED_BEFORE_IDS));
        self::assertTrue($first->needsRehash(self::STORED_BEFORE_IDS), 'it is given its id at the next sign-in');
        self::assertFalse($first->verify('correct horse battery', self::STORED_PLAIN), 'there a bare hash is never a plain one');
        self::assertFalse(new PasswordHasher(new PasswordConfig(pepper: 'the-second-pepper', pepperId: 2, bareHashesKeyed: true))->verify('correct horse battery', self::STORED_BEFORE_IDS), 'pepper 1 is gone');
    }

    #[Test]
    public function aBareHashIsReadOneWayOnlySoEveryVerificationCostsTheSame(): void
    {
        $plainReader = new PasswordHasher(new PasswordConfig(pepper: 'the-first-pepper'));

        self::assertTrue($plainReader->verify('correct horse battery', self::STORED_PLAIN));
        self::assertFalse($plainReader->verify('correct horse battery', self::STORED_BEFORE_IDS), 'never tried a second way');

        $time = static function (callable $work): float {
            $began = hrtime(true);
            $work();

            return (hrtime(true) - $began) / 1e6;
        };
        $keyedReader = new PasswordHasher(new PasswordConfig(pepper: 'the-first-pepper', bareHashesKeyed: true));
        $marked = $time(static fn(): bool => $keyedReader->verify('a guess', self::STORED_P1));
        $bare = $time(static fn(): bool => $keyedReader->verify('a guess', self::STORED_BEFORE_IDS));
        $plain = $time(static fn(): bool => $plainReader->verify('a guess', self::STORED_PLAIN));

        self::assertLessThan($marked * 1.6, $bare, 'a bare hash costs one verification, like any other');
        self::assertLessThan($marked * 1.6, $plain);
    }

    #[Test]
    public function aHashMadeWithoutAPepperStillVerifiesAndIsMadeAgainOnceThereIsOne(): void
    {
        $plain = new PasswordHasher(new PasswordConfig());
        $peppered = new PasswordHasher(new PasswordConfig(pepper: 'the-first-pepper'));

        self::assertTrue($plain->verify('correct horse battery', self::STORED_PLAIN));
        self::assertFalse($plain->needsRehash(self::STORED_PLAIN));

        self::assertTrue($peppered->verify('correct horse battery', self::STORED_PLAIN));
        self::assertFalse($peppered->verify('correct horse batterx', self::STORED_PLAIN));
        self::assertTrue($peppered->needsRehash(self::STORED_PLAIN), 'upgraded quietly at the next sign-in');
    }

    #[Test]
    public function aHashFromAnOlderAlgorithmVerifiesAndAsksToBeMadeAgain(): void
    {
        $legacy = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]);

        foreach ([self::hasher(), self::hasher('a-pepper')] as $hasher) {
            self::assertTrue($hasher->verify('secret', $legacy));
            self::assertFalse($hasher->verify('another secret', $legacy));
            self::assertTrue($hasher->needsRehash($legacy));
        }
    }

    #[Test]
    public function withoutAPepperTheCostIsWrittenInTheHash(): void
    {
        self::assertStringContainsString('m=65536,t=4,p=1', new PasswordHasher(new PasswordConfig())->hash('secret'));
    }

    #[Test]
    public function aPepperRotatedOutEntirelyNoLongerVerifies(): void
    {
        $alone = new PasswordHasher(new PasswordConfig(pepper: 'the-second-pepper', pepperId: 2));

        self::assertFalse($alone->verify('correct horse battery', self::STORED_P1));
        self::assertFalse(new PasswordHasher(new PasswordConfig())->verify('correct horse battery', self::STORED_P1), 'no pepper at all');
        self::assertTrue(new PasswordHasher(new PasswordConfig())->needsRehash(self::STORED_P1));
    }

    #[Test]
    public function aRotatedPepperHashesUnderItsOwnId(): void
    {
        $after = self::hasher('the-second-pepper', 2, [1 => 'the-first-pepper']);
        $kept = self::hasher('the-first-pepper')->hash('correct horse battery');

        self::assertTrue($after->verify('correct horse battery', $kept));
        self::assertTrue($after->needsRehash($kept));
        self::assertStringStartsWith('p2:', $after->hash('correct horse battery'));
        self::assertFalse($after->needsRehash($after->hash('correct horse battery')));
    }

    #[Test]
    public function olderPeppersCanBeGivenAsTheTextAnEnvironmentVariableHolds(): void
    {
        $after = new PasswordHasher(new PasswordConfig(pepper: 'the-second-pepper', pepperId: 2, olderPeppers: ' 1:the-first-pepper , '));

        self::assertTrue($after->verify('correct horse battery', self::STORED_P1));
    }

    #[Test]
    public function aHashWhosePepperIsGoneCostsAsMuchAsARealOne(): void
    {
        $gone = self::hasher('the-first-pepper', cost: 16384)->hash('a password nobody has');
        $now = self::hasher('the-second-pepper', 2, cost: 16384);
        $mine = $now->hash('a password nobody has');

        $time = static function (callable $work): float {
            $began = hrtime(true);
            $work();

            return (hrtime(true) - $began) / 1e6;
        };

        $real = $time(static fn(): bool => $now->verify('a guess', $mine));
        $orphan = $time(static fn(): bool => $now->verify('a guess', $gone));

        self::assertGreaterThan($real / 3, $orphan, 'an unknown pepper still runs argon2id: no account is told apart by time');
    }

    #[Test]
    public function aLongPasswordIsNotCutShortAndAWeakerHashAsksToBeMadeAgain(): void
    {
        $hasher = self::hasher('a-pepper');
        $long = str_repeat('a', 200);

        self::assertFalse($hasher->verify($long . 'b', $hasher->hash($long . 'c')));
        self::assertTrue($hasher->verify($long . 'c', $hasher->hash($long . 'c')));
        self::assertTrue($hasher->needsRehash(password_hash('x', PASSWORD_BCRYPT)));
        self::assertTrue(self::hasher()->needsRehash(password_hash('x', PASSWORD_BCRYPT)));
        self::assertTrue(self::hasher('a-pepper', cost: 2048)->needsRehash($hasher->hash('x')), 'a changed cost');
    }

    #[Test]
    public function nonsenseIsNeverAHash(): void
    {
        foreach ([self::hasher(), self::hasher('a-pepper')] as $hasher) {
            foreach (['', 'not a hash', 'p1:', 'p1:not a hash', 'p0:x', 'p999999:x'] as $nonsense) {
                self::assertFalse($hasher->verify('correct horse battery', $nonsense), $nonsense);
                self::assertTrue($hasher->needsRehash($nonsense), $nonsense);
            }
        }
    }

    #[Test]
    public function aPasswordNeverReachesAStackTrace(): void
    {
        $parameters = [];

        foreach (['hash', 'verify'] as $method) {
            $parameters[] = new \ReflectionMethod(PasswordHasher::class, $method)->getParameters()[0];
            $parameters[] = new \ReflectionMethod(PasswordHasherInterface::class, $method)->getParameters()[0];
        }

        $parameters[] = new \ReflectionMethod(PasswordConfig::class, '__construct')->getParameters()[0];
        $parameters[] = new \ReflectionMethod(PasswordConfig::class, '__construct')->getParameters()[2];

        foreach ($parameters as $parameter) {
            self::assertNotSame([], $parameter->getAttributes(\SensitiveParameter::class), $parameter->getName());
        }
    }

    #[Test]
    public function thePepperSettingsAreChecked(): void
    {
        foreach ([
            static fn(): PasswordConfig => new PasswordConfig(pepper: 'a', pepperId: 0),
            static fn(): PasswordConfig => new PasswordConfig(pepper: 'a', pepperId: 100000),
            static fn(): PasswordConfig => new PasswordConfig(pepper: 'a', pepperId: 2, olderPeppers: [2 => 'b']),
            static fn(): PasswordConfig => new PasswordConfig(pepper: 'a', pepperId: 2, olderPeppers: [1 => '']),
            static fn(): PasswordConfig => new PasswordConfig(pepper: 'a', pepperId: 2, olderPeppers: ['one' => 'b']),
            static fn(): PasswordConfig => new PasswordConfig(pepper: 'a', pepperId: 2, olderPeppers: 'the-first-pepper'),
            static fn(): PasswordConfig => new PasswordConfig(pepper: 'a', pepperId: 3, olderPeppers: '1:b,1:c'),
            static fn(): PasswordConfig => new PasswordConfig(memoryCost: 4),
            static fn(): PasswordConfig => new PasswordConfig(timeCost: 0),
            static fn(): PasswordConfig => new PasswordConfig(minLength: 0),
            static fn(): PasswordConfig => new PasswordConfig(minLength: 10, maxBytes: 39),
            static fn(): PasswordConfig => new PasswordConfig(siteWords: ['']),
        ] as $build) {
            try {
                $build();
                self::fail('an unusable setting was accepted');
            } catch (PasswordException $refused) {
                self::assertStringContainsString('password configuration', $refused->getMessage());
                self::assertStringNotContainsString('the-first-pepper', $refused->getMessage());
            }
        }
    }

    /**
     * @param array<int, string> $older
     */
    private static function hasher(string $pepper = '', int $id = 1, array $older = [], int $cost = 1024): PasswordHasher
    {
        return new PasswordHasher(new PasswordConfig(pepper: $pepper, pepperId: $id, olderPeppers: $older, memoryCost: $cost, timeCost: 1));
    }
}
