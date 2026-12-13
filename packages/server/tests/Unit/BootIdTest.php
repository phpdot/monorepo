<?php

declare(strict_types=1);

/**
 * BootId is a small value that reads as its string and can mint itself.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server\Tests\Unit;

use PHPdot\Server\BootId;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BootIdTest extends TestCase
{
    #[Test]
    public function itReadsAsTheValueItWasGiven(): void
    {
        $boot = new BootId('a1b2c3d4');

        self::assertSame('a1b2c3d4', $boot->value);
        self::assertSame('node:a1b2c3d4', 'node:' . $boot);
    }

    #[Test]
    public function aMintedIdIsEightHexCharactersAndDiffersEachTime(): void
    {
        $first = BootId::mint();
        $second = BootId::mint();

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}$/D', $first->value);
        self::assertNotSame($first->value, $second->value);
    }

    #[Test]
    public function builtWithNoValueItMintsOneAsTheContainerDoes(): void
    {
        $boot = new BootId();

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}$/D', $boot->value);
        self::assertNotSame($boot->value, new BootId()->value);
    }
}
