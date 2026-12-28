<?php

declare(strict_types=1);

/**
 * Coroutine-safe Redis connection wrapper around ext-redis `\Redis`.
 *
 * One made by its constructor owns one `\Redis` socket. Under Swoole, do not
 * share it across concurrent coroutines: two would interleave commands on one
 * socket. {@see lent()} makes one that owns none and takes a pool's connection
 * for each command instead, which is what the container gives a coroutine. Use
 * {@see getClient()} for commands, and {@see together()} for several that must
 * run on one connection.
 *
 * Reconnects with exponential backoff and translates driver exceptions into
 * the `PHPdot\Redis\Exception\*` hierarchy. Mirrors `phpdot/mongodb`'s
 * `MongoConnection` lifecycle: `connect()`, `isConnected()`, `ping()`,
 * `ensureConnected()`, `reconnect()`, `close()`, `getClient()`.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Redis;

use Closure;
use PHPdot\Redis\Config\RedisConfig;
use PHPdot\Redis\Exception\AuthenticationException;
use PHPdot\Redis\Exception\ConnectionException;
use PHPdot\Redis\Exception\LentConnectionException;
use Redis as RedisClient;
use RedisException;
use Throwable;

final class RedisConnection
{
    private null|RedisClient $client = null;

    private bool $connected = false;

    /**
     * Whether someone had the client itself, and may have left a transaction, a WATCH, another database or an option.
     */
    private bool $isTouched = false;

    /**
     * @var array<int, mixed> The client's own options, as it was opened with them
     */
    private array $options = [];

    private null|Lender $lender = null;

    private null|LentClient $lent = null;

    /**
     * What changes how a command is written or its answer read, and would follow the connection to its next borrower.
     */
    private const array OPTIONS = [
        RedisClient::OPT_SERIALIZER,
        RedisClient::OPT_PREFIX,
        RedisClient::OPT_READ_TIMEOUT,
        RedisClient::OPT_REPLY_LITERAL,
        RedisClient::OPT_NULL_MULTIBULK_AS_NULL,
        RedisClient::OPT_COMPRESSION,
        RedisClient::OPT_COMPRESSION_LEVEL,
        RedisClient::OPT_PACK_IGNORE_NUMBERS,
        RedisClient::OPT_TCP_KEEPALIVE,
        RedisClient::OPT_MAX_RETRIES,
        RedisClient::OPT_BACKOFF_ALGORITHM,
        RedisClient::OPT_BACKOFF_BASE,
        RedisClient::OPT_BACKOFF_CAP,
    ];

    /**
     * Hold the settings for a single, not-yet-opened Redis connection.
     *
     * @param RedisConfig $config Connection configuration
     */
    public function __construct(
        private readonly RedisConfig $config,
    ) {}

    /**
     * A connection that owns no socket: each command takes one of a pool's connections, is answered, and gives it
     * back, so whoever keeps this for a whole request keeps no connection from anyone.
     *
     * @param RedisConfig $config The settings the pool's connections are opened with
     * @param Closure(): RedisConnection $borrow Takes one from the pool
     * @param Closure(RedisConnection): void $giveBack Returns it
     * @param Closure(): (int|null) $who The coroutine that asks, or null outside one
     */
    public static function lent(RedisConfig $config, Closure $borrow, Closure $giveBack, Closure $who): self
    {
        $connection = new self($config);
        $connection->lender = new Lender($borrow, $giveBack, $who);
        $connection->lent = new LentClient($connection->lender);
        $connection->connected = true;

        return $connection;
    }

    /**
     * Whether this owns no socket and takes one for each command.
     */
    public function isLent(): bool
    {
        return $this->lender !== null;
    }

    /**
     * Run several commands on one connection, as WATCH with its MULTI needs, or a SELECT with what is read there.
     *
     * The connection is held from the first to the last, so the closure waits for nothing else: no query, no file, no
     * request, no other pool. It uses the client it is given and no other.
     *
     * @template T
     *
     * @param Closure(RedisClient): T $act
     *
     * @throws ConnectionException If not connected
     * @throws LentConnectionException When asked for inside another one
     *
     * @return T
     */
    public function together(Closure $act): mixed
    {
        return $this->lender === null
            ? $act($this->getClient())
            : $this->lender->lend(static fn(self $connection): mixed => $act($connection->getClient()));
    }

    /**
     * Run a command that leaves its connection as it found it, so that giving it back asks the server nothing.
     *
     * One that throws was cut off on the way: what the server still has to say would answer the next borrower's
     * command, so the connection is not used again. ext-redis throws for a few refusals too (OOM, READONLY), where a
     * whole answer came; nothing it gives tells the two apart, and a connection opened anew is the cheaper mistake.
     *
     * @internal For the client of a lent connection
     *
     * @template T
     *
     * @param Closure(RedisClient): T $command
     *
     * @throws ConnectionException If not connected
     *
     * @return T
     */
    public function plainly(Closure $command): mixed
    {
        $wasTouched = $this->isTouched;
        $client = $this->getClient();

        try {
            $answer = $command($client);
        } catch (Throwable $cut) {
            $this->connected = false;

            throw $cut;
        }

        $this->isTouched = $wasTouched;

        return $answer;
    }

    /**
     * Connect to Redis with exponential backoff retries.
     *
     * Runs AUTH (password, or ACL user+password) and SELECT when configured,
     * then PINGs to confirm the connection is usable. A lent one has nothing to
     * open.
     *
     * @throws ConnectionException If connection fails after all retries
     * @throws AuthenticationException If authentication fails
     *
     * @return void
     */
    public function connect(): void
    {
        if ($this->lender !== null) {
            return;
        }

        $lastException = null;
        $maxRetries = $this->config->maxRetries;

        for ($attempt = 0; $attempt <= $maxRetries; $attempt++) {
            if ($attempt > 0) {
                $delay = 100 * (2 ** ($attempt - 1));
                usleep($delay * 1000);
            }

            try {
                $client = $this->createClient();
                $this->authenticate($client);
                $this->selectDatabase($client);
                $client->ping();
                $this->client = $client;
                $this->connected = true;
                $this->isTouched = false;
                $this->options = self::optionsOf($client);

                return;
            } catch (RedisException $e) {
                if ($this->isAuthError($e)) {
                    throw new AuthenticationException(
                        'Authentication failed: ' . $e->getMessage(),
                        $e->getCode(),
                        $e,
                    );
                }

                $lastException = $e;
                $this->client = null;
                $this->connected = false;
            }
        }

        throw new ConnectionException(
            'Failed to connect after ' . ($maxRetries + 1) . ' attempts: '
            . ($lastException?->getMessage() ?? 'unknown error'),
            $this->config->getHostString(),
            $lastException?->getCode() ?? 0,
            $lastException,
        );
    }

    /**
     * Close the connection. Safe to call when already closed; a lent one has
     * nothing to close.
     *
     * @return void
     */
    public function close(): void
    {
        if ($this->lender !== null) {
            return;
        }

        if ($this->client !== null) {
            try {
                $this->client->close();
            } catch (RedisException) {
            }
        }

        $this->client = null;
        $this->connected = false;
    }

    /**
     * Check if the connection is established (local flag, no server ping).
     *
     * @return bool
     */
    public function isConnected(): bool
    {
        return $this->connected;
    }

    /**
     * Ping the server to verify the connection is alive.
     *
     * @return bool
     */
    public function ping(): bool
    {
        $client = $this->lent ?? $this->client;

        if ($client === null) {
            return false;
        }

        try {
            $reply = $client->ping();

            return $reply === '+PONG' || $reply === true || $reply === $client;
        } catch (RedisException) {
            $this->connected = false;

            return false;
        }
    }

    /**
     * Ensure the connection is established. Checks the local flag only.
     *
     * @throws ConnectionException If not connected
     *
     * @return void
     */
    public function ensureConnected(): void
    {
        if (!$this->connected || ($this->client === null && $this->lender === null)) {
            throw new ConnectionException(
                'Not connected to Redis',
                $this->config->getHostString(),
            );
        }
    }

    /**
     * Close and re-establish the connection.
     *
     * @throws ConnectionException If reconnection fails
     * @throws AuthenticationException If authentication fails on reconnect
     *
     * @return void
     */
    public function reconnect(): void
    {
        $this->close();
        $this->connect();
    }

    /**
     * Scrub per-borrow state so a connection returned to the pool is safe for
     * the next coroutine to borrow. One that only answered plain commands has
     * none, and nothing is asked of the server.
     *
     * Mirrors {@see \PHPdot\Database\DatabaseConnection::reset()}. What can leak
     * across borrowers, once someone had the client itself:
     *
     *   1. An in-flight MULTI/EXEC transaction — if a coroutine queues commands
     *      but never EXECs (or dies), the next borrower's commands would silently
     *      append to the orphaned transaction. DISCARD aborts it.
     *   2. A runtime SELECT to a different database index — if a coroutine
     *      switched DBs mid-request, the next borrower would write to the wrong
     *      keyspace. SELECT restores the configured DB.
     *   3. A WATCH no EXEC ended — the next borrower's transaction would fail for
     *      a key it never read. UNWATCH forgets it.
     *   4. An option of the client (a serializer, a prefix, a timeout) — the next
     *      borrower's values would be written and read by it. Each is put back,
     *      which asks the server nothing.
     *   5. What a raw command did behind the client's back (a MULTI it does not
     *      know of, a name, tracking) — RESET undoes all the server keeps of the
     *      connection, the transaction, the WATCH and the database with it.
     *
     * `RedisConnector::reset()` calls it on every connection the pool takes
     * back. Safe to call when not connected (no-op). A connection it could not
     * clean, or that was cut off, is marked not connected, which the connector
     * reports to the pool; nothing more is asked of a server that did not answer.
     *
     * @return void
     */
    public function reset(): void
    {
        if ($this->client === null || !$this->connected || !$this->isTouched) {
            return;
        }

        try {
            $this->connected = $this->client->isConnected() && $this->clean($this->client);
            $this->isTouched = !$this->connected;
        } catch (RedisException) {
            $this->connected = false;
        }
    }

    /**
     * A server before 6.2, or one whose rules do not let this user RESET, is asked for the parts of it that a client
     * leaves behind, a transaction the client does not know of first.
     *
     * @return bool Whether the connection is as it was opened
     */
    private function clean(RedisClient $client): bool
    {
        $client->discard();

        foreach ($this->options as $option => $value) {
            if ($client->getOption($option) !== $value) {
                $client->setOption($option, $value);
            }
        }

        /**
         * Opened with none it has PHP's own, but set to none it waits for nothing and every answer comes too late.
         */
        if (in_array($this->options[RedisClient::OPT_READ_TIMEOUT] ?? null, [0, 0.0], true)) {
            $client->setOption(RedisClient::OPT_READ_TIMEOUT, (float) ini_get('default_socket_timeout'));
        }

        /**
         * The two halves of this one are set one by one, and each is ended by a value of its own.
         */
        $client->setOption(RedisClient::OPT_SCAN, RedisClient::SCAN_NORETRY);
        $client->setOption(RedisClient::OPT_SCAN, RedisClient::SCAN_NOPREFIX);

        if ($client->reset() === true) {
            $this->authenticate($client);
            $this->selectDatabase($client);
        } else {
            $client->rawcommand('DISCARD');

            if ($client->unwatch() !== true || $client->select($this->config->database) !== true) {
                return false;
            }
        }

        $client->clearLastError();

        return true;
    }

    /**
     * Get a `\Redis` for issuing commands: the underlying one, or, of a lent
     * connection, one that takes a connection of the pool for each command and
     * may be kept as long as its caller likes.
     *
     * This is the seam consumers (cache, session, redis-ql, application code)
     * use, mirroring `MongoConnection::getClient()`.
     *
     * @throws ConnectionException If not connected
     *
     * @return RedisClient
     */
    public function getClient(): RedisClient
    {
        $this->ensureConnected();

        if ($this->lent !== null) {
            return $this->lent;
        }

        assert($this->client !== null);
        $this->isTouched = true;

        return $this->client;
    }

    /**
     * Get the connection configuration.
     *
     * @return RedisConfig
     */
    public function getConfig(): RedisConfig
    {
        return $this->config;
    }

    /**
     * @return array<int, mixed>
     */
    private static function optionsOf(RedisClient $client): array
    {
        $options = [];

        foreach (self::OPTIONS as $option) {
            $options[$option] = $client->getOption($option);
        }

        return $options;
    }

    /**
     * Build a fresh ext-redis `\Redis` and establish the socket connection.
     *
     * @return RedisClient
     */
    private function createClient(): RedisClient
    {
        $client = new RedisClient();
        $config = $this->config;

        if ($config->persistent) {
            $client->pconnect(
                $config->connectHost(),
                $config->path !== '' ? -1 : $config->port,
                $config->timeout,
                null,
                $config->retryInterval,
                $config->readTimeout,
                $config->buildContext(),
            );
        } else {
            $client->connect(
                $config->connectHost(),
                $config->path !== '' ? -1 : $config->port,
                $config->timeout,
                null,
                $config->retryInterval,
                $config->readTimeout,
                $config->buildContext(),
            );
        }

        return $client;
    }

    /**
     * Run AUTH when credentials are configured. ACL username (Redis 6+) uses
     * the two-arg form; legacy password-only uses the single-arg form.
     *
     * @param RedisClient $client
     *
     * @throws RedisException If the server rejects the credentials
     *
     * @return void
     */
    private function authenticate(RedisClient $client): void
    {
        if ($this->config->password === '') {
            return;
        }

        if ($this->config->username !== '') {
            $client->auth([$this->config->username, $this->config->password]);
        } else {
            $client->auth($this->config->password);
        }
    }

    /**
     * SELECT the configured database index.
     *
     * One just opened, or just RESET, is on 0 already.
     *
     * @param RedisClient $client
     *
     * @return void
     */
    private function selectDatabase(RedisClient $client): void
    {
        if ($this->config->database !== 0) {
            $client->select($this->config->database);
        }
    }

    /**
     * Whether a driver exception represents an authentication failure, so it
     * maps to {@see AuthenticationException} instead of the retryable
     * {@see ConnectionException}.
     *
     * ext-redis 6.x throws a bare {@see RedisException} with no typed subclass
     * and error code `0` for every failure — the only stable signal is the
     * message, which carries Redis' RESP error-type prefix verbatim. The RESP
     * spec (redis.io/commands/auth) defines two auth-class prefixes:
     * `WRONGPASS` (invalid credentials) and `NOAUTH` (credentials required but
     * not supplied). Both are part of the wire contract and stable across
     * Redis versions; matching the prefix (not a substring) avoids false
     * positives from unrelated errors that happen to mention these words.
     *
     * @param RedisException $e
     *
     * @return bool
     */
    private function isAuthError(RedisException $e): bool
    {
        $message = $e->getMessage();

        return str_starts_with($message, 'WRONGPASS')
            || str_starts_with($message, 'NOAUTH');
    }
}
