<?php

declare(strict_types=1);

namespace PHPdot\Iam\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class TranslationsTest extends TestCase
{
    #[Test]
    public function everyReasonASignInFailsWithHasEnglishTextAndNothingElseIsShipped(): void
    {
        $texts = require dirname(__DIR__, 2) . '/translations/en/iam.php';
        $reasons = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src')) as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            preg_match_all('/AuthenticationResult::failed\\((.*?)\\)[;,]/s', (string) file_get_contents($file->getPathname()), $calls);

            foreach ($calls[1] as $arguments) {
                preg_match_all("/'([a-z_]+)'/", $arguments, $named);
                $reasons = [...$reasons, ...$named[1]];
            }
        }

        $reasons = array_values(array_unique($reasons));
        sort($reasons);

        self::assertIsArray($texts);
        self::assertIsArray($texts['errors'] ?? null);
        self::assertGreaterThan(15, count($reasons));
        self::assertSame($reasons, array_keys($texts['errors']));
        self::assertNotContains('', $texts['errors']);
    }
}
