<?php

declare(strict_types=1);

/**
 * The Strict-Transport-Security header: for how long a browser must reach the site over HTTPS only.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Security;

final class Hsts
{
    private int $maxAge = 31536000;

    private bool $subDomains = false;

    private bool $preload = false;

    /**
     * How long the browser remembers, in seconds. One year by default.
     */
    public function maxAge(int $seconds): self
    {
        $this->maxAge = max(0, $seconds);

        return $this;
    }

    /**
     * Covers every subdomain too. Turn it on only when all of them are served over HTTPS.
     */
    public function includeSubDomains(bool $include = true): self
    {
        $this->subDomains = $include;

        return $this;
    }

    /**
     * Declares consent to browser preload lists. Hard to undo: ask for it only on a domain that will stay HTTPS.
     */
    public function preload(bool $preload = true): self
    {
        $this->preload = $preload;

        return $this;
    }

    public function value(): string
    {
        return "max-age={$this->maxAge}" . ($this->subDomains ? '; includeSubDomains' : '') . ($this->preload ? '; preload' : '');
    }
}
