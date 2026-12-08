<?php

declare(strict_types=1);

/**
 * Serves the files of the mapped folders, and single mapped files, each with the headers its entry gives it.
 * Anything else asked under a mapped path is a plain 404; every other path goes to the next handler.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware;

use PHPdot\HttpMiddleware\Exception\InvalidStaticPathException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class StaticFiles implements MiddlewareInterface
{
    private const array TYPES = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'map' => 'application/json; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
        'woff2' => 'font/woff2',
        'woff' => 'font/woff',
    ];

    private const array DEFAULTS = ['Cache-Control' => 'no-cache', 'X-Content-Type-Options' => 'nosniff'];

    /**
     * @var array<string, array<string, string>>
     */
    private array $entries;

    /**
     * @param string $root Directory the entries are under
     * @param array<string, array<string, string>> $entries Folder or file path from '/', to the headers its files get.
     *                                                      A folder inherits the headers of the folders above it.
     * @param ResponseFactoryInterface $responses Creates the responses
     *
     * @throws InvalidStaticPathException When an entry is not a path under the root.
     */
    public function __construct(
        private string $root,
        array $entries,
        private ResponseFactoryInterface $responses,
    ) {
        $kept = [];

        foreach ($entries as $path => $headers) {
            $path = rtrim($path, '/');

            if (!str_starts_with($path, '/') || str_contains($path, '/../') || str_ends_with($path, '/..')) {
                throw InvalidStaticPathException::entry($path);
            }

            $kept[$path] = $headers;
        }

        uksort($kept, static fn(string $a, string $b): int => strlen($a) <=> strlen($b));

        $this->entries = $kept;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = rawurldecode($request->getUri()->getPath());
        $entry = null;
        $headers = self::DEFAULTS;

        foreach ($this->entries as $candidate => $given) {
            if ($path !== $candidate && !str_starts_with($path, $candidate . '/')) {
                continue;
            }

            $entry = $candidate;
            $headers = $this->override($headers, $given);
        }

        if ($entry === null) {
            return $handler->handle($request);
        }

        $file = $this->file($path, $entry);
        $type = self::TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
        $method = $request->getMethod();

        if ($file === null || $type === null || !in_array($method, ['GET', 'HEAD'], true)) {
            return $this->notFound();
        }

        $tag = sprintf('"%x-%x"', (int) filemtime($file), (int) filesize($file));
        $headers = $this->override($headers, ['ETag' => $tag]);

        foreach (explode(',', $request->getHeaderLine('If-None-Match')) as $known) {
            if (preg_replace('/^W\//', '', trim($known)) === $tag) {
                return $this->respond(304, $headers);
            }
        }

        $body = $method === 'HEAD' ? '' : file_get_contents($file);

        if ($body === false) {
            return $this->notFound();
        }

        $length = $method === 'HEAD' ? (int) filesize($file) : strlen($body);

        return $this->respond(200, $this->override($headers, ['Content-Type' => $type, 'Content-Length' => (string) $length]), $body);
    }

    /**
     * The real file asked for, when it sits inside the entry it was matched to.
     * A path with empty or dot segments is refused: it could reach a file under a deeper entry
     * while being matched, and given headers, by a shallower one.
     */
    private function file(string $path, string $entry): string|null
    {
        if (preg_match('#\0|//|/\.\.?(/|$)#', $path) === 1) {
            return null;
        }

        $within = realpath($this->root . $entry);
        $file = realpath($this->root . $path);

        if ($within === false || $file === false || !is_file($file)) {
            return null;
        }

        return $file === $within || str_starts_with($file, $within . DIRECTORY_SEPARATOR) ? $file : null;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $given
     *
     * @return array<string, string>
     */
    private function override(array $headers, array $given): array
    {
        foreach ($given as $name => $value) {
            foreach (array_keys($headers) as $held) {
                if (strcasecmp($held, $name) === 0) {
                    unset($headers[$held]);
                }
            }

            $headers[$name] = $value;
        }

        return $headers;
    }

    /**
     * @param array<string, string> $headers
     */
    private function respond(int $status, array $headers, string $body = ''): ResponseInterface
    {
        $response = $this->responses->createResponse($status);

        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        if ($body !== '') {
            $response->getBody()->write($body);
        }

        return $response;
    }

    private function notFound(): ResponseInterface
    {
        return $this->respond(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Not Found');
    }
}
