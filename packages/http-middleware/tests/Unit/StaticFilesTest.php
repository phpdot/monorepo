<?php

declare(strict_types=1);

/**
 * StaticFiles serves the mapped folders and files with their headers, and answers a plain 404 for anything else under them.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Unit;

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\HttpMiddleware\Exception\InvalidStaticPathException;
use PHPdot\HttpMiddleware\StaticFiles;
use PHPdot\HttpMiddleware\Tests\Support\StatusHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class StaticFilesTest extends TestCase
{
    private const array FILES = [
        '/build/css/site-abc123.css' => 'body{}',
        '/build/site.js.map' => '{}',
        '/build/manifest.json' => '{}',
        '/build/font.woff' => 'woff',
        '/build/notes.php' => '<?php',
        '/img/logo.svg' => '<svg/>',
        '/img/mail/header.png' => 'png',
        '/favicon.svg' => '<svg/>',
        '/secret.css' => 'outside',
    ];

    private const array MAP = [
        '/img/mail' => ['Cross-Origin-Resource-Policy' => 'cross-origin'],
        '/build' => ['Cache-Control' => 'public, max-age=31536000, immutable'],
        '/img' => ['Cache-Control' => 'public, max-age=86400'],
        '/favicon.svg' => [],
    ];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/phpdot-static-' . bin2hex(random_bytes(6));

        foreach (self::FILES as $path => $contents) {
            if (!is_dir(dirname($this->root . $path))) {
                mkdir(dirname($this->root . $path), 0o700, true);
            }

            file_put_contents($this->root . $path, $contents);
        }
    }

    protected function tearDown(): void
    {
        foreach (array_keys(self::FILES) as $path) {
            unlink($this->root . $path);
        }

        foreach (['/build/css', '/build', '/img/mail', '/img', ''] as $folder) {
            rmdir($this->root . $folder);
        }
    }

    #[Test]
    public function aFileIsServedWithItsTypeItsLengthAndTheHeadersOfItsFolder(): void
    {
        $built = $this->ask('GET', '/build/css/site-abc123.css');

        self::assertSame(200, $built->getStatusCode());
        self::assertSame('text/css; charset=utf-8', $built->getHeaderLine('Content-Type'));
        self::assertSame('public, max-age=31536000, immutable', $built->getHeaderLine('Cache-Control'));
        self::assertSame('6', $built->getHeaderLine('Content-Length'));
        self::assertSame('body{}', (string) $built->getBody());
    }

    #[Test]
    public function everyFileIsServedWithNosniffAndAnEtag(): void
    {
        $image = $this->ask('GET', '/img/logo.svg');

        self::assertSame('nosniff', $image->getHeaderLine('X-Content-Type-Options'));
        self::assertMatchesRegularExpression('/^"[0-9a-f]+-[0-9a-f]+"$/', $image->getHeaderLine('ETag'));
    }

    #[Test]
    public function anEntryWithoutCacheControlIsRevalidatedEveryTime(): void
    {
        $icon = $this->ask('GET', '/favicon.svg');

        self::assertSame(200, $icon->getStatusCode());
        self::assertSame('image/svg+xml', $icon->getHeaderLine('Content-Type'));
        self::assertSame('no-cache', $icon->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function aChildFolderInheritsItsParentsHeadersAndAddsItsOwn(): void
    {
        $mailed = $this->ask('GET', '/img/mail/header.png');
        $plain = $this->ask('GET', '/img/logo.svg');

        self::assertSame('public, max-age=86400', $mailed->getHeaderLine('Cache-Control'));
        self::assertSame('cross-origin', $mailed->getHeaderLine('Cross-Origin-Resource-Policy'));
        self::assertFalse($plain->hasHeader('Cross-Origin-Resource-Policy'));
    }

    #[Test]
    public function aChildFolderOverridesTheSameHeaderOfItsParentWhateverTheOrderOrCase(): void
    {
        $map = [
            '/img/mail' => ['cache-control' => 'no-cache'],
            '/img' => ['Cache-Control' => 'public, max-age=86400'],
        ];

        self::assertSame(['no-cache'], $this->ask('GET', '/img/mail/header.png', map: $map)->getHeader('Cache-Control'));
        self::assertSame(['no-cache'], $this->ask('GET', '/img/mail/header.png', map: array_reverse($map, true))->getHeader('Cache-Control'));
    }

    #[Test]
    public function aKnownEtagIsAnsweredNotModifiedWithTheHeadersAndNoBody(): void
    {
        $tag = $this->ask('GET', '/build/css/site-abc123.css')->getHeaderLine('ETag');

        foreach ([$tag, 'W/' . $tag, '"other", ' . $tag] as $sent) {
            $again = $this->ask('GET', '/build/css/site-abc123.css', $sent);

            self::assertSame(304, $again->getStatusCode());
            self::assertSame($tag, $again->getHeaderLine('ETag'));
            self::assertSame('public, max-age=31536000, immutable', $again->getHeaderLine('Cache-Control'));
            self::assertSame('', (string) $again->getBody());
        }

        self::assertSame(200, $this->ask('GET', '/build/css/site-abc123.css', '"stale"')->getStatusCode());
    }

    #[Test]
    public function aHeadRequestGetsTheHeadersAndNoBody(): void
    {
        $head = $this->ask('HEAD', '/build/css/site-abc123.css');

        self::assertSame(200, $head->getStatusCode());
        self::assertSame('6', $head->getHeaderLine('Content-Length'));
        self::assertSame('', (string) $head->getBody());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function served(): array
    {
        return [
            'a source map' => ['/build/site.js.map', 'application/json; charset=utf-8'],
            'json' => ['/build/manifest.json', 'application/json; charset=utf-8'],
            'a woff font' => ['/build/font.woff', 'font/woff'],
            'a png' => ['/img/mail/header.png', 'image/png'],
        ];
    }

    #[Test]
    #[DataProvider('served')]
    public function eachKindIsServedWithItsType(string $path, string $type): void
    {
        self::assertSame($type, $this->ask('GET', $path)->getHeaderLine('Content-Type'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function passedOn(): array
    {
        return [
            'a page' => ['/signin'],
            'a path that only starts like a folder' => ['/building'],
            'a path that only starts like a file' => ['/favicon.svg.bak'],
            'a file outside every entry' => ['/secret.css'],
            'the root' => ['/'],
        ];
    }

    #[Test]
    #[DataProvider('passedOn')]
    public function aPathOutsideTheMapGoesToTheNextHandler(string $path): void
    {
        self::assertSame(418, $this->ask('GET', $path)->getStatusCode());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refused(): array
    {
        return [
            'a file that is not there' => ['GET', '/build/css/missing.css'],
            'a kind that is not served' => ['GET', '/build/notes.php'],
            'a climb out of the folder' => ['GET', '/build/../secret.css'],
            'the same climb, encoded' => ['GET', '/build/%2e%2e/secret.css'],
            'a climb out of the root' => ['GET', '/img/../../../../etc/hosts'],
            'a climb from a child into its parent' => ['GET', '/img/mail/../logo.svg'],
            'a dot segment into a child entry' => ['GET', '/img/./mail/header.png'],
            'an empty segment into a child entry' => ['GET', '/img//mail/header.png'],
            'a detour that comes back' => ['GET', '/img/mail/../mail/header.png'],
            'a folder' => ['GET', '/build/css'],
            'a write' => ['POST', '/build/css/site-abc123.css'],
            'a write to a single file' => ['DELETE', '/favicon.svg'],
            'a name cut short' => ['GET', '/build/css/site-abc123.css%00.png'],
        ];
    }

    #[Test]
    #[DataProvider('refused')]
    public function anythingElseUnderTheMapIsAPlainNotFound(string $method, string $path): void
    {
        $answer = $this->ask($method, $path);

        self::assertSame(404, $answer->getStatusCode());
        self::assertSame('Not Found', (string) $answer->getBody());
        self::assertSame('text/plain; charset=utf-8', $answer->getHeaderLine('Content-Type'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badEntries(): array
    {
        return ['the whole root' => ['/'], 'empty' => [''], 'no leading slash' => ['build'], 'a climb' => ['/build/../img']];
    }

    #[Test]
    #[DataProvider('badEntries')]
    public function anEntryThatIsNotAPathUnderTheRootIsRefused(string $entry): void
    {
        $this->expectException(InvalidStaticPathException::class);

        new StaticFiles($this->root, [$entry => []], new ResponseFactory());
    }

    #[Test]
    public function aTrailingSlashOnAnEntryMakesNoDifference(): void
    {
        self::assertSame(200, $this->ask('GET', '/img/logo.svg', map: ['/img/' => []])->getStatusCode());
    }

    /**
     * @param array<string, array<string, string>> $map
     */
    private function ask(string $method, string $path, string $tag = '', array $map = self::MAP): ResponseInterface
    {
        $factory = new ResponseFactory();
        $request = new ServerRequest($method, $path);

        return new StaticFiles($this->root, $map, $factory)->process(
            $tag === '' ? $request : $request->withHeader('If-None-Match', $tag),
            new StatusHandler($factory, 418),
        );
    }
}
