<?php

declare(strict_types=1);

/**
 * The English text shipped for every password problem, and nothing beside it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Tests\Unit;

use PHPdot\Password\PasswordProblem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TranslationsTest extends TestCase
{
    #[Test]
    public function everyProblemHasEnglishTextAndNothingElseIsShipped(): void
    {
        $texts = require dirname(__DIR__, 2) . '/translations/en/password.php';

        self::assertIsArray($texts);
        self::assertIsArray($texts['errors'] ?? null);
        self::assertSame(array_map(static fn(PasswordProblem $problem): string => $problem->value, PasswordProblem::cases()), array_keys($texts['errors']));
        self::assertNotContains('', $texts['errors']);
    }
}
