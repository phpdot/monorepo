<?php

declare(strict_types=1);

/**
 * A call a pooled connection cannot answer: it goes to whichever connection is free, for that one command.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Redis\Exception;

final class LentConnectionException extends RedisException
{
    /**
     * The command changes, or speaks of, the connection it runs on, and the next command runs on another.
     */
    public static function refused(string $command): self
    {
        return new self("Redis::{$command}() is about one connection, and a pooled one is taken for each command. Run it, with the commands that need it, inside RedisConnection::together().");
    }

    public static function unknown(string $command): self
    {
        return new self("Redis::{$command}() is not in ext-redis " . phpversion('redis') . ', the version installed here.');
    }

    public static function notQueued(string $command): self
    {
        return new self("Redis::{$command}() cannot wait in a MULTI or a pipeline of a pooled connection: ask it before, or inside RedisConnection::together().");
    }

    public static function alreadyQueueing(): self
    {
        return new self('A MULTI or a pipeline is already open on this connection: end it with exec() or discard() first.');
    }

    public static function notQueueing(): self
    {
        return new self('There is no MULTI and no pipeline to end: exec() came without one.');
    }

    /**
     * A second connection asked for while one is held: with every connection held so, none would ever be free.
     */
    public static function insideTogether(): self
    {
        return new self('Inside RedisConnection::together() every command goes to the client it is given; another would wait for a second connection while holding the first.');
    }
}
