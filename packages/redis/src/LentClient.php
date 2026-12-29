<?php

declare(strict_types=1);

/**
 * The `\Redis` a pooled connection hands out: every command takes a connection of the pool, is answered, and gives it
 * back, so code that keeps its client for a whole request holds no connection between two commands.
 *
 * A MULTI or a pipeline is one act of several commands: they wait here until exec(), and only then go out together on
 * one connection, so nothing is held while the caller prepares them. What is about the connection itself (SELECT,
 * WATCH, an option, a subscription) cannot be asked of one that changes with every command, and is refused with what
 * to do instead, {@see RedisConnection::together()}.
 *
 * A refused command answers false as ext-redis has it, but where its own signature leaves no room for that and only the
 * extension may break it: `pfadd()` and `sAddArray()` answer 0, `zRandMember()` '', `geosearch()` and the `sortAsc()`
 * family an empty list, and getLastError() says why.
 *
 * It overrides every public method of ext-redis 6.3 and 6.4, by their signatures: one left out would run on this
 * object's own client, which is never connected. A test compares the two. A command only 6.4 has is refused on 6.3.
 *
 * @internal Type against `\Redis`.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Redis;

use Closure;
use PHPdot\Redis\Exception\LentConnectionException;
use Redis;

final class LentClient extends Redis
{
    /**
     * The commands waiting for exec(), by the coroutine that opened a MULTI or a pipeline: another that shares this
     * client asks for its own, each going out as it is asked.
     *
     * @var array<int, list<Closure(Redis): mixed>>
     */
    private array $queues = [];

    /**
     * @var array<int, int> What each of them opened
     */
    private array $modes = [];

    private string|null $lastError = null;

    public function __construct(
        private readonly Lender $lender,
    ) {
        parent::__construct();
    }

    public function __destruct() {}

    /**
     * Always: a connection is opened, or found open, for each command.
     */
    public function isConnected(): bool
    {
        return true;
    }

    /**
     * The error the last command was answered with, kept here since its connection is another's by now.
     */
    public function getLastError(): string|null
    {
        return $this->lastError;
    }

    public function clearLastError(): bool
    {
        $this->lastError = null;

        return true;
    }

    public function getMode(): int
    {
        return $this->modes[$this->lender->who()] ?? Redis::ATOMIC;
    }

    /**
     * @throws LentConnectionException When one is already open
     */
    public function multi(int $value = Redis::MULTI): self
    {
        $who = $this->lender->who();

        if (isset($this->queues[$who])) {
            throw LentConnectionException::alreadyQueueing();
        }

        $this->queues[$who] = [];
        $this->modes[$who] = $value;

        return $this;
    }

    public function pipeline(): self
    {
        return $this->multi(Redis::PIPELINE);
    }

    /**
     * Sends what waited, on one connection, and answers each command's answer in order.
     *
     * @throws LentConnectionException When nothing was opened
     *
     * @return Redis|array<mixed>|false
     */
    public function exec(): Redis|array|false
    {
        $commands = $this->queues[$this->lender->who()] ?? throw LentConnectionException::notQueueing();
        $mode = $this->getMode();
        $this->forget();

        return $this->answered(static function (Redis $redis) use ($commands, $mode): Redis|array|false {
            $redis->multi($mode);

            foreach ($commands as $command) {
                $command($redis);
            }

            return $redis->exec();
        });
    }

    public function discard(): bool
    {
        $wasOpen = $this->isQueueing();
        $this->forget();

        return $wasOpen;
    }

    public function _compress(string $value): string
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): string => $redis->_compress($value));
    }

    public function _uncompress(string $value): string
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): string => $redis->_uncompress($value));
    }

    public function _prefix(string $key): string
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): string => $redis->_prefix($key));
    }

    public function _serialize(mixed $value): string
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): string => $redis->_serialize($value));
    }

    public function _unserialize(string $value): mixed
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): mixed => $redis->_unserialize($value));
    }

    public function _pack(mixed $value): string
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): string => $redis->_pack($value));
    }

    public function _unpack(string $value): mixed
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): mixed => $redis->_unpack($value));
    }

    public function acl(string $subcmd, string ...$args): mixed
    {
        return $this->one(static fn(Redis $redis): mixed => $redis->acl($subcmd, ...$args));
    }

    /**
     * @param mixed $value
     */
    public function append(string $key, mixed $value): Redis|int|false
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'append', [$key, $value]));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    public function auth(mixed $credentials): Redis|bool
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    public function bgSave(): Redis|bool
    {
        return $this->one(static fn(Redis $redis): Redis|bool => $redis->bgSave());
    }

    public function bgrewriteaof(): Redis|bool
    {
        return $this->one(static fn(Redis $redis): Redis|bool => $redis->bgrewriteaof());
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function waitaof(int $numlocal, int $numreplicas, int $timeout): Redis|array|false
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    public function bitcount(string $key, int $start = 0, int $end = -1, bool $bybit = false): Redis|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'bitcount', $given));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    public function bitop(string $operation, string $deskey, string $srckey, string ...$other_keys): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->bitop($operation, $deskey, $srckey, ...$other_keys));
    }

    public function bitpos(string $key, bool $bit, int $start = 0, int $end = -1, bool $bybit = false): Redis|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'bitpos', $given));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    /**
     * @param array<mixed>|string $key_or_keys
     *
     * @return Redis|array<mixed>|false|null
     */
    public function blPop(array|string $key_or_keys, string|int|float $timeout_or_key, mixed ...$extra_args): Redis|array|false|null
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'blPop', [$key_or_keys, $timeout_or_key, ...$extra_args]));

        return $answer instanceof Redis || is_array($answer) || $answer === null ? $answer : false;
    }

    /**
     * @param array<mixed>|string $key_or_keys
     *
     * @return Redis|array<mixed>|false|null
     */
    public function brPop(array|string $key_or_keys, string|int|float $timeout_or_key, mixed ...$extra_args): Redis|array|false|null
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'brPop', [$key_or_keys, $timeout_or_key, ...$extra_args]));

        return $answer instanceof Redis || is_array($answer) || $answer === null ? $answer : false;
    }

    public function brpoplpush(string $src, string $dst, int|float $timeout): Redis|string|false
    {
        return $this->one(static fn(Redis $redis): Redis|string|false => $redis->brpoplpush($src, $dst, $timeout));
    }

    /**
     * @param array<mixed>|string $key
     *
     * @return Redis|array<mixed>|false
     */
    public function bzPopMax(array|string $key, string|int|float $timeout_or_key, mixed ...$extra_args): Redis|array|false
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'bzPopMax', [$key, $timeout_or_key, ...$extra_args]));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed>|string $key
     *
     * @return Redis|array<mixed>|false
     */
    public function bzPopMin(array|string $key, string|int|float $timeout_or_key, mixed ...$extra_args): Redis|array|false
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'bzPopMin', [$key, $timeout_or_key, ...$extra_args]));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $keys
     *
     * @return Redis|array<mixed>|false|null
     */
    public function bzmpop(float $timeout, array $keys, string $from, int $count = 1): Redis|array|false|null
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'bzmpop', $given));

        return $answer instanceof Redis || is_array($answer) || $answer === null ? $answer : false;
    }

    /**
     * @param array<mixed> $keys
     *
     * @return Redis|array<mixed>|false|null
     */
    public function zmpop(array $keys, string $from, int $count = 1): Redis|array|false|null
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'zmpop', $given));

        return $answer instanceof Redis || is_array($answer) || $answer === null ? $answer : false;
    }

    /**
     * @param array<mixed> $keys
     *
     * @return Redis|array<mixed>|false|null
     */
    public function blmpop(float $timeout, array $keys, string $from, int $count = 1): Redis|array|false|null
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'blmpop', $given));

        return $answer instanceof Redis || is_array($answer) || $answer === null ? $answer : false;
    }

    /**
     * @param array<mixed> $keys
     *
     * @return Redis|array<mixed>|false|null
     */
    public function lmpop(array $keys, string $from, int $count = 1): Redis|array|false|null
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'lmpop', $given));

        return $answer instanceof Redis || is_array($answer) || $answer === null ? $answer : false;
    }

    public function client(string $opt, mixed ...$args): mixed
    {
        return $this->alone(__FUNCTION__, static fn(Redis $redis): mixed => $redis->client($opt, ...$args));
    }

    public function close(): bool
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    public function command(string|null $opt = null, mixed ...$args): mixed
    {
        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'command', $given));
    }

    /**
     * @param array<mixed>|string|null $key_or_settings
     */
    public function config(string $operation, array|string|null $key_or_settings = null, string|null $value = null): mixed
    {
        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'config', $given));
    }

    /**
     * @param array<mixed>|null $context
     */
    public function connect(string $host, int $port = 6379, float $timeout = 0, string|null $persistent_id = null, int $retry_interval = 0, float $read_timeout = 0, array|null $context = null): bool
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    /**
     * @param array<mixed>|null $options
     */
    public function copy(string $src, string $dst, array|null $options = null): Redis|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'copy', $given));

        return $answer instanceof Redis || $answer === true ? $answer : false;
    }

    public function dbSize(): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->dbSize());
    }

    public function debug(string $key): Redis|string
    {
        return $this->one(static fn(Redis $redis): Redis|string => $redis->debug($key));
    }

    public function decr(string $key, int $by = 1): Redis|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'decr', $given));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    public function decrBy(string $key, int $value): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->decrBy($key, $value));
    }

    /**
     * @param array<mixed>|string $key
     */
    public function del(array|string $key, string ...$other_keys): Redis|int|false
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'del', [$key, ...$other_keys]));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    public function delifeq(string $key, mixed $value): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->delifeq($key, $value));
    }

    /**
     * @param array<mixed>|string $key
     */
    public function delete(array|string $key, string ...$other_keys): Redis|int|false
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'delete', [$key, ...$other_keys]));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    public function dump(string $key): Redis|string|false
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'dump', [$key]));

        return $answer instanceof Redis || is_string($answer) ? $answer : false;
    }

    public function echo(string $str): Redis|string|false
    {
        return $this->one(static fn(Redis $redis): Redis|string|false => $redis->echo($str));
    }

    /**
     * @param array<mixed> $args
     */
    public function eval(string $script, array $args = [], int $num_keys = 0): mixed
    {
        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'eval', $given));
    }

    /**
     * @param array<mixed> $args
     */
    public function eval_ro(string $script_sha, array $args = [], int $num_keys = 0): mixed
    {
        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'eval_ro', $given));
    }

    /**
     * @param array<mixed> $args
     */
    public function evalsha(string $sha1, array $args = [], int $num_keys = 0): mixed
    {
        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'evalsha', $given));
    }

    /**
     * @param array<mixed> $args
     */
    public function evalsha_ro(string $sha1, array $args = [], int $num_keys = 0): mixed
    {
        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'evalsha_ro', $given));
    }

    /**
     * @param mixed $key
     * @param mixed ...$other_keys
     */
    public function exists(mixed $key, mixed ...$other_keys): Redis|int|bool
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'exists', [$key, ...$other_keys]));

        return $answer instanceof Redis || is_int($answer) || $answer === true ? $answer : false;
    }

    public function expire(string $key, int $timeout, string|null $mode = null): Redis|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'expire', $given));

        return $answer instanceof Redis || $answer === true ? $answer : false;
    }

    public function expireAt(string $key, int $timestamp, string|null $mode = null): Redis|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'expireAt', $given));

        return $answer instanceof Redis || $answer === true ? $answer : false;
    }

    /**
     * @param array<mixed>|null $to
     */
    public function failover(array|null $to = null, bool $abort = false, int $timeout = 0): Redis|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'failover', $given));

        return $answer instanceof Redis || $answer === true ? $answer : false;
    }

    public function expiretime(string $key): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->expiretime($key));
    }

    public function pexpiretime(string $key): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->pexpiretime($key));
    }

    /**
     * @param array<mixed> $keys
     * @param array<mixed> $args
     */
    public function fcall(string $fn, array $keys = [], array $args = []): mixed
    {
        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'fcall', $given));
    }

    /**
     * @param array<mixed> $keys
     * @param array<mixed> $args
     */
    public function fcall_ro(string $fn, array $keys = [], array $args = []): mixed
    {
        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'fcall_ro', $given));
    }

    public function flushAll(bool|null $sync = null): Redis|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'flushAll', $given));

        return $answer instanceof Redis || $answer === true ? $answer : false;
    }

    public function flushDB(bool|null $sync = null): Redis|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'flushDB', $given));

        return $answer instanceof Redis || $answer === true ? $answer : false;
    }

    /**
     * @return Redis|array<mixed>|string|bool
     */
    public function function(string $operation, mixed ...$args): Redis|array|string|bool
    {
        return $this->one(static fn(Redis $redis): Redis|array|string|bool => $redis->function($operation, ...$args));
    }

    public function geoadd(string $key, float $lng, float $lat, string $member, mixed ...$other_triples_and_options): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->geoadd($key, $lng, $lat, $member, ...$other_triples_and_options));
    }

    public function geodist(string $key, string $src, string $dst, string|null $unit = null): Redis|float|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'geodist', $given));

        return $answer instanceof Redis || is_float($answer) ? $answer : false;
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function geohash(string $key, string $member, string ...$other_members): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->geohash($key, $member, ...$other_members));
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function geopos(string $key, string $member, string ...$other_members): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->geopos($key, $member, ...$other_members));
    }

    /**
     * @param array<mixed> $options
     */
    public function georadius(string $key, float $lng, float $lat, float $radius, string $unit, array $options = []): mixed
    {
        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'georadius', $given));
    }

    /**
     * @param array<mixed> $options
     */
    public function georadius_ro(string $key, float $lng, float $lat, float $radius, string $unit, array $options = []): mixed
    {
        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'georadius_ro', $given));
    }

    /**
     * @param array<mixed> $options
     */
    public function georadiusbymember(string $key, string $member, float $radius, string $unit, array $options = []): mixed
    {
        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'georadiusbymember', $given));
    }

    /**
     * @param array<mixed> $options
     */
    public function georadiusbymember_ro(string $key, string $member, float $radius, string $unit, array $options = []): mixed
    {
        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'georadiusbymember_ro', $given));
    }

    /**
     * @param array<mixed>|string $position
     * @param array<mixed>|int|float $shape
     * @param array<mixed> $options
     *
     * @return array<mixed>
     */
    public function geosearch(string $key, array|string $position, array|int|float $shape, string $unit, array $options = []): array
    {
        $given = func_get_args();
        $answer = $this->now(__FUNCTION__, static fn(Redis $redis): mixed => self::named($redis, 'geosearch', $given));

        return is_array($answer) ? $answer : [];
    }

    /**
     * @param array<mixed>|string $position
     * @param array<mixed>|int|float $shape
     * @param array<mixed> $options
     *
     * @return Redis|array<mixed>|int|false
     */
    public function geosearchstore(string $dst, string $src, array|string $position, array|int|float $shape, string $unit, array $options = []): Redis|array|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'geosearchstore', $given));

        return $answer instanceof Redis || is_array($answer) || is_int($answer) ? $answer : false;
    }

    public function get(string $key): mixed
    {
        return $this->one(static fn(Redis $redis): mixed => $redis->get($key));
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function getWithMeta(string $key): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->getWithMeta($key));
    }

    public function getAuth(): mixed
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): mixed => $redis->getAuth());
    }

    public function getBit(string $key, int $idx): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->getBit($key, $idx));
    }

    /**
     * @param array<mixed> $options
     */
    public function getEx(string $key, array $options = []): Redis|string|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'getEx', $given));

        return $answer instanceof Redis || is_string($answer) || $answer === true ? $answer : false;
    }

    public function getDBNum(): int
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): int => $redis->getDBNum());
    }

    public function getDel(string $key): Redis|string|bool
    {
        return $this->one(static fn(Redis $redis): Redis|string|bool => $redis->getDel($key));
    }

    public function getHost(): string
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): string => $redis->getHost());
    }

    public function getOption(int $option): mixed
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): mixed => $redis->getOption($option));
    }

    public function getPersistentID(): string|null
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): string|null => $redis->getPersistentID());
    }

    public function getPort(): int
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): int => $redis->getPort());
    }

    public function serverName(): string|false
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): string|false => $redis->serverName());
    }

    public function serverVersion(): string|false
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): string|false => $redis->serverVersion());
    }

    public function getRange(string $key, int $start, int $end): Redis|string|false
    {
        return $this->one(static fn(Redis $redis): Redis|string|false => $redis->getRange($key, $start, $end));
    }

    /**
     * @param array<mixed>|null $options
     *
     * @return Redis|array<mixed>|string|int|false
     */
    public function lcs(string $key1, string $key2, array|null $options = null): Redis|array|string|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'lcs', $given));

        return $answer instanceof Redis || is_array($answer) || is_string($answer) || is_int($answer) ? $answer : false;
    }

    public function getReadTimeout(): float
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): float => $redis->getReadTimeout());
    }

    public function getset(string $key, mixed $value): Redis|string|false
    {
        return $this->one(static fn(Redis $redis): Redis|string|false => $redis->getset($key, $value));
    }

    public function getTimeout(): float|false
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): float|false => $redis->getTimeout());
    }

    /**
     * @return array<mixed>
     */
    public function getTransferredBytes(): array
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    public function clearTransferredBytes(): void
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    public function hDel(string $key, string $field, string ...$other_fields): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->hDel($key, $field, ...$other_fields));
    }

    public function hExists(string $key, string $field): Redis|bool
    {
        return $this->one(static fn(Redis $redis): Redis|bool => $redis->hExists($key, $field));
    }

    public function hGet(string $key, string $member): mixed
    {
        return $this->one(static fn(Redis $redis): mixed => $redis->hGet($key, $member));
    }

    public function hGetAll(string $key): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->hGetAll($key));
    }

    public function hGetWithMeta(string $key, string $member): mixed
    {
        return $this->one(static fn(Redis $redis): mixed => $redis->hGetWithMeta($key, $member));
    }

    public function hIncrBy(string $key, string $field, int $value): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->hIncrBy($key, $field, $value));
    }

    public function hIncrByFloat(string $key, string $field, float $value): Redis|float|false
    {
        return $this->one(static fn(Redis $redis): Redis|float|false => $redis->hIncrByFloat($key, $field, $value));
    }

    public function hKeys(string $key): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->hKeys($key));
    }

    public function hLen(string $key): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->hLen($key));
    }

    /**
     * @param array<mixed> $fields
     *
     * @return Redis|array<mixed>|false
     */
    public function hMget(string $key, array $fields): Redis|array|false
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'hMget', [$key, $fields]));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $fields
     * @param array<mixed>|string|null $expiry
     *
     * @return Redis|array<mixed>|false
     */
    public function hgetex(string $key, array $fields, array|string|null $expiry = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'hgetex', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $fields
     * @param array<mixed>|null $expiry
     */
    public function hsetex(string $key, array $fields, array|null $expiry = null): Redis|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'hsetex', $given));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $fields
     *
     * @return Redis|array<mixed>|false
     */
    public function hgetdel(string $key, array $fields): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->hgetdel($key, $fields));
    }

    /**
     * @param array<mixed> $fieldvals
     */
    public function hMset(string $key, array $fieldvals): Redis|bool
    {
        return $this->one(static fn(Redis $redis): Redis|bool => $redis->hMset($key, $fieldvals));
    }

    /**
     * @param array<mixed>|null $options
     *
     * @return Redis|array<mixed>|string|false
     */
    public function hRandField(string $key, array|null $options = null): Redis|array|string|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'hRandField', $given));

        return $answer instanceof Redis || is_array($answer) || is_string($answer) ? $answer : false;
    }

    public function hSet(string $key, mixed ...$fields_and_vals): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->hSet($key, ...$fields_and_vals));
    }

    public function hSetNx(string $key, string $field, mixed $value): Redis|bool
    {
        return $this->one(static fn(Redis $redis): Redis|bool => $redis->hSetNx($key, $field, $value));
    }

    public function hStrLen(string $key, string $field): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->hStrLen($key, $field));
    }

    public function hVals(string $key): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->hVals($key));
    }

    /**
     * @param array<mixed> $fields
     *
     * @return Redis|array<mixed>|false
     */
    public function hexpire(string $key, int $ttl, array $fields, string|null $mode = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'hexpire', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $fields
     *
     * @return Redis|array<mixed>|false
     */
    public function hpexpire(string $key, int $ttl, array $fields, string|null $mode = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'hpexpire', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $fields
     *
     * @return Redis|array<mixed>|false
     */
    public function hexpireat(string $key, int $time, array $fields, string|null $mode = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'hexpireat', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $fields
     *
     * @return Redis|array<mixed>|false
     */
    public function hpexpireat(string $key, int $mstime, array $fields, string|null $mode = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'hpexpireat', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $fields
     *
     * @return Redis|array<mixed>|false
     */
    public function httl(string $key, array $fields): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->httl($key, $fields));
    }

    /**
     * @param array<mixed> $fields
     *
     * @return Redis|array<mixed>|false
     */
    public function hpttl(string $key, array $fields): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->hpttl($key, $fields));
    }

    /**
     * @param array<mixed> $fields
     *
     * @return Redis|array<mixed>|false
     */
    public function hexpiretime(string $key, array $fields): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->hexpiretime($key, $fields));
    }

    /**
     * @param array<mixed> $fields
     *
     * @return Redis|array<mixed>|false
     */
    public function hpexpiretime(string $key, array $fields): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->hpexpiretime($key, $fields));
    }

    /**
     * @param array<mixed> $fields
     *
     * @return Redis|array<mixed>|false
     */
    public function hpersist(string $key, array $fields): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->hpersist($key, $fields));
    }

    /**
     * @return Redis|array<mixed>|bool
     */
    public function hscan(string $key, string|int|null &$iterator, string|null $pattern = null, int $count = 0): Redis|array|bool
    {
        return $this->now(__FUNCTION__, static function (Redis $redis) use ($key, &$iterator, $pattern, $count): Redis|array|bool {
            return $redis->hscan($key, $iterator, $pattern, $count);
        });
    }

    public function expiremember(string $key, string $field, int $ttl, string|null $unit = null): Redis|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'expiremember', $given));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    public function expirememberat(string $key, string $field, int $timestamp): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->expirememberat($key, $field, $timestamp));
    }

    public function incr(string $key, int $by = 1): Redis|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'incr', $given));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    public function incrBy(string $key, int $value): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->incrBy($key, $value));
    }

    public function incrByFloat(string $key, float $value): Redis|float|false
    {
        return $this->one(static fn(Redis $redis): Redis|float|false => $redis->incrByFloat($key, $value));
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function info(string ...$sections): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->info(...$sections));
    }

    public function keys(string $pattern): mixed
    {
        return $this->one(static fn(Redis $redis): mixed => $redis->keys($pattern));
    }

    public function lInsert(string $key, string $pos, mixed $pivot, mixed $value): Redis|int|false
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'lInsert', [$key, $pos, $pivot, $value]));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    public function lLen(string $key): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->lLen($key));
    }

    public function lMove(string $src, string $dst, string $wherefrom, string $whereto): Redis|string|false
    {
        return $this->one(static fn(Redis $redis): Redis|string|false => $redis->lMove($src, $dst, $wherefrom, $whereto));
    }

    public function blmove(string $src, string $dst, string $wherefrom, string $whereto, float $timeout): Redis|string|false
    {
        return $this->one(static fn(Redis $redis): Redis|string|false => $redis->blmove($src, $dst, $wherefrom, $whereto, $timeout));
    }

    /**
     * @return Redis|array<mixed>|string|bool
     */
    public function lPop(string $key, int $count = 0): Redis|array|string|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'lPop', $given));

        return $answer instanceof Redis || is_array($answer) || is_string($answer) || $answer === true ? $answer : false;
    }

    /**
     * @param array<mixed>|null $options
     *
     * @return Redis|array<mixed>|int|bool|null
     */
    public function lPos(string $key, mixed $value, array|null $options = null): Redis|array|int|bool|null
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'lPos', $given));

        return $answer instanceof Redis || is_array($answer) || is_int($answer) || $answer === true || $answer === null ? $answer : false;
    }

    public function lPush(string $key, mixed ...$elements): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->lPush($key, ...$elements));
    }

    public function rPush(string $key, mixed ...$elements): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->rPush($key, ...$elements));
    }

    public function lPushx(string $key, mixed $value): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->lPushx($key, $value));
    }

    public function rPushx(string $key, mixed $value): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->rPushx($key, $value));
    }

    public function lSet(string $key, int $index, mixed $value): Redis|bool
    {
        return $this->one(static fn(Redis $redis): Redis|bool => $redis->lSet($key, $index, $value));
    }

    public function lastSave(): int
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): int => $redis->lastSave());
    }

    public function lindex(string $key, int $index): mixed
    {
        return $this->one(static fn(Redis $redis): mixed => $redis->lindex($key, $index));
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function lrange(string $key, int $start, int $end): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->lrange($key, $start, $end));
    }

    public function lrem(string $key, mixed $value, int $count = 0): Redis|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'lrem', $given));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    public function ltrim(string $key, int $start, int $end): Redis|bool
    {
        return $this->one(static fn(Redis $redis): Redis|bool => $redis->ltrim($key, $start, $end));
    }

    /**
     * @param array<mixed> $keys
     *
     * @return Redis|array<mixed>|false
     */
    public function mget(array $keys): Redis|array|false
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'mget', [$keys]));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed>|string $key
     */
    public function migrate(string $host, int $port, array|string $key, int $dstdb, int $timeout, bool $copy = false, bool $replace = false, mixed $credentials = null): Redis|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'migrate', $given));

        return $answer instanceof Redis || $answer === true ? $answer : false;
    }

    public function move(string $key, int $index): Redis|bool
    {
        return $this->one(static fn(Redis $redis): Redis|bool => $redis->move($key, $index));
    }

    /**
     * @param array<mixed> $key_values
     */
    public function mset(array $key_values): Redis|bool
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'mset', [$key_values]));

        return $answer instanceof Redis || $answer === true ? $answer : false;
    }

    /**
     * @param array<mixed> $key_values
     */
    public function msetnx(array $key_values): Redis|bool
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'msetnx', [$key_values]));

        return $answer instanceof Redis || $answer === true ? $answer : false;
    }

    public function object(string $subcommand, string $key): Redis|string|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|string|int|false => $redis->object($subcommand, $key));
    }

    /**
     * @param array<mixed>|null $context
     */
    public function open(string $host, int $port = 6379, float $timeout = 0, string|null $persistent_id = null, int $retry_interval = 0, float $read_timeout = 0, array|null $context = null): bool
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    /**
     * @param array<mixed>|null $context
     */
    public function pconnect(string $host, int $port = 6379, float $timeout = 0, string|null $persistent_id = null, int $retry_interval = 0, float $read_timeout = 0, array|null $context = null): bool
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    public function persist(string $key): Redis|bool
    {
        return $this->one(static fn(Redis $redis): Redis|bool => $redis->persist($key));
    }

    public function pexpire(string $key, int $timeout, string|null $mode = null): bool
    {
        $given = func_get_args();
        $answer = $this->now(__FUNCTION__, static fn(Redis $redis): mixed => self::named($redis, 'pexpire', $given));

        return $answer === true ? $answer : false;
    }

    public function pexpireAt(string $key, int $timestamp, string|null $mode = null): Redis|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'pexpireAt', $given));

        return $answer instanceof Redis || $answer === true ? $answer : false;
    }

    /**
     * @param array<mixed> $elements
     */
    public function pfadd(string $key, array $elements): Redis|int
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'pfadd', [$key, $elements]));

        return $answer instanceof Redis || is_int($answer) ? $answer : 0;
    }

    /**
     * @param array<mixed>|string $key_or_keys
     */
    public function pfcount(array|string $key_or_keys): Redis|int|false
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'pfcount', [$key_or_keys]));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $srckeys
     */
    public function pfmerge(string $dst, array $srckeys): Redis|bool
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'pfmerge', [$dst, $srckeys]));

        return $answer instanceof Redis || $answer === true ? $answer : false;
    }

    public function ping(string|null $message = null): Redis|string|bool
    {
        return $this->one(static fn(Redis $redis): Redis|string|bool => $redis->ping($message));
    }

    /**
     * @param array<mixed>|null $context
     */
    public function popen(string $host, int $port = 6379, float $timeout = 0, string|null $persistent_id = null, int $retry_interval = 0, float $read_timeout = 0, array|null $context = null): bool
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    public function psetex(string $key, int $expire, mixed $value): Redis|bool
    {
        return $this->one(static fn(Redis $redis): Redis|bool => $redis->psetex($key, $expire, $value));
    }

    /**
     * @param array<mixed> $patterns
     */
    public function psubscribe(array $patterns, callable $cb): bool
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    public function pttl(string $key): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->pttl($key));
    }

    public function publish(string $channel, string $message): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->publish($channel, $message));
    }

    public function pubsub(string $command, mixed $arg = null): mixed
    {
        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'pubsub', $given));
    }

    /**
     * @param array<mixed> $patterns
     *
     * @return Redis|array<mixed>|bool
     */
    public function punsubscribe(array $patterns): Redis|array|bool
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    /**
     * @return Redis|array<mixed>|string|bool
     */
    public function rPop(string $key, int $count = 0): Redis|array|string|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'rPop', $given));

        return $answer instanceof Redis || is_array($answer) || is_string($answer) || $answer === true ? $answer : false;
    }

    public function randomKey(): Redis|string|false
    {
        return $this->one(static fn(Redis $redis): Redis|string|false => $redis->randomKey());
    }

    public function rawcommand(string $command, mixed ...$args): mixed
    {
        return $this->alone(__FUNCTION__, static fn(Redis $redis): mixed => $redis->rawcommand($command, ...$args));
    }

    public function rename(string $old_name, string $new_name): Redis|bool
    {
        return $this->one(static fn(Redis $redis): Redis|bool => $redis->rename($old_name, $new_name));
    }

    public function renameNx(string $key_src, string $key_dst): Redis|bool
    {
        return $this->one(static fn(Redis $redis): Redis|bool => $redis->renameNx($key_src, $key_dst));
    }

    public function reset(): Redis|bool
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    /**
     * @param array<mixed>|null $options
     */
    public function restore(string $key, int $ttl, string $value, array|null $options = null): Redis|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'restore', $given));

        return $answer instanceof Redis || $answer === true ? $answer : false;
    }

    public function role(): mixed
    {
        return $this->one(static fn(Redis $redis): mixed => $redis->role());
    }

    public function rpoplpush(string $srckey, string $dstkey): Redis|string|false
    {
        return $this->one(static fn(Redis $redis): Redis|string|false => $redis->rpoplpush($srckey, $dstkey));
    }

    /**
     * @param mixed ...$other_values
     */
    public function sAdd(string $key, mixed $value, mixed ...$other_values): Redis|int|false
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'sAdd', [$key, $value, ...$other_values]));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $values
     */
    public function sAddArray(string $key, array $values): int
    {
        $answer = $this->now(__FUNCTION__, static fn(Redis $redis): mixed => self::named($redis, 'sAddArray', [$key, $values]));

        return is_int($answer) ? $answer : 0;
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function sDiff(string $key, string ...$other_keys): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->sDiff($key, ...$other_keys));
    }

    public function sDiffStore(string $dst, string $key, string ...$other_keys): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->sDiffStore($dst, $key, ...$other_keys));
    }

    /**
     * @param array<mixed>|string $key
     *
     * @return Redis|array<mixed>|false
     */
    public function sInter(array|string $key, string ...$other_keys): Redis|array|false
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'sInter', [$key, ...$other_keys]));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $keys
     */
    public function sintercard(array $keys, int $limit = -1): Redis|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'sintercard', $given));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    /**
     * @param array<mixed>|string $key
     */
    public function sInterStore(array|string $key, string ...$other_keys): Redis|int|false
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'sInterStore', [$key, ...$other_keys]));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function sMembers(string $key): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->sMembers($key));
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function sMisMember(string $key, string $member, string ...$other_members): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->sMisMember($key, $member, ...$other_members));
    }

    public function sMove(string $src, string $dst, mixed $value): Redis|bool
    {
        return $this->one(static fn(Redis $redis): Redis|bool => $redis->sMove($src, $dst, $value));
    }

    /**
     * @return Redis|array<mixed>|string|false
     */
    public function sPop(string $key, int $count = 0): Redis|array|string|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'sPop', $given));

        return $answer instanceof Redis || is_array($answer) || is_string($answer) ? $answer : false;
    }

    /**
     * @return Redis|array<mixed>|string|false
     */
    public function sRandMember(string $key, int $count = 0): Redis|array|string|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'sRandMember', $given));

        return $answer instanceof Redis || is_array($answer) || is_string($answer) ? $answer : false;
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function sUnion(string $key, string ...$other_keys): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->sUnion($key, ...$other_keys));
    }

    public function sUnionStore(string $dst, string $key, string ...$other_keys): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->sUnionStore($dst, $key, ...$other_keys));
    }

    public function save(): Redis|bool
    {
        return $this->one(static fn(Redis $redis): Redis|bool => $redis->save());
    }

    /**
     * @return array<mixed>|false
     */
    public function scan(string|int|null &$iterator, string|null $pattern = null, int $count = 0, string|null $type = null): array|false
    {
        return $this->now(__FUNCTION__, static function (Redis $redis) use (&$iterator, $pattern, $count, $type): array|false {
            return $redis->scan($iterator, $pattern, $count, $type);
        });
    }

    public function scard(string $key): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->scard($key));
    }

    public function script(string $command, mixed ...$args): mixed
    {
        return $this->one(static fn(Redis $redis): mixed => $redis->script($command, ...$args));
    }

    public function select(int $db): Redis|bool
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    /**
     * @param mixed $options
     */
    public function set(string $key, mixed $value, mixed $options = null): Redis|string|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'set', $given));

        return $answer instanceof Redis || is_string($answer) || $answer === true ? $answer : false;
    }

    public function setBit(string $key, int $idx, bool $value): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->setBit($key, $idx, $value));
    }

    public function setRange(string $key, int $index, string $value): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->setRange($key, $index, $value));
    }

    public function setOption(int $option, mixed $value): bool
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    public function setex(string $key, int $expire, mixed $value): mixed
    {
        return $this->one(static fn(Redis $redis): mixed => $redis->setex($key, $expire, $value));
    }

    public function setnx(string $key, mixed $value): Redis|bool
    {
        return $this->one(static fn(Redis $redis): Redis|bool => $redis->setnx($key, $value));
    }

    public function sismember(string $key, mixed $value): Redis|bool
    {
        return $this->one(static fn(Redis $redis): Redis|bool => $redis->sismember($key, $value));
    }

    public function slaveof(string|null $host = null, int $port = 6379): Redis|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'slaveof', $given));

        return $answer instanceof Redis || $answer === true ? $answer : false;
    }

    public function replicaof(string|null $host = null, int $port = 6379): Redis|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'replicaof', $given));

        return $answer instanceof Redis || $answer === true ? $answer : false;
    }

    /**
     * @param array<mixed>|string $key_or_array
     */
    public function touch(array|string $key_or_array, string ...$more_keys): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->touch($key_or_array, ...$more_keys));
    }

    public function slowlog(string $operation, int $length = 0): mixed
    {
        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'slowlog', $given));
    }

    /**
     * @param array<mixed>|null $options
     */
    public function sort(string $key, array|null $options = null): mixed
    {
        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'sort', $given));
    }

    /**
     * @param array<mixed>|null $options
     */
    public function sort_ro(string $key, array|null $options = null): mixed
    {
        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'sort_ro', $given));
    }

    /**
     * @return array<mixed>
     */
    public function sortAsc(string $key, string|null $pattern = null, mixed $get = null, int $offset = -1, int $count = -1, string|null $store = null): array
    {
        $given = func_get_args();
        $answer = $this->now(__FUNCTION__, static fn(Redis $redis): mixed => self::named($redis, 'sortAsc', $given));

        return is_array($answer) ? $answer : [];
    }

    /**
     * @return array<mixed>
     */
    public function sortAscAlpha(string $key, string|null $pattern = null, mixed $get = null, int $offset = -1, int $count = -1, string|null $store = null): array
    {
        $given = func_get_args();
        $answer = $this->now(__FUNCTION__, static fn(Redis $redis): mixed => self::named($redis, 'sortAscAlpha', $given));

        return is_array($answer) ? $answer : [];
    }

    /**
     * @return array<mixed>
     */
    public function sortDesc(string $key, string|null $pattern = null, mixed $get = null, int $offset = -1, int $count = -1, string|null $store = null): array
    {
        $given = func_get_args();
        $answer = $this->now(__FUNCTION__, static fn(Redis $redis): mixed => self::named($redis, 'sortDesc', $given));

        return is_array($answer) ? $answer : [];
    }

    /**
     * @return array<mixed>
     */
    public function sortDescAlpha(string $key, string|null $pattern = null, mixed $get = null, int $offset = -1, int $count = -1, string|null $store = null): array
    {
        $given = func_get_args();
        $answer = $this->now(__FUNCTION__, static fn(Redis $redis): mixed => self::named($redis, 'sortDescAlpha', $given));

        return is_array($answer) ? $answer : [];
    }

    public function srem(string $key, mixed $value, mixed ...$other_values): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->srem($key, $value, ...$other_values));
    }

    /**
     * @return array<mixed>|false
     */
    public function sscan(string $key, string|int|null &$iterator, string|null $pattern = null, int $count = 0): array|false
    {
        return $this->now(__FUNCTION__, static function (Redis $redis) use ($key, &$iterator, $pattern, $count): array|false {
            return $redis->sscan($key, $iterator, $pattern, $count);
        });
    }

    /**
     * @param array<mixed> $channels
     */
    public function ssubscribe(array $channels, callable $cb): bool
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    public function strlen(string $key): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->strlen($key));
    }

    /**
     * @param array<mixed> $channels
     */
    public function subscribe(array $channels, callable $cb): bool
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    /**
     * @param array<mixed> $channels
     *
     * @return Redis|array<mixed>|bool
     */
    public function sunsubscribe(array $channels): Redis|array|bool
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    public function swapdb(int $src, int $dst): Redis|bool
    {
        return $this->one(static fn(Redis $redis): Redis|bool => $redis->swapdb($src, $dst));
    }

    /**
     * @return Redis|array<mixed>
     */
    public function time(): Redis|array
    {
        return $this->one(static fn(Redis $redis): Redis|array => $redis->time());
    }

    public function ttl(string $key): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->ttl($key));
    }

    public function type(string $key): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->type($key));
    }

    /**
     * @param array<mixed>|string $key
     */
    public function unlink(array|string $key, string ...$other_keys): Redis|int|false
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'unlink', [$key, ...$other_keys]));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $channels
     *
     * @return Redis|array<mixed>|bool
     */
    public function unsubscribe(array $channels): Redis|array|bool
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    public function unwatch(): Redis|bool
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    /**
     * @param array<mixed>|string $key
     */
    public function watch(array|string $key, string ...$other_keys): Redis|bool
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    public function wait(int $numreplicas, int $timeout): int|false
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    /**
     * @param array<mixed> $ids
     */
    public function xack(string $key, string $group, array $ids): int|false
    {
        return $this->now(__FUNCTION__, static fn(Redis $redis): int|false => $redis->xack($key, $group, $ids));
    }

    /**
     * @param array<mixed> $values
     */
    public function xadd(string $key, string $id, array $values, int $maxlen = 0, bool $approx = false, bool $nomkstream = false): Redis|string|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'xadd', $given));

        return $answer instanceof Redis || is_string($answer) ? $answer : false;
    }

    /**
     * @return Redis|array<mixed>|bool
     */
    public function xautoclaim(string $key, string $group, string $consumer, int $min_idle, string $start, int $count = -1, bool $justid = false): Redis|array|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'xautoclaim', $given));

        return $answer instanceof Redis || is_array($answer) || $answer === true ? $answer : false;
    }

    /**
     * @param array<mixed> $ids
     * @param array<mixed> $options
     *
     * @return Redis|array<mixed>|bool
     */
    public function xclaim(string $key, string $group, string $consumer, int $min_idle, array $ids, array $options): Redis|array|bool
    {
        return $this->one(static fn(Redis $redis): Redis|array|bool => $redis->xclaim($key, $group, $consumer, $min_idle, $ids, $options));
    }

    /**
     * @param array<mixed> $ids
     */
    public function xdel(string $key, array $ids): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->xdel($key, $ids));
    }

    public function xgroup(string $operation, string|null $key = null, string|null $group = null, string|null $id_or_consumer = null, bool $mkstream = false, int $entries_read = -2): mixed
    {
        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'xgroup', $given));
    }

    public function xinfo(string $operation, string|null $arg1 = null, string|null $arg2 = null, int $count = -1): mixed
    {
        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'xinfo', $given));
    }

    public function xlen(string $key): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->xlen($key));
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function xpending(string $key, string $group, string|null $start = null, string|null $end = null, int $count = -1, string|null $consumer = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'xpending', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @return Redis|array<mixed>|bool
     */
    public function xrange(string $key, string $start, string $end, int $count = -1): Redis|array|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'xrange', $given));

        return $answer instanceof Redis || is_array($answer) || $answer === true ? $answer : false;
    }

    /**
     * @param array<mixed> $streams
     *
     * @return Redis|array<mixed>|bool
     */
    public function xread(array $streams, int $count = -1, int $block = -1): Redis|array|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'xread', $given));

        return $answer instanceof Redis || is_array($answer) || $answer === true ? $answer : false;
    }

    /**
     * @param array<mixed> $streams
     *
     * @return Redis|array<mixed>|bool
     */
    public function xreadgroup(string $group, string $consumer, array $streams, int $count = 1, int $block = 1): Redis|array|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'xreadgroup', $given));

        return $answer instanceof Redis || is_array($answer) || $answer === true ? $answer : false;
    }

    /**
     * @return Redis|array<mixed>|bool
     */
    public function xrevrange(string $key, string $end, string $start, int $count = -1): Redis|array|bool
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'xrevrange', $given));

        return $answer instanceof Redis || is_array($answer) || $answer === true ? $answer : false;
    }

    /**
     * @param array<mixed> $values
     * @param array<mixed>|null $options
     */
    public function vadd(string $key, array $values, mixed $element, array|null $options = null): Redis|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'vadd', $given));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    /**
     * @param array<mixed>|null $options
     *
     * @return Redis|array<mixed>|false
     */
    public function vsim(string $key, mixed $member, array|null $options = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'vsim', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    public function vcard(string $key): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->vcard($key));
    }

    public function vdim(string $key): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->vdim($key));
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function vinfo(string $key): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->vinfo($key));
    }

    public function vismember(string $key, mixed $member): Redis|bool
    {
        return $this->one(static fn(Redis $redis): Redis|bool => $redis->vismember($key, $member));
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function vemb(string $key, mixed $member, bool $raw = false): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'vemb', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @return Redis|array<mixed>|string|false
     */
    public function vrandmember(string $key, int $count = 0): Redis|array|string|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'vrandmember', $given));

        return $answer instanceof Redis || is_array($answer) || is_string($answer) ? $answer : false;
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function vrange(string $key, string $min, string $max, int $count = -1): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'vrange', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    public function vrem(string $key, mixed $member): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->vrem($key, $member));
    }

    /**
     * @param array<mixed>|string $attributes
     */
    public function vsetattr(string $key, mixed $member, array|string $attributes): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->vsetattr($key, $member, $attributes));
    }

    /**
     * @return Redis|array<mixed>|string|false
     */
    public function vgetattr(string $key, mixed $member, bool $decode = true): Redis|array|string|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'vgetattr', $given));

        return $answer instanceof Redis || is_array($answer) || is_string($answer) ? $answer : false;
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function vlinks(string $key, mixed $member, bool $withscores = false): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'vlinks', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    public function xtrim(string $key, string $threshold, bool $approx = false, bool $minid = false, int $limit = -1): Redis|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'xtrim', $given));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    /**
     * @param array<mixed>|float $score_or_options
     */
    public function zAdd(string $key, array|float $score_or_options, mixed ...$more_scores_and_mems): Redis|int|float|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|float|false => $redis->zAdd($key, $score_or_options, ...$more_scores_and_mems));
    }

    public function zCard(string $key): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->zCard($key));
    }

    public function zCount(string $key, string|int $start, string|int $end): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->zCount($key, $start, $end));
    }

    public function zIncrBy(string $key, float $value, mixed $member): Redis|float|false
    {
        return $this->one(static fn(Redis $redis): Redis|float|false => $redis->zIncrBy($key, $value, $member));
    }

    public function zLexCount(string $key, string $min, string $max): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->zLexCount($key, $min, $max));
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function zMscore(string $key, mixed $member, mixed ...$other_members): Redis|array|false
    {
        return $this->one(static fn(Redis $redis): Redis|array|false => $redis->zMscore($key, $member, ...$other_members));
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function zPopMax(string $key, int|null $count = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'zPopMax', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function zPopMin(string $key, int|null $count = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'zPopMin', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed>|bool|null $options
     *
     * @return Redis|array<mixed>|false
     */
    public function zRange(string $key, string|int $start, string|int $end, array|bool|null $options = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'zRange', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function zRangeByLex(string $key, string $min, string $max, int $offset = -1, int $count = -1): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'zRangeByLex', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $options
     *
     * @return Redis|array<mixed>|false
     */
    public function zRangeByScore(string $key, string $start, string $end, array $options = []): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'zRangeByScore', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed>|bool|null $options
     */
    public function zrangestore(string $dstkey, string $srckey, string $start, string $end, array|bool|null $options = null): Redis|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'zrangestore', $given));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    /**
     * @param array<mixed>|null $options
     *
     * @return Redis|array<mixed>|string
     */
    public function zRandMember(string $key, array|null $options = null): Redis|array|string
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'zRandMember', $given));

        return $answer instanceof Redis || is_array($answer) || is_string($answer) ? $answer : '';
    }

    public function zRank(string $key, mixed $member): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->zRank($key, $member));
    }

    /**
     * @param mixed $key
     * @param mixed $member
     * @param mixed ...$other_members
     */
    public function zRem(mixed $key, mixed $member, mixed ...$other_members): Redis|int|false
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'zRem', [$key, $member, ...$other_members]));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    public function zRemRangeByLex(string $key, string $min, string $max): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->zRemRangeByLex($key, $min, $max));
    }

    public function zRemRangeByRank(string $key, int $start, int $end): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->zRemRangeByRank($key, $start, $end));
    }

    public function zRemRangeByScore(string $key, string $start, string $end): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->zRemRangeByScore($key, $start, $end));
    }

    /**
     * @param mixed $scores
     *
     * @return Redis|array<mixed>|false
     */
    public function zRevRange(string $key, int $start, int $end, mixed $scores = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'zRevRange', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function zRevRangeByLex(string $key, string $max, string $min, int $offset = -1, int $count = -1): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'zRevRangeByLex', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed>|bool $options
     *
     * @return Redis|array<mixed>|false
     */
    public function zRevRangeByScore(string $key, string $max, string $min, array|bool $options = []): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'zRevRangeByScore', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    public function zRevRank(string $key, mixed $member): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->zRevRank($key, $member));
    }

    public function zScore(string $key, mixed $member): Redis|float|false
    {
        return $this->one(static fn(Redis $redis): Redis|float|false => $redis->zScore($key, $member));
    }

    /**
     * @param array<mixed> $keys
     * @param array<mixed>|null $options
     *
     * @return Redis|array<mixed>|false
     */
    public function zdiff(array $keys, array|null $options = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'zdiff', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $keys
     */
    public function zdiffstore(string $dst, array $keys): Redis|int|false
    {
        return $this->one(static fn(Redis $redis): Redis|int|false => $redis->zdiffstore($dst, $keys));
    }

    /**
     * @param array<mixed> $keys
     * @param array<mixed>|null $weights
     * @param array<mixed>|null $options
     *
     * @return Redis|array<mixed>|false
     */
    public function zinter(array $keys, array|null $weights = null, array|null $options = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'zinter', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $keys
     */
    public function zintercard(array $keys, int $limit = -1): Redis|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'zintercard', $given));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $keys
     * @param array<mixed>|null $weights
     */
    public function zinterstore(string $dst, array $keys, array|null $weights = null, string|null $aggregate = null): Redis|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'zinterstore', $given));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function zscan(string $key, string|int|null &$iterator, string|null $pattern = null, int $count = 0): Redis|array|false
    {
        return $this->now(__FUNCTION__, static function (Redis $redis) use ($key, &$iterator, $pattern, $count): Redis|array|false {
            return $redis->zscan($key, $iterator, $pattern, $count);
        });
    }

    /**
     * @param array<mixed> $keys
     * @param array<mixed>|null $weights
     * @param array<mixed>|null $options
     *
     * @return Redis|array<mixed>|false
     */
    public function zunion(array $keys, array|null $weights = null, array|null $options = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'zunion', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $keys
     * @param array<mixed>|null $weights
     */
    public function zunionstore(string $dst, array $keys, array|null $weights = null, string|null $aggregate = null): Redis|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'zunionstore', $given));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    public function _digest(mixed $value): string
    {
        $answer = $this->now(__FUNCTION__, static fn(Redis $redis): mixed => self::named($redis, '_digest', [$value]));

        return is_string($answer) ? $answer : '';
    }

    /**
     * @param array<mixed>|null $options
     *
     * @return Redis|array<mixed>|false
     */
    public function bitrangeintarray(string $key, int $start, int $end, array|null $options = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'bitrangeintarray', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * SCAN answers an iterator that goes on asking the connection it was made on, which is another's by then.
     *
     * @param array<mixed>|null $options
     */
    public function bless(string $command, string|int|null $key = null, string|null $directive = null, array|null $options = null): mixed
    {
        if (strcasecmp($command, 'SCAN') === 0) {
            throw LentConnectionException::refused(__FUNCTION__);
        }

        $given = func_get_args();

        return $this->one(static fn(Redis $redis): mixed => self::named($redis, 'bless', $given));
    }

    /**
     * @param array<mixed>|null $options
     *
     * @return Redis|array<mixed>|false
     */
    public function lmovem(string $src, string $dst, string $wherefrom, string $whereto, array|null $options = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'lmovem', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed>|null $options
     *
     * @return Redis|array<mixed>|false
     */
    public function blmovem(string $src, string $dst, string $wherefrom, string $whereto, float $timeout, array|null $options = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'blmovem', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed>|null $options
     */
    public function delex(string $key, array|null $options = null): Redis|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'delex', $given));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    public function digest(string $key): Redis|string|false
    {
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'digest', [$key]));

        return $answer instanceof Redis || is_string($answer) ? $answer : false;
    }

    /**
     * @return Redis|array<mixed>|false
     */
    public function gcra(string $key, int $maxBurst, int $requestsPerPeriod, int $period, int $tokens = 0): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'gcra', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * Its fieldsets live as long as the connection they were prepared on.
     *
     * @param array<mixed> $fields
     */
    public function himport(string $op, string|null $hash = null, string|null $fieldset = null, array $fields = []): Redis|bool|int
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    /**
     * @param array<mixed>|null $options
     *
     * @return Redis|array<mixed>|false
     */
    public function incrEx(string $key, int|float|null $value = null, array|null $options = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'incrEx', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $key_vals
     * @param array<mixed>|int|float|null $expiry
     */
    public function msetex(array $key_vals, int|float|array|null $expiry = null): Redis|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'msetex', $given));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    public function reconnect(): bool
    {
        throw LentConnectionException::refused(__FUNCTION__);
    }

    /**
     * @param array<mixed> $keys
     * @param array<mixed>|null $options
     */
    public function sdiffcard(array $keys, array|null $options = null): Redis|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'sdiffcard', $given));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $keys
     * @param array<mixed>|null $options
     */
    public function sunioncard(array $keys, array|null $options = null): Redis|int|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'sunioncard', $given));

        return $answer instanceof Redis || is_int($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $ids
     *
     * @return Redis|array<mixed>|false
     */
    public function xackdel(string $key, string $group, array $ids, string|null $mode = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'xackdel', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * @param array<mixed> $ids
     *
     * @return Redis|array<mixed>|false
     */
    public function xdelex(string $key, array $ids, string|null $mode = null): Redis|array|false
    {
        $given = func_get_args();
        $answer = $this->one(static fn(Redis $redis): mixed => self::named($redis, 'xdelex', $given));

        return $answer instanceof Redis || is_array($answer) ? $answer : false;
    }

    /**
     * One command: sent and answered now, or put with those that wait for exec().
     *
     * @template T
     *
     * @param Closure(Redis): T $command
     *
     * @return T|self
     */
    private function one(Closure $command): mixed
    {
        if ($this->isQueueing()) {
            $this->queues[$this->lender->who()][] = $command;

            return $this;
        }

        return $this->answered($command);
    }

    /**
     * One command whose answer is needed at once, so it cannot wait for exec().
     *
     * @template T
     *
     * @param Closure(Redis): T $command
     *
     * @throws LentConnectionException When a MULTI or a pipeline is open
     *
     * @return T
     */
    private function now(string $name, Closure $command): mixed
    {
        if ($this->isQueueing()) {
            throw LentConnectionException::notQueued($name);
        }

        return $this->answered($command);
    }

    /**
     * One command that may change its connection, which is cleaned before anyone else has it.
     *
     * @template T
     *
     * @param Closure(Redis): T $command
     *
     * @throws LentConnectionException When a MULTI or a pipeline is open
     *
     * @return T
     */
    private function alone(string $name, Closure $command): mixed
    {
        if ($this->isQueueing()) {
            throw LentConnectionException::notQueued($name);
        }

        return $this->lender->lend(fn(RedisConnection $connection): mixed => $this->heard($connection->getClient(), $command));
    }

    /**
     * @template T
     *
     * @param Closure(Redis): T $command
     *
     * @return T
     */
    private function answered(Closure $command): mixed
    {
        return $this->lender->lend(fn(RedisConnection $connection): mixed => $connection->plainly(fn(Redis $redis): mixed => $this->heard($redis, $command)));
    }

    /**
     * Runs the command and takes its error off the connection, which the next borrower must not find.
     *
     * @template T
     *
     * @param Closure(Redis): T $command
     *
     * @return T
     */
    private function heard(Redis $redis, Closure $command): mixed
    {
        $answer = $command($redis);
        $error = $redis->getLastError();

        if ($error !== null) {
            $redis->clearLastError();
            $this->lastError = $error;
        }

        return $answer;
    }

    /**
     * A command that the analyser's own map of ext-redis lacks or has otherwise than the extension: called by its
     * name, and its answer narrowed where it is given back. Those with optional arguments too, with only what the
     * caller gave: ext-redis answers some of them otherwise when a default is written out.
     *
     * @param array<mixed> $arguments
     */
    private static function named(Redis $redis, string $command, array $arguments): mixed
    {
        $call = [$redis, $command];

        return is_callable($call) ? $call(...$arguments) : throw LentConnectionException::unknown($command);
    }

    private function isQueueing(): bool
    {
        return isset($this->queues[$this->lender->who()]);
    }

    private function forget(): void
    {
        unset($this->queues[$this->lender->who()], $this->modes[$this->lender->who()]);
    }
}
