<?php

declare(strict_types=1);

/**
 * The policy as validator rules: one rule for each problem the application gave an error to,
 * in the policy's order, stopping at the first. The password is judged once however many
 * rules ask.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Validation;

use PHPdot\Error\ErrorCodeInterface;
use PHPdot\Password\PasswordPolicy;
use PHPdot\Password\PasswordProblem;
use PHPdot\Validator\Contract\RuleInterface;
use PHPdot\Validator\Rule\Bail;
use PHPdot\Validator\Rule\ClosureRule;

final class PasswordRules
{
    /**
     * @param PasswordPolicy $policy
     * @param array<string, ErrorCodeInterface> $errors The application's error for each problem, by PasswordProblem value
     * @param list<string> $about What is known about the person
     *
     * @return list<RuleInterface>
     */
    public static function for(PasswordPolicy $policy, array $errors, array $about = []): array
    {
        $judged = [];
        $judge = static function (mixed $value) use ($policy, $about, &$judged): PasswordProblem|null {
            $password = is_string($value) ? $value : '';
            $key = hash('sha256', $password);

            if (!array_key_exists($key, $judged)) {
                $judged = [$key => $policy->check($password, $about)];
            }

            return $judged[$key];
        };

        $rules = [new Bail()];

        foreach (PasswordProblem::cases() as $problem) {
            $error = $errors[$problem->value] ?? null;

            if ($error !== null) {
                $rules[] = new ClosureRule(static fn(mixed $value): bool => $judge($value) !== $problem)->withError($error);
            }
        }

        return $rules;
    }
}
