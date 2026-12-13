<?php

declare(strict_types=1);

/**
 * The cut-off: a mark made for an identity voids every sign-in begun before it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\Authentication;

use PHPdot\Iam\Authentication\CacheSignInCutoff;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Tests\Support\ArrayCache;
use PHPdot\Iam\Tests\Support\TickingClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CacheSignInCutoffTest extends TestCase
{
    #[Test]
    public function aMarkVoidsWhatBeganBeforeItOrWithItForThatIdentityAlone(): void
    {
        $clock = new TickingClock();
        $cache = new ArrayCache(static fn(): int => $clock->at);
        $cutoff = new CacheSignInCutoff($cache, new IamConfig(), clock: $clock);
        $began = (float) $clock->at;

        self::assertFalse($cutoff->before('ada', 'user', $began), 'nothing was marked');

        $clock->pass(10);
        $cutoff->mark('ada', 'user');

        self::assertTrue($cutoff->before('ada', 'user', $began));
        self::assertTrue($cutoff->before('ada', 'user', (float) $clock->at), 'begun at the very moment of the mark');
        self::assertTrue($cutoff->before('ada', 'user', 0.0), 'a sign-in that does not say when it began');
        self::assertFalse($cutoff->before('ada', 'user', $clock->at + 0.000001), 'begun after it');

        foreach ([['Ada', 'user'], ['ada ', 'user'], ['ada', 'admin'], ['bob', 'user']] as [$id, $type]) {
            self::assertFalse($cutoff->before($id, $type, $began), "{$type}:{$id}");
        }

        $clock->pass(900);

        self::assertFalse($cutoff->before('ada', 'user', $began), 'the mark lives as long as the setting says, longer than any waiting sign-in');
        self::assertStringNotContainsString('ada', implode(' ', array_keys($cache->kept)), 'the key does not carry the id');
    }

    #[Test]
    public function aLaterMarkReplacesTheEarlierOneAndADamagedOneVoidsEverything(): void
    {
        $clock = new TickingClock();
        $cache = new ArrayCache(static fn(): int => $clock->at);
        $cutoff = new CacheSignInCutoff($cache, new IamConfig(cutoffSeconds: 60), clock: $clock);

        $cutoff->mark('ada', 'user');
        $between = $clock->at + 5.0;
        $clock->pass(10);

        self::assertFalse($cutoff->before('ada', 'user', $between));

        $cutoff->mark('ada', 'user');

        self::assertTrue($cutoff->before('ada', 'user', $between));

        $cache->kept[(string) array_key_first($cache->kept)]['value'] = ['not a time'];

        self::assertTrue($cutoff->before('ada', 'user', $clock->at + 100.0), 'a mark that cannot be read is not read as no mark');
    }
}
