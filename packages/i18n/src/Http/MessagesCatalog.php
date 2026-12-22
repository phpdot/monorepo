<?php

declare(strict_types=1);

/**
 * Serves one language's messages to the browser as a script: /i18n/{lang}-{hash}.js, named phpdot:i18n.
 * The language is part of the address, so the same address always means the same words, and
 * the hash is of the content, so the script can be cached for good.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\I18n\Http;

use PHPdot\Contracts\I18n\LanguagesInterface;
use PHPdot\I18n\Exception\TranslationException;
use PHPdot\I18n\Loader\LoaderInterface;
use PHPdot\Routing\Attribute\Routes;
use PHPdot\Routing\Contract\RouteProviderInterface;
use PHPdot\Routing\Router;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

#[Routes(priority: 900)]
final class MessagesCatalog implements RouteProviderInterface
{
    public const string NAME = 'phpdot:i18n';

    private const string PATTERN = 'phpdot_i18n_js';

    /**
     * @var array<string, string>
     */
    private array $scripts = [];

    public function __construct(
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
        private readonly LoaderInterface $catalogs,
        private readonly ContainerInterface $container,
    ) {}

    public function routes(Router $router): void
    {
        $router->addPattern(self::PATTERN, '[A-Za-z]{1,8}(?:[-_][A-Za-z0-9]{1,8})*-[0-9a-f]{16}\.js');
        $router->addRoute('GET', '/i18n/{file:' . self::PATTERN . '}', fn(ServerRequestInterface $request, string $file): ResponseInterface => $this->answer($file))
            ->name(self::NAME)
            ->default('file', fn(array $given): string => $this->file($this->language((string) ($given['lang'] ?? ''))));
    }

    /**
     * The script under the address it is asked for. Only the current address of a supported
     * language may be kept; an unsupported language or an older hash gets a script that is
     * not kept, so made-up addresses cannot fill a cache and an old page keeps working.
     */
    private function answer(string $file): ResponseInterface
    {
        $language = $this->language(substr($file, 0, (int) strrpos($file, '-')));

        return $this->responses->createResponse(200)
            ->withHeader('Content-Type', 'application/javascript; charset=UTF-8')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', $file === $this->file($language) ? 'public, max-age=31536000, immutable' : 'no-store')
            ->withBody($this->streams->createStream($this->script($language)));
    }

    /**
     * The supported language a tag names (ar_JO, ar-JO, AR → ar); the default language otherwise.
     */
    private function language(string $tag): string
    {
        $wanted = strtolower(preg_split('/[-_]/', $tag, 2)[0] ?? $tag);
        $languages = $this->languages();

        foreach ($languages->supported() as $supported) {
            if (strtolower($supported) === $wanted) {
                return $supported;
            }
        }

        return $languages->default();
    }

    /**
     * The language list of the request being answered, asked for on every answer: the catalog lives as long as the
     * worker, and a list kept from one request would outlive it.
     */
    private function languages(): LanguagesInterface
    {
        $languages = $this->container->get(LanguagesInterface::class);

        return $languages instanceof LanguagesInterface ? $languages : throw new TranslationException('The container entry ' . LanguagesInterface::class . ' is not a language list.');
    }

    private function file(string $language): string
    {
        return $language . '-' . substr(hash('sha256', $this->script($language)), 0, 16) . '.js';
    }

    /**
     * The language's messages laid over the default language's, so a key missing from a
     * translation shows the default text, never the raw key. Built once per language and default per worker.
     */
    private function script(string $language): string
    {
        $default = $this->languages()->default();

        if (isset($this->scripts[$default . ':' . $language])) {
            return $this->scripts[$default . ':' . $language];
        }

        $messages = $this->catalogs->loadAll($default);

        if ($language !== $default) {
            $messages = array_merge($messages, $this->catalogs->loadAll($language));
        }

        ksort($messages);

        return $this->scripts[$default . ':' . $language] = 'window.phpdot=window.phpdot||{};window.phpdot.i18n='
            . json_encode($messages, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP)
            . ';';
    }
}
