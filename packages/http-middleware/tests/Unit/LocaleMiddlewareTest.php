<?php

declare(strict_types=1);

/**
 * LocaleMiddleware asks its resolvers in order and sets the first supported language, once.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Unit;

use PHPdot\Contracts\I18n\LocaleResolverInterface;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\HttpMiddleware\Locale\AcceptLanguage;
use PHPdot\HttpMiddleware\LocaleMiddleware;
use PHPdot\HttpMiddleware\Tests\Support\FixedLocale;
use PHPdot\HttpMiddleware\Tests\Support\Speaker;
use PHPdot\HttpMiddleware\Tests\Support\StatusHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LocaleMiddlewareTest extends TestCase
{
    #[Test]
    public function theFirstResolverWithASupportedLanguageWins(): void
    {
        $later = new FixedLocale('en');

        self::assertSame(['ar'], $this->told(['en', 'ar'], [new FixedLocale(null), new FixedLocale('ar'), $later]));
        self::assertSame(0, $later->asked);
    }

    #[Test]
    public function anUnsupportedFindingMovesOnToTheNextResolver(): void
    {
        self::assertSame(['ar'], $this->told(['en', 'ar'], [new FixedLocale('fr'), new FixedLocale('ar')]));
    }

    #[Test]
    public function whenNothingIsFoundTheLanguageIsLeftAlone(): void
    {
        self::assertSame([], $this->told(['en', 'ar'], [new FixedLocale(null), new FixedLocale('fr')]));
        self::assertSame([], $this->told(['en', 'ar'], []));
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function findings(): array
    {
        return [
            'a language' => ['ar', 'ar'],
            'a hyphenated region' => ['ar-JO', 'ar'],
            'an underscored region' => ['ar_JO', 'ar'],
            'upper case' => ['AR', 'ar'],
            'empty' => ['', null],
            'not a tag' => ['../../etc', null],
            'a star' => ['*', null],
        ];
    }

    #[Test]
    #[DataProvider('findings')]
    public function aFindingIsNormalisedToASupportedLanguage(string $found, string|null $expected): void
    {
        self::assertSame($expected === null ? [] : [$expected], $this->told(['en', 'ar'], [new FixedLocale($found)]));
    }

    #[Test]
    public function theBrowsersHeaderIsReadAgainstTheSupportedList(): void
    {
        $request = new ServerRequest('GET', '/', ['Accept-Language' => 'fr-FR, ar;q=0.9, en;q=0.8']);

        self::assertSame(['ar'], $this->told(['en', 'ar'], [new AcceptLanguage()], $request));
    }

    #[Test]
    public function aSupportedRegionalCodeIsGivenAsItIsListed(): void
    {
        $request = new ServerRequest('GET', '/', ['Accept-Language' => 'pt']);

        self::assertSame(['pt_BR'], $this->told(['en', 'pt_BR'], [new AcceptLanguage()], $request));
        self::assertSame(['pt_BR'], $this->told(['en', 'pt_BR'], [new FixedLocale('pt-PT')]));
    }

    #[Test]
    public function aProjectResolverAheadOfTheHeaderDecides(): void
    {
        $request = new ServerRequest('GET', '/', ['Accept-Language' => 'ar']);

        self::assertSame(['en'], $this->told(['en', 'ar'], [new FixedLocale('en'), new AcceptLanguage()], $request));
    }

    #[Test]
    public function theRequestGoesOnWhateverWasFound(): void
    {
        $response = new LocaleMiddleware(new Speaker(['en']), [new FixedLocale('zz')])
            ->process(new ServerRequest('GET', '/'), new StatusHandler(new ResponseFactory(), 204));

        self::assertSame(204, $response->getStatusCode());
    }

    /**
     * @param list<string> $supported
     * @param list<LocaleResolverInterface> $resolvers
     *
     * @return list<string>
     */
    private function told(array $supported, array $resolvers, ServerRequest $request = new ServerRequest('GET', '/')): array
    {
        $speaker = new Speaker($supported);

        new LocaleMiddleware($speaker, $resolvers)->process($request, new StatusHandler(new ResponseFactory(), 200));

        return $speaker->told;
    }
}
