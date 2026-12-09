<?php

declare(strict_types=1);

/**
 * The policy as validator rules, each problem under the application's own error.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Tests\Unit;

use PHPdot\Error\ErrorBagFactory;
use PHPdot\Password\Breach\FakeBreachLookup;
use PHPdot\Password\Config\PasswordConfig;
use PHPdot\Password\PasswordPolicy;
use PHPdot\Password\PasswordProblem;
use PHPdot\Password\Tests\Support\PasswordErrors;
use PHPdot\Password\Validation\PasswordRules;
use PHPdot\Validator\ValidatorFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PasswordRulesTest extends TestCase
{
    private const array ERRORS = [
        PasswordProblem::TOO_SHORT->value => PasswordErrors::TOO_SHORT,
        PasswordProblem::TOO_LONG->value => PasswordErrors::TOO_LONG,
        PasswordProblem::WEAK->value => PasswordErrors::WEAK,
        PasswordProblem::COMMON->value => PasswordErrors::COMMON,
        PasswordProblem::PERSONAL->value => PasswordErrors::PERSONAL,
        PasswordProblem::BREACHED->value => PasswordErrors::BREACHED,
    ];

    #[Test]
    public function eachProblemIsReportedUnderTheApplicationsError(): void
    {
        $breaches = new FakeBreachLookup(['breached-in-2019']);

        foreach ([
            'abcdefghi' => [PasswordErrors::TOO_SHORT],
            'qwertyuiop' => [PasswordErrors::WEAK],
            'homelesspa' => [PasswordErrors::COMMON],
            'lovelace-river-91' => [PasswordErrors::PERSONAL],
            'breached-in-2019' => [PasswordErrors::BREACHED],
            'correct horse battery' => [],
        ] as $password => $expected) {
            self::assertSame(
                array_map(static fn(PasswordErrors $error): string => $error->getCode(), $expected),
                $this->codes((string) $password, $breaches, self::ERRORS, ['Ada Lovelace']),
                (string) $password,
            );
        }
    }

    #[Test]
    public function aPasswordIsJudgedOnceHoweverManyRulesAsk(): void
    {
        $breaches = new FakeBreachLookup();

        $this->codes('correct horse battery', $breaches, self::ERRORS);

        self::assertSame(['correct horse battery'], $breaches->asked);
    }

    #[Test]
    public function aProblemWithoutAnErrorIsNotARule(): void
    {
        $onlyLength = [PasswordProblem::TOO_SHORT->value => PasswordErrors::TOO_SHORT];

        self::assertCount(2, PasswordRules::for($this->policy(new FakeBreachLookup()), $onlyLength));
        self::assertSame([], $this->codes('qwertyuiop', new FakeBreachLookup(), $onlyLength));
        self::assertSame([PasswordErrors::TOO_SHORT->getCode()], $this->codes('short', new FakeBreachLookup(), $onlyLength));
    }

    #[Test]
    public function whatIsNotTextIsTooShort(): void
    {
        $judged = new ValidatorFactory(new ErrorBagFactory())->create()->validate(
            ['password' => ['an', 'array']],
            ['password' => PasswordRules::for($this->policy(new FakeBreachLookup()), self::ERRORS)],
        );

        self::assertSame([PasswordErrors::TOO_SHORT->getCode()], $judged->codes());
    }

    /**
     * @param array<string, PasswordErrors> $errors
     * @param list<string> $about
     *
     * @return list<string>
     */
    private function codes(string $password, FakeBreachLookup $breaches, array $errors, array $about = []): array
    {
        return array_values(new ValidatorFactory(new ErrorBagFactory())->create()->validate(
            ['password' => $password],
            ['password' => PasswordRules::for($this->policy($breaches), $errors, $about)],
        )->codes());
    }

    private function policy(FakeBreachLookup $breaches): PasswordPolicy
    {
        return new PasswordPolicy(new PasswordConfig(), $breaches, null);
    }
}
