<?php

declare(strict_types=1);

/**
 * Matching a password against a range without ever sending it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Tests\Unit;

use PHPdot\Password\Breach\FakeBreachLookup;
use PHPdot\Password\Breach\NoRangeSource;
use PHPdot\Password\Breach\RangeBreachLookup;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BreachLookupTest extends TestCase
{
    private const string RANGE = "0018A45C4D1DEF81644B54AB7F969B88D65:1\r\n00D4F6E8FA6EECAD2A3AA415EEC418D38EC:0\r\n011053FD0102E94D6AE2F8B83D76FAF94F6:3861493\r\n";

    #[Test]
    public function aSuffixWithACountIsListed(): void
    {
        self::assertTrue(RangeBreachLookup::listed(self::RANGE, '0018A45C4D1DEF81644B54AB7F969B88D65'));
        self::assertTrue(RangeBreachLookup::listed(self::RANGE, '011053fd0102e94d6ae2f8b83d76faf94f6'));
    }

    #[Test]
    public function aPaddingRowAndAnAbsentSuffixAreNotListed(): void
    {
        self::assertFalse(RangeBreachLookup::listed(self::RANGE, '00D4F6E8FA6EECAD2A3AA415EEC418D38EC'));
        self::assertFalse(RangeBreachLookup::listed(self::RANGE, 'FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFF'));
        self::assertFalse(RangeBreachLookup::listed('', '0018A45C4D1DEF81644B54AB7F969B88D65'));
        self::assertFalse(RangeBreachLookup::listed("no colon here\n:5\n", '0018A45C4D1DEF81644B54AB7F969B88D65'));
    }

    #[Test]
    public function onlyTheFirstFiveCharactersOfTheHashLeaveTheServer(): void
    {
        $hash = strtoupper(sha1('correct horse battery'));
        $source = self::source(substr($hash, 5) . ":12\r\n");

        self::assertTrue(new RangeBreachLookup($source)->breached('correct horse battery'));
        self::assertSame([substr($hash, 0, 5)], $source->asked);
        self::assertSame(5, strlen($source->asked[0]));
    }

    #[Test]
    public function aPasswordThatIsNotInItsRangeIsNotBreached(): void
    {
        self::assertFalse(new RangeBreachLookup(self::source(self::RANGE))->breached('correct horse battery'));
        self::assertFalse(new RangeBreachLookup(self::source(substr(strtoupper(sha1('correct horse battery')), 5) . ':0'))->breached('correct horse battery'), 'its row is padding');
    }

    #[Test]
    public function aSourceThatCannotAnswerIsNoAnswerNotAnAllClear(): void
    {
        self::assertNull(new RangeBreachLookup(self::source(null))->breached('correct horse battery'));
    }

    #[Test]
    public function withoutAConfiguredSourceNothingIsFoundAndNothingIsAsked(): void
    {
        self::assertFalse(new RangeBreachLookup(new NoRangeSource())->breached('password'));
    }

    #[Test]
    public function theFakeKnowsWhatItWasGivenAndRemembersWhatItWasAsked(): void
    {
        $fake = new FakeBreachLookup(['breached-in-2019']);

        self::assertTrue($fake->breached('breached-in-2019'));
        self::assertFalse($fake->breached('correct horse battery'));
        self::assertNull(new FakeBreachLookup(['breached-in-2019'], away: true)->breached('breached-in-2019'));
        self::assertSame(['breached-in-2019', 'correct horse battery'], $fake->asked);
    }

    private static function source(string|null $range): RecordingSource
    {
        return new RecordingSource($range);
    }
}
