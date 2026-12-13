<?php

declare(strict_types=1);

/**
 * Http Config
 *
 * HTTP-layer configuration DTO. Carries trusted-proxy settings (consumed by
 * Request when deciding whether to honour X-Forwarded-* headers) and a nested
 * CookieConfig (consumed by ResponseFactory::cookie() as the baseline for
 * cookies it builds).
 *
 * Auto-bound by phpdot/config when phpdot/package is installed: the user
 * edits config/http.php; the DTO is hydrated from that file. The nested
 * `cookie` array is recursively hydrated into a typed CookieConfig.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Http\Config;

use PHPdot\Container\Attribute\Config;

#[Config('http')]
final readonly class HttpConfig
{
    /**
     * Create the HTTP configuration: trusted proxies, forwarded headers, and cookie defaults.
     *
     * @param list<string> $trustedProxies IPs or CIDR ranges of proxies to trust
     *                                     (e.g. CloudFlare's published ranges)
     * @param int $trustedHeaders Bitmask of Request::HEADER_* constants — pass
     *                            `Request::HEADER_X_FORWARDED_ALL` for the common set
     * @param CookieConfig $cookie Baseline cookie defaults consumed by ResponseFactory::cookie()
     * @param string|null $clientIpHeader Header in which the proxy names the client with one address
     *                                    (e.g. `X-Real-IP`); read only from a trusted proxy
     * @param string|null $cityHeader Header in which the proxy names the client's city (e.g. Cloudflare's
     *                                `CF-IPCity`); read only from a trusted proxy
     * @param string|null $countryHeader Header in which the proxy names the client's country in two letters
     *                                   (e.g. Cloudflare's `CF-IPCountry`); read only from a trusted proxy
     */
    public function __construct(
        public array $trustedProxies = [],
        public int $trustedHeaders = 0,
        public CookieConfig $cookie = new CookieConfig(),
        public string|null $clientIpHeader = null,
        public string|null $cityHeader = null,
        public string|null $countryHeader = null,
    ) {}
}
