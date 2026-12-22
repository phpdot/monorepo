<?php

declare(strict_types=1);

/**
 * MessagesCatalog serves one language's messages as a script under a content-hashed address.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\I18n\Tests\Unit\Http;

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\I18n\Http\MessagesCatalog;
use PHPdot\I18n\Tests\Fixtures\ArrayLoader;
use PHPdot\I18n\Tests\Fixtures\ChangingLanguages;
use PHPdot\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

final class MessagesCatalogTest extends TestCase
{
    private const string ENGLISH = 'window.phpdot=window.phpdot||{};window.phpdot.i18n={"bye":"Goodbye","hello":"Hello","tag":"\u003C/script\u003E"};';

    private const string ARABIC = 'window.phpdot=window.phpdot||{};window.phpdot.i18n={"bye":"Goodbye","hello":"مرحبا","tag":"\u003C/script\u003E"};';

    private Router $router;

    private ArrayLoader $loader;

    private ChangingLanguages $languages;

    protected function setUp(): void
    {
        $container = new class implements ContainerInterface {
            public function get(string $id): never
            {
                throw new RuntimeException("Nothing here: {$id}");
            }

            public function has(string $id): bool
            {
                return false;
            }
        };
        $this->loader = new ArrayLoader([
            'en' => ['hello' => 'Hello', 'bye' => 'Goodbye', 'tag' => '</script>'],
            'ar' => ['hello' => 'مرحبا'],
        ]);
        $this->router = new Router($container, new ResponseFactory());
        $this->languages = new ChangingLanguages(['en', 'ar']);
        new MessagesCatalog(new ResponseFactory(), new ResponseFactory(), $this->loader, $this->languages)
            ->routes($this->router);
    }

    #[Test]
    public function aLanguageTurnedOnBetweenRequestsIsServedByTheNextOne(): void
    {
        self::assertMatchesRegularExpression('#^/i18n/en-#', $this->router->url('phpdot:i18n', ['lang' => 'fr']));

        $this->languages->supported = ['en', 'ar', 'fr'];

        self::assertMatchesRegularExpression('#^/i18n/fr-[0-9a-f]{16}\.js$#', $this->router->url('phpdot:i18n', ['lang' => 'fr']));
    }

    #[Test]
    public function theLinkNamesTheLanguageAndAHashOfItsWords(): void
    {
        self::assertMatchesRegularExpression('#^/i18n/ar-[0-9a-f]{16}\.js$#', $this->router->url('phpdot:i18n', ['lang' => 'ar']));
        self::assertMatchesRegularExpression('#^/i18n/en-[0-9a-f]{16}\.js$#', $this->router->url('phpdot:i18n', ['lang' => 'en']));
        self::assertNotSame(
            substr($this->router->url('phpdot:i18n', ['lang' => 'ar']), -19),
            substr($this->router->url('phpdot:i18n', ['lang' => 'en']), -19),
        );
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function languages(): array
    {
        return [
            'a region with an underscore' => [['lang' => 'ar_JO'], 'ar'],
            'a region with a hyphen' => [['lang' => 'ar-JO'], 'ar'],
            'upper case' => [['lang' => 'AR'], 'ar'],
            'an unsupported language' => [['lang' => 'fr'], 'en'],
            'not a language' => [['lang' => '../x'], 'en'],
            'no language' => [[], 'en'],
        ];
    }

    /**
     * @param array<string, string> $given
     */
    #[Test]
    #[DataProvider('languages')]
    public function theLinkIsAlwaysForASupportedLanguage(array $given, string $expected): void
    {
        self::assertStringStartsWith("/i18n/{$expected}-", $this->router->url('phpdot:i18n', $given));
    }

    #[Test]
    public function theScriptInstallsTheWordsOverTheDefaultLanguages(): void
    {
        $arabic = $this->get($this->router->url('phpdot:i18n', ['lang' => 'ar']));
        $english = $this->get($this->router->url('phpdot:i18n', ['lang' => 'en']));

        self::assertSame('application/javascript; charset=UTF-8', $arabic->getHeaderLine('Content-Type'));
        self::assertSame(self::ARABIC, (string) $arabic->getBody());
        self::assertSame(self::ENGLISH, (string) $english->getBody());
    }

    #[Test]
    public function theCurrentAddressIsKeptForever(): void
    {
        self::assertSame('public, max-age=31536000, immutable', $this->get($this->router->url('phpdot:i18n', ['lang' => 'ar']))->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function anOlderHashGetsTheCurrentWordsAndIsNotKept(): void
    {
        $older = $this->get('/i18n/ar-0123456789abcdef.js');

        self::assertSame(200, $older->getStatusCode());
        self::assertSame('no-store', $older->getHeaderLine('Cache-Control'));
        self::assertSame(self::ARABIC, (string) $older->getBody());
    }

    #[Test]
    public function anUnsupportedLanguageGetsTheDefaultWordsAndIsNeverKept(): void
    {
        $hash = substr($this->router->url('phpdot:i18n', ['lang' => 'en']), -19);
        $made = $this->get('/i18n/fr-' . $hash);
        $regional = $this->get('/i18n/ar_JO-' . substr($this->router->url('phpdot:i18n', ['lang' => 'ar']), -19));

        self::assertSame(200, $made->getStatusCode());
        self::assertSame('no-store', $made->getHeaderLine('Cache-Control'));
        self::assertSame(self::ENGLISH, (string) $made->getBody());
        self::assertSame('no-store', $regional->getHeaderLine('Cache-Control'));
        self::assertSame(self::ARABIC, (string) $regional->getBody());
    }

    #[Test]
    public function anAddressThatIsNotALanguageAndAHashIsNotServed(): void
    {
        self::assertSame(404, $this->get('/i18n/ar.js')->getStatusCode());
        self::assertSame(404, $this->get('/i18n/ar-latest.js')->getStatusCode());
    }

    #[Test]
    public function eachLanguageIsLoadedOncePerWorker(): void
    {
        $this->get($this->router->url('phpdot:i18n', ['lang' => 'ar']));
        $this->get($this->router->url('phpdot:i18n', ['lang' => 'ar']));
        $this->get('/i18n/ar-0123456789abcdef.js');

        self::assertSame(['en' => 1, 'ar' => 1], $this->loader->loads);
    }

    private function get(string $path): ResponseInterface
    {
        return $this->router->handle(new ServerRequest('GET', $path));
    }
}
