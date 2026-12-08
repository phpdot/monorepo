<?php

declare(strict_types=1);

/**
 * The limiter's verbs, the client key, and the configuration it refuses.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\RateLimit\Tests\Unit;

use PHPdot\RateLimit\ClientKey;
use PHPdot\RateLimit\Config\RateLimitConfig;
use PHPdot\RateLimit\Exception\RateLimitException;
use PHPdot\RateLimit\RateLimiter;
use PHPdot\RateLimit\Store\MemoryLimitStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RateLimiterTest extends TestCase
{
    #[Test]
    public function soManyUsesAreAllowedInTheWindowAndTheNextIsNot(): void
    {
        $store = new MemoryLimitStore();
        $limiter = new RateLimiter($store, new RateLimitConfig());

        self::assertSame(0, $limiter->left('signup:a'));
        self::assertTrue($limiter->spend('signup:a', 2, 60));
        self::assertTrue(new RateLimiter($store, new RateLimitConfig())->spend('signup:a', 2, 60), 'another limiter on the same store shares the count');
        self::assertFalse($limiter->spend('signup:a', 2, 60));
        self::assertGreaterThan(50, $limiter->left('signup:a'));
        self::assertLessThanOrEqual(60, $limiter->left('signup:a'));

        $limiter->clear('signup:a');

        self::assertTrue($limiter->spend('signup:a', 2, 60));
    }

    #[Test]
    public function aRefusedUseWasStillCountedSoABurstNeverSlipsPast(): void
    {
        $limiter = new RateLimiter(new MemoryLimitStore(), new RateLimitConfig());

        for ($i = 0; $i < 5; $i++) {
            $limiter->spend('signin:a', 2, 60);
        }

        self::assertSame(5, $limiter->used('signin:a'));
    }

    #[Test]
    public function aRefundGivesTheAttemptBack(): void
    {
        $limiter = new RateLimiter(new MemoryLimitStore(), new RateLimitConfig());

        self::assertTrue($limiter->spend('signin:a', 1, 60));
        $limiter->refund('signin:a');

        self::assertSame(0, $limiter->used('signin:a'));
        self::assertTrue($limiter->spend('signin:a', 1, 60));
        self::assertFalse($limiter->spend('signin:a', 1, 60));
    }

    #[Test]
    public function everyCounterCarriesThePrefixFromConfig(): void
    {
        $store = new MemoryLimitStore();

        new RateLimiter($store, new RateLimitConfig(prefix: 'chat:rate'))->spend('signup:a', 1, 60);

        self::assertSame(1, $store->used('chat:rate:signup:a'));
        self::assertTrue(new RateLimiter($store, new RateLimitConfig(prefix: 'other'))->spend('signup:a', 1, 60), 'two applications on one store do not share a count');
    }

    #[Test]
    public function anIpv4AddressIsItsOwnKey(): void
    {
        self::assertSame('198.51.100.9', ClientKey::of('198.51.100.9'));
    }

    #[Test]
    public function anIpv6AddressIsKeyedByItsWholeBlock(): void
    {
        self::assertSame(ClientKey::of('2001:db8:5:6::1'), ClientKey::of('2001:db8:5:6:ffff:ffff:ffff:ffff'));
        self::assertNotSame(ClientKey::of('2001:db8:5:6::1'), ClientKey::of('2001:db8:5:7::1'));
        self::assertSame('20010db800050006::/64', ClientKey::of('2001:db8:5:6::1'));
    }

    #[Test]
    public function anIpv4AddressWrittenAsIpv6IsTheIpv4Address(): void
    {
        self::assertSame('198.51.100.9', ClientKey::of('::ffff:198.51.100.9'));
        self::assertSame('198.51.100.9', ClientKey::of('::ffff:c633:6409'));
    }

    #[Test]
    public function whatIsNotAnAddressIsOneUnknownClient(): void
    {
        foreach (['', 'nonsense', '198.51.100', '198.51.100.9:443', "198.51.100.9\n", '[::1]'] as $bad) {
            self::assertSame('unknown', ClientKey::of($bad));
        }
    }

    #[Test]
    public function aPathsLimitMustBeWhole(): void
    {
        $config = new RateLimitConfig(paths: ['/oauth/' => ['most' => 20, 'seconds' => 60]]);
        self::assertSame(['/oauth/' => ['most' => 20, 'seconds' => 60]], $config->paths);

        foreach ([
            ['oauth' => ['most' => 20, 'seconds' => 60]],
            [['most' => 20, 'seconds' => 60]],
            ['/oauth/' => [20, 60]],
            ['/oauth/' => ['most' => 0, 'seconds' => 60]],
            ['/oauth/' => ['most' => 20, 'seconds' => 0]],
            ['/oauth/' => ['most' => '20', 'seconds' => 60]],
            ['/oauth/' => 'often'],
        ] as $paths) {
            try {
                new RateLimitConfig(paths: $paths);
                self::fail('an unusable limit was accepted: ' . json_encode($paths));
            } catch (RateLimitException $refused) {
                self::assertStringContainsString('rate-limit configuration', $refused->getMessage());
            }
        }
    }

    #[Test]
    public function aPrefixIsPlain(): void
    {
        $this->expectException(RateLimitException::class);

        new RateLimitConfig(prefix: 'with space');
    }
}
