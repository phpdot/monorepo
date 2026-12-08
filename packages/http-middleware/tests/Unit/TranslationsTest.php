<?php

declare(strict_types=1);

namespace PHPdot\HttpMiddleware\Tests\Unit;

use PHPdot\HttpMiddleware\Exception\CsrfTokenMismatch;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TranslationsTest extends TestCase
{
    #[Test]
    public function theRefusalOfAStaleFormHasEnglishTextUnderItsErrorCode(): void
    {
        $texts = require dirname(__DIR__, 2) . '/translations/en/http.php';

        self::assertIsArray($texts);
        self::assertIsArray($texts['errors'] ?? null);
        self::assertSame([CsrfTokenMismatch::CODE], array_keys($texts['errors']));
        self::assertNotSame('', $texts['errors'][CsrfTokenMismatch::CODE]);
    }
}
