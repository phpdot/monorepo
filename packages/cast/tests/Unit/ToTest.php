<?php

declare(strict_types=1);

/**
 * To narrows a mixed value to the type asked for, or answers the caller's default.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cast\Tests\Unit;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use PHPdot\Cast\To;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Stringable;

final class ToTest extends TestCase
{
    /**
     * @return array<string, array{mixed, string}>
     */
    public static function strings(): array
    {
        $readable = new class implements Stringable {
            public function __toString(): string
            {
                return ' spoken ';
            }
        };

        return [
            'a string, trimmed' => ['  net  ', 'net'],
            'an integer' => [42, '42'],
            'a float' => [1.5, '1.5'],
            'true' => [true, 'true'],
            'false' => [false, 'false'],
            'an object that reads as text' => [$readable, 'spoken'],
            'null' => [null, 'fallback'],
            'a list' => [['x'], 'fallback'],
            'a map' => [['email' => 'a@b.c'], 'fallback'],
            'an object that does not read as text' => [new stdClass(), 'fallback'],
        ];
    }

    #[Test]
    #[DataProvider('strings')]
    public function stringReadsScalarsAndTextAndAnswersTheDefaultForTheRest(mixed $value, string $expected): void
    {
        self::assertSame($expected, To::string($value, 'fallback'));
    }

    #[Test]
    public function stringKeepsItsSpacesWhenAsked(): void
    {
        self::assertSame('  net  ', To::string('  net  ', trim: false));
    }

    #[Test]
    public function anArrayIsNeverPassedOffAsAString(): void
    {
        self::assertSame('', To::string(['x']));
        self::assertNull(To::nullIfBlank(['x']));
    }

    #[Test]
    public function nullIfBlankKeepsZeroButDropsEmpty(): void
    {
        self::assertSame('0', To::nullIfBlank('0'));
        self::assertSame('0', To::nullIfBlank(0));
        self::assertNull(To::nullIfBlank('   '));
        self::assertNull(To::nullIfBlank(null));
        self::assertSame('   ', To::nullIfBlank('   ', trim: false));
    }

    /**
     * @return array<string, array{mixed, int}>
     */
    public static function integers(): array
    {
        return [
            'an integer' => [7, 7],
            'a numeric string' => ['7', 7],
            'a padded string' => [' 7 ', 7],
            'a whole float string' => ['7.0', 7],
            'a negative' => ['-3', -3],
            'a float' => [7.9, 7],
            'true' => [true, 1],
            'false' => [false, 0],
            'a lossy string' => ['7.5', -1],
            'not a number' => ['seven', -1],
            'empty' => ['', -1],
            'null' => [null, -1],
            'a list' => [[7], -1],
        ];
    }

    #[Test]
    #[DataProvider('integers')]
    public function intRefusesALossyCast(mixed $value, int $expected): void
    {
        self::assertSame($expected, To::int($value, -1));
    }

    #[Test]
    public function intKeepsAbsentDistinctFromZero(): void
    {
        self::assertSame(0, To::int('7.5'));
        self::assertNull(To::int('', null));
        self::assertNull(To::int(null, null));
        self::assertSame(0, To::int('0', null));
    }

    #[Test]
    public function floatReadsNumbersAndAnswersTheDefaultForTheRest(): void
    {
        self::assertSame(1.5, To::float(1.5));
        self::assertSame(2.0, To::float(2));
        self::assertSame(1.5, To::float(' 1.5 '));
        self::assertSame(1.0, To::float(true));
        self::assertSame(9.9, To::float('x', 9.9));
        self::assertSame(9.9, To::float(null, 9.9));
        self::assertSame(0.0, To::float([1.5]));
    }

    /**
     * @return array<string, array{mixed, bool|null}>
     */
    public static function booleans(): array
    {
        return [
            'true' => [true, true],
            'false' => [false, false],
            'one' => [1, true],
            'zero' => [0, false],
            'on' => ['on', true],
            'YES' => ['YES', true],
            'y' => [' y ', true],
            'the string 1' => ['1', true],
            'off' => ['off', false],
            'No' => ['No', false],
            'n' => ['n', false],
            'the string 0' => ['0', false],
            'empty' => ['', null],
            'another word' => ['maybe', null],
            'null' => [null, null],
            'a list' => [[true], null],
        ];
    }

    #[Test]
    #[DataProvider('booleans')]
    public function boolReadsTheHonestWords(mixed $value, bool|null $expected): void
    {
        self::assertSame($expected, To::bool($value, null));
    }

    #[Test]
    public function boolAnswersFalseByDefault(): void
    {
        self::assertFalse(To::bool('maybe'));
        self::assertTrue(To::bool('maybe', true));
    }

    #[Test]
    public function arrayAnswersAnEmptyArrayForAnythingElse(): void
    {
        self::assertSame(['a' => 1], To::array(['a' => 1]));
        self::assertSame([], To::array('a'));
        self::assertSame([], To::array(null));
    }

    #[Test]
    public function uuidTakesOnlyTheLowercaseShape(): void
    {
        self::assertSame('01a09c49-7767-76ee-b2e8-218162c5ccfc', To::uuid('01a09c49-7767-76ee-b2e8-218162c5ccfc'));
        self::assertNull(To::uuid('01A09C49-7767-76EE-B2E8-218162C5CCFC'));
        self::assertNull(To::uuid("01a09c49-7767-76ee-b2e8-218162c5ccfc\n"));
        self::assertNull(To::uuid('not-a-uuid'));
        self::assertNull(To::uuid(null));
        self::assertNull(To::uuid(['01a09c49-7767-76ee-b2e8-218162c5ccfc']));
    }

    #[Test]
    public function uuidsReadsEveryWayAQueryCanNameThem(): void
    {
        $a = '01a09c49-7767-76ee-b2e8-218162c5ccfc';
        $b = '01a09c49-7767-76ee-b2e8-218162c5ccfd';

        self::assertSame([$a], To::uuids($a));
        self::assertSame([$a, $b], To::uuids("{$a},{$b}"));
        self::assertSame([$a, $b], To::uuids([$a, $b]));
        self::assertSame([$a, $b], To::uuids([strtoupper($a), " {$b} ", $a, 'junk', 7]));
        self::assertSame([], To::uuids(null));
        self::assertSame([], To::uuids([[$a]]));
    }

    #[Test]
    public function idKeepsAnIntegerAndReadsTheRestAsText(): void
    {
        self::assertSame(7, To::id(7));
        self::assertSame('7', To::id('7'));
        self::assertSame('01a09c49', To::id(' 01a09c49 '));
        self::assertSame('', To::id(null));
    }

    #[Test]
    public function integersDropsZeroAndBelow(): void
    {
        self::assertSame([3, 7], To::integers(['3,7', 0, -1]));
        self::assertSame([3], To::integers(3));
        self::assertSame([3, 7], To::integers('3, 7,3,x,7.5'));
        self::assertSame([], To::integers(null));
    }

    /**
     * @return array<string, array{mixed, string|null}>
     */
    public static function instants(): array
    {
        return [
            'ISO with an offset' => ['2026-12-15T11:00:00+02:00', '2026-12-15T09:00:00.000000Z'],
            'ISO in UTC, to the minute' => ['2026-12-15T09:00Z', '2026-12-15T09:00:00.000000Z'],
            'a database timestamptz' => ['2026-12-15 11:00:00.123456+02', '2026-12-15T09:00:00.123456Z'],
            'a database timestamp, read as UTC' => ['2026-12-15 09:00:00', '2026-12-15T09:00:00.000000Z'],
            'milliseconds, as a page writes them' => ['2026-12-15T09:00:00.120Z', '2026-12-15T09:00:00.120000Z'],
            'nanoseconds, cut to microseconds' => ['2026-12-15T09:00:00.123456789-05:30', '2026-12-15T14:30:00.123456Z'],
            'lower-case t and z' => ['2026-12-15t09:00:00z', '2026-12-15T09:00:00.000000Z'],
            'a date only' => ['2026-12-15', null],
            'a day that does not exist' => ['2026-02-30T00:00:00Z', null],
            'a month that does not exist' => ['2026-13-01T00:00:00Z', null],
            'an offset without its colon' => ['2026-12-15T14:30:00+0530', '2026-12-15T09:00:00.000000Z'],
            'an hour that does not exist' => ['2026-12-15T24:00:00Z', null],
            'a minute that does not exist' => ['2026-12-15T09:60:00Z', null],
            'a second that does not exist' => ['2026-12-15T09:00:60Z', null],
            'an offset past fourteen hours' => ['2026-12-15T09:00:00+15:00', null],
            'words' => ['tomorrow', null],
            'blank' => ['  ', null],
            'null' => [null, null],
            'a number' => [1797286058, null],
            'an array' => [['2026-12-15T09:00:00Z'], null],
        ];
    }

    #[Test]
    #[DataProvider('instants')]
    public function instantWritesAnyInstantAsUtcWithMicrosecondsOrNull(mixed $value, string|null $expected): void
    {
        self::assertSame($expected, To::instant($value));
    }

    #[Test]
    public function instantReadsADateTimeInAnyZoneAndAlwaysWritesTheSameWidth(): void
    {
        self::assertSame('2026-12-15T08:00:00.000000Z', To::instant(new DateTimeImmutable('2026-12-15 11:00', new DateTimeZone('Asia/Amman'))));
        self::assertSame('1999-01-01T00:00:00.500000Z', To::instant(new DateTime('1999-01-01 00:00:00.5', new DateTimeZone('UTC'))));
        self::assertSame(27, strlen((string) To::instant('2026-12-15T09:00Z')));
        self::assertLessThan(0, strcmp((string) To::instant('2026-12-15T10:59:59.999999+02:00'), (string) To::instant('2026-12-15T09:00:00Z')), 'the same width sorts as text');
    }
}
