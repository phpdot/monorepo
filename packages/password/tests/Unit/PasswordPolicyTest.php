<?php

declare(strict_types=1);

/**
 * Which passwords are accepted, and why the others are not.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Tests\Unit;

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Password\Breach\FakeBreachLookup;
use PHPdot\Password\Config\PasswordConfig;
use PHPdot\Password\PasswordPolicy;
use PHPdot\Password\PasswordProblem;
use PHPdot\Password\Policy\CommonPasswords;
use PHPdot\Password\Policy\WeakPattern;
use PHPdot\Password\Tests\Support\FakeContainer;
use PHPdot\Password\Tests\Support\RecordingTracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PasswordPolicyTest extends TestCase
{
    private const string BREACHED = 'breached-in-2019';

    /**
     * @return array<string, array{string, PasswordProblem|null}>
     */
    public static function passwords(): array
    {
        return [
            'nothing' => ['', PasswordProblem::TOO_SHORT],
            'nine characters' => ['abcdefghi', PasswordProblem::TOO_SHORT],
            'ten characters' => ['xk4mv9qz2p', null],
            'ten characters of several bytes each' => ['كلمةسرقوية٢', null],
            'the byte ceiling' => [str_repeat('xk4mv9qz', 128), null],
            'one byte over the ceiling' => [str_repeat('xk4mv9qz', 128) . 'a', PasswordProblem::TOO_LONG],
            'one character repeated' => ['aaaaaaaaaa', PasswordProblem::WEAK],
            'one character of several bytes repeated' => [str_repeat('ك', 10), PasswordProblem::WEAK],
            'a keyboard row' => ['qwertyuiop', PasswordProblem::WEAK],
            'a keyboard row in another case' => ['QwertyUiop', PasswordProblem::WEAK],
            'the digits in order' => ['1234567890', PasswordProblem::WEAK],
            'the digits backwards' => ['0987654321', PasswordProblem::WEAK],
            'the alphabet' => ['abcdefghij', PasswordProblem::WEAK],
            'two sequences' => ['1234abcdef', PasswordProblem::WEAK],
            'a keyboard row then digits' => ['qwerty123456', PasswordProblem::WEAK],
            'a short piece repeated' => ['abababababab', PasswordProblem::WEAK],
            'a common password' => ['homelesspa', PasswordProblem::COMMON],
            'a common password in another case' => ['Passer2009', PasswordProblem::COMMON],
            'a common password that is no pattern' => ['1q2w3e4r5t', PasswordProblem::COMMON],
            'a long passphrase' => ['correct horse battery', null],
            'a password known from a breach' => [self::BREACHED, PasswordProblem::BREACHED],
        ];
    }

    #[Test]
    #[DataProvider('passwords')]
    public function aPasswordIsJudged(string $password, PasswordProblem|null $expected): void
    {
        self::assertSame($expected, $this->policy(new FakeBreachLookup([self::BREACHED]))->check($password));
    }

    #[Test]
    public function aPasswordBuiltOnTheSiteOrThePersonIsRefused(): void
    {
        $policy = $this->policy(new FakeBreachLookup(), new PasswordConfig(siteWords: ['net5', 'netfive']));
        $about = ['ada.king@example.test', 'Ada Lovelace'];

        foreach (['my-net5-password', 'NET5 forever and ever', 'ｎｅｔ５ is fullwidth', 'N.e.t.5 with dots!', 'lovelace-river-91', 'adaking-garden-7', 'ada.king1234567'] as $built) {
            self::assertSame(PasswordProblem::PERSONAL, $policy->check($built, $about), $built);
        }

        foreach (['amber lattice voyage 53', 'ada-is-only-three-letters'] as $fine) {
            self::assertNull($policy->check($fine, $about), $fine . ' is not built on the person');
        }

        self::assertSame(PasswordProblem::PERSONAL, $policy->check('José2024!!', ['someone@example.test', 'José Ramos']), 'a name with an accent counts whole');
        self::assertSame(PasswordProblem::PERSONAL, $policy->check("someone\xffwrote this", ['someone@example.test', 'Grace Hopper']), 'bytes that are not UTF-8 never slip past the rule');
        self::assertSame(PasswordProblem::PERSONAL, $policy->check('محمود-2026-بيت', ['someone@example.test', 'محمود حسن']), 'a name in another script counts too');
    }

    #[Test]
    public function whatThePersonNeverChoseIsLeftOutByTheCaller(): void
    {
        $policy = $this->policy(new FakeBreachLookup());

        self::assertSame(PasswordProblem::PERSONAL, $policy->check('k3vq9zmp-is-in-the-name', ['u-k3vq9zmp']));
        self::assertNull($policy->check('k3vq9zmp-is-in-the-name', []), 'a generated username means nothing in a password');
    }

    #[Test]
    public function withoutSiteWordsOrAnythingAboutThePersonNothingIsPersonal(): void
    {
        self::assertNull($this->policy(new FakeBreachLookup())->check('my-net5-password'));
    }

    #[Test]
    public function theBreachLookupIsAskedOnlyAboutAPasswordThatPassedEveryOtherRule(): void
    {
        $breaches = new FakeBreachLookup();
        $policy = $this->policy($breaches, new PasswordConfig(siteWords: ['net5']));

        foreach (['', 'abcdefghi', str_repeat('xk4mv9qz', 129), 'qwertyuiop', 'homelesspa', 'my-net5-password'] as $refused) {
            self::assertNotNull($policy->check($refused));
        }

        self::assertSame([], $breaches->asked);

        $policy->check('correct horse battery');

        self::assertSame(['correct horse battery'], $breaches->asked);
    }

    #[Test]
    public function aLookupThatCannotAnswerLetsThePasswordThroughAndSaysSoInTheLog(): void
    {
        $tracer = new RecordingTracer();
        $policy = new PasswordPolicy(new PasswordConfig(), new FakeBreachLookup([self::BREACHED], away: true), new FakeContainer([TracerInterface::class => $tracer]));

        self::assertNull($policy->check(self::BREACHED));
        self::assertSame(['password.breach_lookup_unanswered'], array_column($tracer->logs, 'message'));
        self::assertStringNotContainsString(self::BREACHED, (string) json_encode($tracer->logs));
    }

    #[Test]
    public function withoutATracerAnUnansweredLookupIsStillLetThrough(): void
    {
        self::assertNull($this->policy(new FakeBreachLookup([self::BREACHED], away: true))->check(self::BREACHED));
        self::assertNull(new PasswordPolicy(new PasswordConfig(), new FakeBreachLookup(away: true), new FakeContainer())->check(self::BREACHED));
    }

    #[Test]
    public function theWholeListShipsAndIsCutToTheShortestAcceptedLength(): void
    {
        self::assertSame(97745, CommonPasswords::count(1));
        self::assertSame(9126, CommonPasswords::count(10), 'what an application kept by hand for a length of ten');
        self::assertGreaterThan(CommonPasswords::count(10), CommonPasswords::count(8));
        self::assertTrue(CommonPasswords::has('password1', 8));
        self::assertTrue(CommonPasswords::has('PassWord1', 8));
        self::assertFalse(CommonPasswords::has('password1', 10));
        self::assertFalse(CommonPasswords::has('correct horse battery', 8));
    }

    #[Test]
    public function aShorterMinimumLetsNoCommonPasswordThrough(): void
    {
        $policy = $this->policy(new FakeBreachLookup(), new PasswordConfig(minLength: 8));

        self::assertSame(PasswordProblem::COMMON, $policy->check('password1'));
        self::assertSame(PasswordProblem::COMMON, $policy->check('iloveyou1'));
        self::assertNull($policy->check('xk4mv9qz'));
    }

    #[Test]
    public function everyListedPasswordIsLowerCaseAndListedOnce(): void
    {
        $lines = file(CommonPasswords::FILE, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        self::assertCount(97745, $lines);
        self::assertCount(97745, array_unique($lines));

        foreach ($lines as $listed) {
            self::assertSame(mb_strtolower($listed), $listed);
            self::assertNotSame('', $listed);
        }
    }

    #[Test]
    public function aPatternIsWeakAndAnOrdinaryPasswordIsNot(): void
    {
        foreach (['aaaaaaaaaa', '1111111111', 'abababab', 'abcabcabcabc', '123123123', 'abcdefghijkl', 'zyxwvutsrq', '9876543210', 'asdfghjkl', 'lkjhgfdsa', 'zxcvbnmzxcvbnm', 'aaaabbbbcccc', '1234qwer', 'ABCDEFGH', 'абвгдежз'] as $weak) {
            self::assertTrue(WeakPattern::matches($weak), $weak);
        }

        foreach (['', 'a', 'correct horse battery', 'xk4mv9qz2p', 'password1234', '1234password', 'abc1def2gh', 'abcXYZ', 'qwe123asd', 'ab', 'abc', 'a1b2c3d4e5', 'tr0ub4dor&3'] as $fine) {
            self::assertFalse(WeakPattern::matches($fine), $fine);
        }
    }

    private function policy(FakeBreachLookup $breaches, PasswordConfig|null $config = null): PasswordPolicy
    {
        return new PasswordPolicy($config ?? new PasswordConfig(), $breaches, null);
    }
}
