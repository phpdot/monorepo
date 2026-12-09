<?php

declare(strict_types=1);

/**
 * What every store must do, run against each of them.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\RateLimit\Tests\Support;

use PHPdot\RateLimit\Contract\LimitStoreInterface;
use PHPUnit\Framework\Attributes\Test;

trait LimitStoreCases
{
    abstract protected function store(): LimitStoreInterface;

    abstract protected function key(): string;

    #[Test]
    public function itCountsEveryUseAndTheWindowEndsWhenTheFirstOneSaid(): void
    {
        $store = $this->store();

        self::assertSame(0, $store->used($this->key()));
        self::assertSame(0, $store->left($this->key()));
        self::assertSame(1, $store->count($this->key(), 60));
        self::assertSame(2, $store->count($this->key(), 3600));
        self::assertSame(3, $store->count($this->key(), 3600));
        self::assertSame(3, $store->used($this->key()));
        self::assertGreaterThan(50, $store->left($this->key()));
        self::assertLessThanOrEqual(60, $store->left($this->key()), 'a later use never moves the end of the window');
    }

    #[Test]
    public function aUseTakenBackNoLongerCountsAndNeverGoesBelowZero(): void
    {
        $store = $this->store();
        $store->count($this->key(), 60);
        $store->count($this->key(), 60);

        $store->uncount($this->key());
        self::assertSame(1, $store->used($this->key()));
        self::assertGreaterThan(50, $store->left($this->key()), 'taking one back keeps the window');

        $store->uncount($this->key());
        $store->uncount($this->key());
        $store->uncount($this->key());

        self::assertSame(0, $store->used($this->key()));
        self::assertSame(1, $store->count($this->key(), 60));
    }

    #[Test]
    public function takingBackFromNothingCreatesNothing(): void
    {
        $store = $this->store();

        $store->uncount($this->key());

        self::assertSame(0, $store->used($this->key()));
        self::assertSame(0, $store->left($this->key()));
        self::assertSame(1, $store->count($this->key(), 60));
        self::assertGreaterThan(50, $store->left($this->key()));
    }

    #[Test]
    public function clearingStartsAgain(): void
    {
        $store = $this->store();
        $store->count($this->key(), 60);
        $store->count($this->key(), 60);

        $store->clear($this->key());

        self::assertSame(0, $store->used($this->key()));
        self::assertSame(0, $store->left($this->key()));
        self::assertSame(1, $store->count($this->key(), 60));
    }

    #[Test]
    public function oneNameNeverCountsAgainstAnother(): void
    {
        $store = $this->store();
        $store->count($this->key(), 60);

        self::assertSame(1, $store->count($this->key() . ':other', 60));
        $store->clear($this->key() . ':other');
    }

    #[Test]
    public function aWindowIsNeverShorterThanASecond(): void
    {
        $store = $this->store();

        $store->count($this->key(), 0);

        self::assertSame(1, $store->left($this->key()));
    }
}
