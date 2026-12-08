<?php

declare(strict_types=1);

/**
 * The security headers a response gets: all on by default, each one configurable or switched off with false.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Security;

use Closure;

final class Headers
{
    private Csp|null $csp;

    private Hsts|null $hsts;

    /**
     * @var array<string, string|null>
     */
    private array $fixed = [
        'X-Frame-Options' => 'DENY',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'same-origin',
        'Cross-Origin-Opener-Policy' => 'same-origin',
        'Cross-Origin-Resource-Policy' => 'same-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
    ];

    private bool $noStore = true;

    public function __construct()
    {
        $this->csp = new Csp();
        $this->hsts = new Hsts();
    }

    /**
     * Content-Security-Policy: what a page may load and run. Strict by default; widen it in the closure.
     *
     * @param (Closure(Csp): mixed)|false $configure
     */
    public function csp(Closure|false $configure): self
    {
        $this->csp = $configure === false ? null : new Csp();

        if ($this->csp !== null && $configure !== false) {
            $configure($this->csp);
        }

        return $this;
    }

    /**
     * Strict-Transport-Security: the browser reaches the site over HTTPS only. One year by default.
     *
     * @param (Closure(Hsts): mixed)|false $configure
     */
    public function hsts(Closure|false $configure): self
    {
        $this->hsts = $configure === false ? null : new Hsts();

        if ($this->hsts !== null && $configure !== false) {
            $configure($this->hsts);
        }

        return $this;
    }

    /**
     * X-Frame-Options: whether another site may show this one in a frame. DENY by default.
     */
    public function frameOptions(string|false $value): self
    {
        return $this->fix('X-Frame-Options', $value);
    }

    /**
     * X-Content-Type-Options: nosniff, so a browser never guesses a type other than the one sent.
     */
    public function contentTypeOptions(bool $nosniff): self
    {
        return $this->fix('X-Content-Type-Options', $nosniff ? 'nosniff' : false);
    }

    /**
     * Referrer-Policy: how much of the address a link out of the site reveals. same-origin by default.
     */
    public function referrerPolicy(string|false $value): self
    {
        return $this->fix('Referrer-Policy', $value);
    }

    /**
     * Cross-Origin-Opener-Policy: whether a window this site opens, or is opened by, can reach it. same-origin by default.
     */
    public function openerPolicy(string|false $value): self
    {
        return $this->fix('Cross-Origin-Opener-Policy', $value);
    }

    /**
     * Cross-Origin-Resource-Policy: who may embed this site's responses. same-origin by default; a response
     * meant to be embedded elsewhere sets its own header, which is never overwritten.
     */
    public function resourcePolicy(string|false $value): self
    {
        return $this->fix('Cross-Origin-Resource-Policy', $value);
    }

    /**
     * Permissions-Policy: browser features pages may use. Camera, microphone, geolocation and payment are off by default.
     */
    public function permissionsPolicy(string|false $value): self
    {
        return $this->fix('Permissions-Policy', $value);
    }

    /**
     * Cache-Control: no-store on pages, JSON and redirects that set no Cache-Control of their own. On by default.
     */
    public function noStore(bool $noStore): self
    {
        $this->noStore = $noStore;

        return $this;
    }

    /**
     * @return array<string, string>
     */
    public function fixed(): array
    {
        return array_filter([
            ...$this->fixed,
            'Strict-Transport-Security' => $this->hsts?->value(),
        ], static fn(string|null $value): bool => $value !== null);
    }

    public function policy(): Csp|null
    {
        return $this->csp;
    }

    public function storesNothing(): bool
    {
        return $this->noStore;
    }

    private function fix(string $name, string|false $value): self
    {
        $this->fixed[$name] = $value === false ? null : $value;

        return $this;
    }
}
