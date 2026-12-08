<?php

declare(strict_types=1);

/**
 * The Content-Security-Policy, strict by default; each method widens one directive and says when that is needed.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Security;

use PHPdot\HttpMiddleware\Exception\InvalidCspSourceException;

final class Csp
{
    /**
     * A source that becomes wss:// plus the host the request was made to: a page's own WebSocket.
     */
    public const string SAME_HOST_WSS = 'wss://{host}';

    private const array STRICT = [
        'default-src' => ["'self'"],
        'script-src' => ["'self'"],
        'style-src' => ["'self'", "'unsafe-inline'"],
        'img-src' => ["'self'", 'data:'],
        'font-src' => ["'self'", 'data:'],
        'connect-src' => ["'self'"],
        'media-src' => null,
        'frame-src' => null,
        'worker-src' => null,
        'object-src' => ["'none'"],
        'base-uri' => ["'none'"],
        'form-action' => ["'self'"],
        'frame-ancestors' => ["'none'"],
    ];

    /**
     * @var array<string, list<string>>
     */
    private array $added = [];

    private bool $nonce = false;

    /**
     * Where scripts may load from besides this site. Needed for a script served by another origin, such as a CDN.
     */
    public function scripts(string ...$sources): self
    {
        return $this->add('script-src', $sources);
    }

    /**
     * Where stylesheets may load from besides this site. Needed for a stylesheet or font CSS on another origin.
     */
    public function styles(string ...$sources): self
    {
        return $this->add('style-src', $sources);
    }

    /**
     * Where images may load from besides this site and data: URLs. Needed for avatars or uploads on another host,
     * blob: previews, or any https: image in user content.
     */
    public function images(string ...$sources): self
    {
        return $this->add('img-src', $sources);
    }

    /**
     * Where fonts may load from besides this site and data: URLs. Needed for a font host.
     */
    public function fonts(string ...$sources): self
    {
        return $this->add('font-src', $sources);
    }

    /**
     * Where scripts may connect to (fetch, WebSocket, EventSource) besides this site. Needed for an API on
     * another origin, or Csp::SAME_HOST_WSS for the page's own WebSocket.
     */
    public function connect(string ...$sources): self
    {
        return $this->add('connect-src', $sources);
    }

    /**
     * Where audio and video may load from, this site included. Needed for blob: playback of a fetched file.
     */
    public function media(string ...$sources): self
    {
        return $this->add('media-src', $sources);
    }

    /**
     * What may be shown in a frame, this site included. Needed for a blob: document preview or an embedded widget.
     */
    public function frames(string ...$sources): self
    {
        return $this->add('frame-src', $sources);
    }

    /**
     * Where workers may load from, this site included. Needed for a worker started from a blob: URL.
     */
    public function workers(string ...$sources): self
    {
        return $this->add('worker-src', $sources);
    }

    /**
     * Where forms may post besides this site. Add an OAuth provider here when a form posts to its sign-in page.
     */
    public function forms(string ...$sources): self
    {
        return $this->add('form-action', $sources);
    }

    /**
     * Lets inline scripts that carry the request's nonce run. Needed for an inline script tag in a template.
     */
    public function nonce(bool $nonce = true): self
    {
        $this->nonce = $nonce;

        return $this;
    }

    public function usesNonce(): bool
    {
        return $this->nonce;
    }

    /**
     * @param string $host The host the request was made to; a source that needs it is left out when it is empty
     * @param string|null $nonce The request's nonce, when the policy uses one
     */
    public function render(string $host, string|null $nonce): string
    {
        $directives = [];

        foreach (self::STRICT as $name => $strict) {
            $sources = [...($strict ?? ["'self'"]), ...($this->added[$name] ?? [])];

            if ($strict === null && !isset($this->added[$name])) {
                continue;
            }

            if ($name === 'script-src' && $this->nonce && $nonce !== null) {
                $sources[] = "'nonce-{$nonce}'";
            }

            $resolved = [];

            foreach ($sources as $source) {
                if ($source !== self::SAME_HOST_WSS) {
                    $resolved[] = $source;
                } elseif ($host !== '') {
                    $resolved[] = "wss://{$host}";
                }
            }

            $directives[] = $name . ' ' . implode(' ', array_values(array_unique($resolved)));
        }

        return implode('; ', $directives);
    }

    /**
     * @param array<array-key, string> $sources
     *
     * @throws InvalidCspSourceException When a source is empty or would end its directive.
     */
    private function add(string $directive, array $sources): self
    {
        foreach ($sources as $source) {
            if ($source === '' || preg_match('/[\s;,]/', $source) === 1) {
                throw InvalidCspSourceException::source($source);
            }

            $this->added[$directive][] = $source;
        }

        $this->added[$directive] ??= [];

        return $this;
    }
}
