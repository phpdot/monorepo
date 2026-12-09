<?php

declare(strict_types=1);

/**
 * The in-memory store, and what the passing of time does to a window.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\RateLimit\Tests\Unit;

use PHPdot\RateLimit\Contract\LimitStoreInterface;
use PHPdot\RateLimit\Store\MemoryLimitStore;
use PHPdot\RateLimit\Tests\Support\LimitStoreCases;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MemoryLimitStoreTest extends TestCase
{
    use LimitStoreCases;

    private MemoryLimitStore $store;

    protected function setUp(): void
    {
        $this->store = new MemoryLimitStore();
    }

    #[Test]
    public function whenTheWindowEndsTheCountStartsAgain(): void
    {
        $now = 1_000;
        $store = new MemoryLimitStore(static function () use (&$now): int {
            return $now;
        });

        $store->count('k', 60);
        $store->count('k', 60);
        $now = 1_059;
        self::assertSame(2, $store->used('k'));
        self::assertSame(1, $store->left('k'));

        $now = 1_060;
        self::assertSame(0, $store->used('k'));
        self::assertSame(0, $store->left('k'));
        self::assertSame(1, $store->count('k', 60));
        self::assertSame(60, $store->left('k'));
    }

    protected function store(): LimitStoreInterface
    {
        return $this->store;
    }

    protected function key(): string
    {
        return 'test:name';
    }
}
