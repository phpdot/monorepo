<?php

declare(strict_types=1);

namespace PHPdot\Contracts\Tests\Unit\Pagination;

use PHPdot\Contracts\Pagination\WindowPaginator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class WindowPaginatorTest extends TestCase
{
    #[Test]
    public function it_exposes_items_and_both_flags(): void
    {
        $window = new WindowPaginator([['id' => 1], ['id' => 2]], 2, true, false);

        self::assertSame([['id' => 1], ['id' => 2]], $window->items);
        self::assertSame(2, $window->per_page);
        self::assertTrue($window->more_before);
        self::assertFalse($window->more_after);
    }

    #[Test]
    public function it_can_hold_nothing_with_nothing_either_way(): void
    {
        $window = new WindowPaginator([], 50, false, false);

        self::assertSame([], $window->items);
        self::assertFalse($window->more_before);
        self::assertFalse($window->more_after);
    }

    #[Test]
    public function it_encodes_as_the_wire_shape(): void
    {
        $json = json_encode(new WindowPaginator([['id' => 1]], 5, true, false), JSON_THROW_ON_ERROR);

        self::assertSame('{"items":[{"id":1}],"per_page":5,"more_before":true,"more_after":false}', $json);
    }
}
