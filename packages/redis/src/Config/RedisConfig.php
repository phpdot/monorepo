<?php

declare(strict_types=1);

/**
 * Immutable settings of one Redis connection: one block of config/redis.php's `connections`.
 *
 * Maps cleanly onto the ext-redis `\Redis::connect()` signature:
 * `connect($host, $port, $timeout, $persistent_id, $retry_interval,
 * $read_timeout, $context)`. When TLS is enabled the host is prefixed with
 * `tls://` (or a unix socket path is used directly when `$path` is set).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Redis\Config;

use PHPdot\Redis\Exception\RedisException;
use SensitiveParameter;

final readonly class RedisConfig
{
    /**
     * Immutable Redis connection settings passed to ext-redis' connect call.
     *
     * @param string $host Redis hostname or IP (ignored when $path is set)
     * @param int $port Redis TCP port (ignored when $path is set)
     * @param string $path Unix domain socket path; when non-empty, supersedes host/port
     * @param string $password AUTH password (Redis 5-). Empty skips AUTH.
     * @param string $username ACL username (Redis 6+). Empty uses legacy password-only AUTH.
     * @param int $database Database index to SELECT after connecting
     * @param float $timeout Connect timeout in seconds (0 = no timeout)
     * @param int $retryInterval Reconnect delay in milliseconds applied by ext-redis
     * @param float $readTimeout Read timeout in seconds (0 = no timeout)
     * @param bool $tls Connect over TLS (prefixes the host with `tls://`)
     * @param array<string, mixed> $ssl Stream SSL context options (CA, cert, verify, …)
     * @param int $maxRetries Connection-attempt retries with exponential backoff
     * @param bool $persistent Use a persistent connection (pconnect). Off by
     *                         default so a connection pool owns the lifecycle
     *                         and one `\Redis` lives per coroutine.
     * @param array<string, mixed> $context Catch-all passed as ext-redis' $context arg
     */
    public function __construct(
        public string $host = '127.0.0.1',
        public int $port = 6379,
        public string $path = '',
        #[SensitiveParameter]
        public string $password = '',
        public string $username = '',
        public int $database = 0,
        public float $timeout = 0.0,
        public int $retryInterval = 0,
        public float $readTimeout = 0.0,
        public bool $tls = false,
        public array $ssl = [],
        public int $maxRetries = 3,
        public bool $persistent = false,
        public array $context = [],
    ) {}

    /**
     * The settings of one named connection from its config block, each key narrowed to its type.
     *
     * @param string $name The connection's name, for the error
     * @param array<string, mixed> $block Its block, its `pool` key already removed
     *
     * @throws RedisException When the block holds a key that is not a setting, or a value of the wrong type
     *
     * @return self
     */
    public static function fromArray(string $name, array $block): self
    {
        $known = ['host', 'port', 'path', 'password', 'username', 'database', 'timeout', 'retryInterval', 'readTimeout', 'tls', 'ssl', 'maxRetries', 'persistent', 'context'];
        $unknown = array_diff(array_keys($block), $known);

        if ($unknown !== []) {
            throw new RedisException("config/redis.php, connection '{$name}': unknown setting '" . implode("', '", $unknown) . "'; the settings are: " . implode(', ', $known) . '.');
        }

        return new self(
            host: self::string($name, $block, 'host', '127.0.0.1'),
            port: self::int($name, $block, 'port', 6379),
            path: self::string($name, $block, 'path', ''),
            password: self::string($name, $block, 'password', ''),
            username: self::string($name, $block, 'username', ''),
            database: self::int($name, $block, 'database', 0),
            timeout: self::float($name, $block, 'timeout', 0.0),
            retryInterval: self::int($name, $block, 'retryInterval', 0),
            readTimeout: self::float($name, $block, 'readTimeout', 0.0),
            tls: self::bool($name, $block, 'tls', false),
            ssl: self::map($name, $block, 'ssl'),
            maxRetries: self::int($name, $block, 'maxRetries', 3),
            persistent: self::bool($name, $block, 'persistent', false),
            context: self::map($name, $block, 'context'),
        );
    }

    /**
     * Host string for ext-redis: the unix socket path verbatim, or the TCP
     * host optionally prefixed with `tls://` when TLS is requested.
     *
     * @return string
     */
    public function connectHost(): string
    {
        if ($this->path !== '') {
            return $this->path;
        }

        return $this->tls ? 'tls://' . $this->host : $this->host;
    }

    /**
     * Stream context passed to ext-redis. Merges any SSL options into the
     * catch-all `$context` under a `stream` key when TLS is on.
     *
     * Matches the shape ext-redis' connect()/pconnect() accept:
     * `array{auth?: array{string|false|null, string}|array{string}, stream?: array<string, mixed>}`.
     *
     * @return array{auth?: array{string|false|null, string}|array{string}, stream?: array<string, mixed>}|null
     */
    public function buildContext(): null|array
    {
        if ($this->ssl === [] && $this->context === []) {
            return null;
        }

        /**
         * @var array{auth?: array{string|false|null, string}|array{string}, stream?: array<string, mixed>} $context
         */
        $context = $this->context;

        if ($this->ssl !== []) {
            $stream = $context['stream'] ?? [];
            $context['stream'] = array_merge($stream, $this->ssl);
        }

        return $context;
    }

    /**
     * Get the host string for error messages (socket path or host:port).
     *
     * @return string
     */
    public function getHostString(): string
    {
        if ($this->path !== '') {
            return $this->path;
        }

        return $this->host . ':' . $this->port;
    }

    /**
     * @param array<string, mixed> $block
     */
    private static function string(string $name, array $block, string $key, string $default): string
    {
        $value = $block[$key] ?? $default;

        return is_string($value) ? $value : throw self::wrong($name, $key, 'a string', $value);
    }

    /**
     * @param array<string, mixed> $block
     */
    private static function int(string $name, array $block, string $key, int $default): int
    {
        $value = $block[$key] ?? $default;

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        return is_int($value) ? $value : throw self::wrong($name, $key, 'an integer', $value);
    }

    /**
     * @param array<string, mixed> $block
     */
    private static function float(string $name, array $block, string $key, float $default): float
    {
        $value = $block[$key] ?? $default;

        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        return is_int($value) || is_float($value) ? (float) $value : throw self::wrong($name, $key, 'a number', $value);
    }

    /**
     * @param array<string, mixed> $block
     */
    private static function bool(string $name, array $block, string $key, bool $default): bool
    {
        $value = $block[$key] ?? $default;

        return is_bool($value) ? $value : throw self::wrong($name, $key, 'true or false', $value);
    }

    /**
     * @param array<string, mixed> $block
     *
     * @return array<string, mixed>
     */
    private static function map(string $name, array $block, string $key): array
    {
        $value = $block[$key] ?? [];

        if (!is_array($value)) {
            throw self::wrong($name, $key, 'an array', $value);
        }

        $map = [];

        foreach ($value as $option => $setting) {
            $map[(string) $option] = $setting;
        }

        return $map;
    }

    private static function wrong(string $name, string $key, string $expected, mixed $value): RedisException
    {
        return new RedisException("config/redis.php, connection '{$name}': '{$key}' must be {$expected}, " . get_debug_type($value) . ' given.');
    }
}
