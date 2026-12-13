<?php

declare(strict_types=1);

/**
 * The shape of a username, the reserved ones, and the random one.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\Identities;

use InvalidArgumentException;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Exception\IamException;
use PHPdot\Iam\Identities\Contract\ReservedUsernamesInterface;
use PHPdot\Iam\Identities\Usernames;
use PHPdot\Iam\Tests\Support\ArrayContainer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class UsernamesTest extends TestCase
{
    #[Test]
    public function aRandomUsernameIsTenCharactersNobodyMisreads(): void
    {
        $usernames = new Usernames(new IamConfig(), self::noList());
        $made = [];

        for ($n = 0; $n < 200; $n++) {
            $made[] = $usernames->random();
        }

        foreach ($made as $name) {
            self::assertMatchesRegularExpression('/^u-[a-km-np-z2-9]{8}$/', $name);
            self::assertTrue($usernames->shaped($name));
        }

        self::assertGreaterThan(190, count(array_unique($made)));
    }

    #[Test]
    public function theShapeIsLettersDigitsAndHyphensThreeToThirtyNineLong(): void
    {
        $usernames = new Usernames(new IamConfig(), self::noList());

        foreach (['ada', 'ada-king', 'a1b', str_repeat('a', 39), '007'] as $name) {
            self::assertTrue($usernames->shaped($name), $name);
        }

        foreach (['', 'ab', 'Ada', '-ada', 'ada-', 'ada_king', 'ada king', 'ada.king', 'ädä', str_repeat('a', 40), "ada\n"] as $name) {
            self::assertFalse($usernames->shaped($name), $name);
        }
    }

    #[Test]
    public function aNameShapedLikeTheOnesGivenAtBirthIsNobodysToChoose(): void
    {
        $usernames = new Usernames(new IamConfig(), self::noList());

        self::assertTrue($usernames->reserved($usernames->random()));
        self::assertTrue($usernames->generated($usernames->random()));
        self::assertTrue($usernames->reserved('u-anything'));
        self::assertFalse($usernames->reserved('ada'));
        self::assertFalse($usernames->generated('ada'));
    }

    #[Test]
    public function theApplicationsOwnListIsAskedToo(): void
    {
        $blocked = new class implements ReservedUsernamesInterface {
            public function reserved(string $name): bool
            {
                return $name === 'admin';
            }
        };
        $usernames = new Usernames(new IamConfig(), new ArrayContainer([ReservedUsernamesInterface::class => $blocked]));

        self::assertTrue($usernames->reserved('admin'));
        self::assertTrue($usernames->reserved('Ad-Min'), 'the list is asked for the word as it is read');
        self::assertFalse($usernames->reserved('ada'));
    }

    #[Test]
    public function withoutTheApplicationsListNoNameIsLetThrough(): void
    {
        $this->expectException(IamException::class);
        $this->expectExceptionMessage(ReservedUsernamesInterface::class);

        new Usernames(new IamConfig(), new ArrayContainer([]))->reserved('admin');
    }

    #[Test]
    public function theLengthsAndThePrefixComeFromConfiguration(): void
    {
        $usernames = new Usernames(new IamConfig(usernameShortest: 2, usernameLongest: 12, usernamePrefix: 'guest', usernameRandomLength: 6), self::noList());

        self::assertTrue($usernames->shaped('ab'));
        self::assertFalse($usernames->shaped('a'));
        self::assertTrue($usernames->shaped(str_repeat('a', 12)));
        self::assertFalse($usernames->shaped(str_repeat('a', 13)));
        self::assertMatchesRegularExpression('/^guest[a-km-np-z2-9]{6}$/', $usernames->random());
        self::assertTrue($usernames->reserved('guestada'));
        self::assertFalse($usernames->generated('u-k7m3p9xq'));
    }

    #[Test]
    public function settingsThatCannotGiveAUsableNameAreRefused(): void
    {
        $unusable = [
            '{"usernameShortest":1}' => static fn(): IamConfig => new IamConfig(usernameShortest: 1),
            '{"usernameShortest":10,"usernameLongest":9}' => static fn(): IamConfig => new IamConfig(usernameShortest: 10, usernameLongest: 9),
            '{"usernamePrefix":"U-"}' => static fn(): IamConfig => new IamConfig(usernamePrefix: 'U-'),
            '{"usernamePrefix":"-u"}' => static fn(): IamConfig => new IamConfig(usernamePrefix: '-u'),
            '{"usernamePrefix":""}' => static fn(): IamConfig => new IamConfig(usernamePrefix: ''),
            '{"usernameRandomLength":3}' => static fn(): IamConfig => new IamConfig(usernameRandomLength: 3),
            '{"usernameLongest":9}' => static fn(): IamConfig => new IamConfig(usernameLongest: 9),
        ];

        foreach ($unusable as $wrong => $build) {
            try {
                $build();
                self::fail('an unusable setting was accepted: ' . $wrong);
            } catch (InvalidArgumentException $refused) {
                self::assertStringStartsWith('iam: ', $refused->getMessage());
            }
        }
    }

    /**
     * An application whose list holds no word.
     */
    private static function noList(): ArrayContainer
    {
        return new ArrayContainer([ReservedUsernamesInterface::class => new class implements ReservedUsernamesInterface {
            public function reserved(string $word): bool
            {
                return false;
            }
        }]);
    }
}
