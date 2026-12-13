<?php

declare(strict_types=1);

/**
 * Immutable session configuration.
 *
 * Constructor arguments are validated; bad input fails fast at construction
 * time rather than producing malformed cookies or surprising runtime behaviour.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Session;

use PHPdot\Container\Attribute\Config;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Session\Exception\SessionConfigException;

#[Singleton]
#[Config('session')]
final readonly class SessionConfig
{
    public const string SAME_SITE_STRICT = 'Strict';
    public const string SAME_SITE_LAX    = 'Lax';
    public const string SAME_SITE_NONE   = 'None';

    /**
     * The handlers a project chooses by name: array keeps sessions in one worker's memory, for tests only.
     */
    public const array HANDLERS = ['redis', 'file', 'array'];

    /**
     * Immutable session cookie and lifetime settings.
     *
     * @param string $name
     * @param int $lifetime
     * @param string $path
     * @param string $domain
     * @param bool $secure
     * @param bool $httpOnly
     * @param string $sameSite
     * @param bool $partitioned
     * @param int $gcProbability
     * @param string $savePath The folder the file handler keeps sessions in
     * @param string $handler Where sessions are kept: redis, file or array (one worker's memory, tests only)
     * @param string|null $connection The Redis connection the redis handler uses; null for Redis's default
     * @param string $prefix The key prefix the redis handler writes under
     */
    public function __construct(
        public string $name = 'phpdot_session',
        public int $lifetime = 7200,
        public string $path = '/',
        public string $domain = '',
        public bool $secure = true,
        public bool $httpOnly = true,
        public string $sameSite = self::SAME_SITE_LAX,
        public bool $partitioned = false,
        public int $gcProbability = 2,
        public string $savePath = '{path.base}/storage/sessions',
        public string $handler = 'file',
        public string|null $connection = null,
        public string $prefix = 'session:',
    ) {
        if (!\in_array($handler, self::HANDLERS, true)) {
            throw new SessionConfigException(\sprintf(
                'SessionConfig: handler must be one of %s, got "%s".',
                implode(', ', self::HANDLERS),
                $handler,
            ));
        }

        if ($prefix === '') {
            throw new SessionConfigException('SessionConfig: prefix must not be empty.');
        }

        if ($name === '') {
            throw new SessionConfigException('SessionConfig: name must not be empty.');
        }

        if (preg_match('/[\s=;,\x00-\x1F\x7F]/', $name) === 1) {
            throw new SessionConfigException(\sprintf(
                'SessionConfig: name "%s" contains invalid characters (whitespace, control chars, or any of = ; ,).',
                $name,
            ));
        }

        if ($lifetime < 0) {
            throw new SessionConfigException(\sprintf(
                'SessionConfig: lifetime must be >= 0, got %d.',
                $lifetime,
            ));
        }

        $validSameSite = [self::SAME_SITE_STRICT, self::SAME_SITE_LAX, self::SAME_SITE_NONE];
        if (!\in_array($sameSite, $validSameSite, true)) {
            throw new SessionConfigException(\sprintf(
                'SessionConfig: sameSite must be one of Strict, Lax, None — got "%s".',
                $sameSite,
            ));
        }

        if ($sameSite === self::SAME_SITE_NONE && !$secure) {
            throw new SessionConfigException(
                'SessionConfig: sameSite=None requires secure=true (modern browsers reject SameSite=None; Secure=false).',
            );
        }

        if ($gcProbability < 0 || $gcProbability > 100) {
            throw new SessionConfigException(\sprintf(
                'SessionConfig: gcProbability must be in [0, 100], got %d.',
                $gcProbability,
            ));
        }
    }
}
