<?php

declare(strict_types=1);

/**
 * AcceptLanguage picks the supported language a browser likes most, honouring quality values.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Unit\Locale;

use PHPdot\Http\Message\ServerRequest;
use PHPdot\HttpMiddleware\Locale\AcceptLanguage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AcceptLanguageTest extends TestCase
{
    /**
     * @return array<string, array{string, list<string>, string|null}>
     */
    public static function headers(): array
    {
        return [
            'the first supported one, not the first one' => ['fr-FR, ar;q=0.9, en;q=0.8', ['en', 'ar'], 'ar'],
            'quality beats order' => ['en;q=0.5, ar;q=0.9', ['en', 'ar'], 'ar'],
            'no quality means the most wanted' => ['en;q=0.9, ar', ['en', 'ar'], 'ar'],
            'a tie keeps the written order' => ['ar, en', ['en', 'ar'], 'ar'],
            'a region falls back to its language' => ['ar-JO', ['en', 'ar'], 'ar'],
            'letter case does not matter' => ['AR-jo', ['en', 'ar'], 'ar'],
            'a refused language is never chosen' => ['ar;q=0, en;q=0.1', ['ar', 'en'], 'en'],
            'only refused languages' => ['ar;q=0', ['ar'], null],
            'a star takes the first supported' => ['*', ['en', 'ar'], 'en'],
            'a star skips what was named' => ['en;q=0.1, *;q=0.5', ['en', 'ar'], 'ar'],
            'a star skips what was refused' => ['en;q=0, *', ['en', 'ar'], 'ar'],
            'a star with everything named' => ['en;q=0, ar;q=0, *', ['en', 'ar'], null],
            'nothing supported' => ['fr, de', ['en', 'ar'], null],
            'no header' => ['', ['en', 'ar'], null],
            'spaces around everything' => [' fr ; q=0.9 ,  ar ; q=0.8 ', ['ar'], 'ar'],
            'a malformed entry is skipped' => ['<script>, ar;q=abc, en;q=0.3', ['ar', 'en'], 'en'],
            'a quality above one is malformed' => ['ar;q=5, en;q=0.2', ['ar', 'en'], 'en'],
            'a supported region is matched by language' => ['pt', ['en', 'pt_BR'], 'pt_BR'],
            'the first mention of a tag counts' => ['ar;q=0.1, en;q=0.5, ar;q=0.9', ['ar', 'en'], 'en'],
        ];
    }

    /**
     * @param list<string> $supported
     */
    #[Test]
    #[DataProvider('headers')]
    public function itPicksTheSupportedLanguageTheBrowserLikesMost(string $header, array $supported, string|null $expected): void
    {
        $request = new ServerRequest('GET', '/', $header === '' ? [] : ['Accept-Language' => $header]);

        self::assertSame($expected, new AcceptLanguage()->preferred($request, $supported));
    }

    #[Test]
    public function asAPlainResolverItNamesTheMostWantedTag(): void
    {
        $resolver = new AcceptLanguage();

        self::assertSame('fr-FR', $resolver->resolve(new ServerRequest('GET', '/', ['Accept-Language' => 'ar;q=0.9, fr-FR'])));
        self::assertSame('ar', $resolver->resolve(new ServerRequest('GET', '/', ['Accept-Language' => '*, ar;q=0.9'])));
        self::assertNull($resolver->resolve(new ServerRequest('GET', '/', ['Accept-Language' => '*'])));
        self::assertNull($resolver->resolve(new ServerRequest('GET', '/')));
    }
}
