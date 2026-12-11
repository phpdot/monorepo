<?php

declare(strict_types=1);

namespace PHPdot\MongoDB\Tests\Integration;

use InvalidArgumentException;
use LogicException;
use MongoDB\BSON\ObjectId;
use PHPdot\Contracts\Pagination\WindowPaginator;
use PHPdot\MongoDB\Collection\Collection;
use PHPdot\MongoDB\Database\Database;
use PHPdot\MongoDB\Document\Document;
use PHPdot\MongoDB\Exception\InvalidCursorException;
use PHPdot\MongoDB\MongoConnection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class WindowPaginationTest extends TestCase
{
    use RequiresMongo;

    /**
     * Ten documents with ties, a null and a missing `rank`, so every walk crosses equal values and the null boundary.
     *
     * @var array<string, array{rank?: int|null, active: bool}>
     */
    private const array SEED = [
        'r01' => ['rank' => 3, 'active' => true],
        'r02' => ['rank' => 1, 'active' => true],
        'r03' => ['rank' => 2, 'active' => false],
        'r04' => ['rank' => null, 'active' => true],
        'r05' => ['rank' => 2, 'active' => true],
        'r06' => ['rank' => 1, 'active' => true],
        'r07' => ['rank' => 3, 'active' => false],
        'r08' => ['active' => true],
        'r09' => ['rank' => 2, 'active' => true],
        'r10' => ['rank' => 1, 'active' => true],
    ];

    private MongoConnection $connection;

    private Collection $collection;

    protected function setUp(): void
    {
        $this->skipUnlessMongoAvailable();

        $this->connection = new MongoConnection(self::mongoTestConfig());
        $this->connection->connect();

        $database = new Database($this->connection);
        try {
            $database->dropCollection('window_test');
        } catch (\Throwable) {
        }
        $this->collection = $database->collection('window_test');

        $documents = [];
        foreach (self::SEED as $id => $fields) {
            $documents[] = ['_id' => $id, ...$fields];
        }
        $this->collection->insertMany($documents);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }

    #[Test]
    public function it_opens_at_the_start_with_nothing_before_it(): void
    {
        $window = $this->ranked(3);

        self::assertSame(array_slice($this->expected(), 0, 3), $this->ids($window));
        self::assertFalse($window->more_before);
        self::assertTrue($window->more_after);
    }

    #[Test]
    public function it_opens_at_the_end_in_reading_order(): void
    {
        $window = $this->ranked(3, fromEnd: true);

        self::assertSame(array_slice($this->expected(), -3), $this->ids($window));
        self::assertTrue($window->more_before);
        self::assertFalse($window->more_after);
    }

    #[Test]
    public function it_walks_on_across_ties_and_nulls_visiting_each_document_once(): void
    {
        foreach ([1, -1] as $direction) {
            $window = $this->ranked(3, direction: $direction);
            $seen = $this->ids($window);

            while ($window->more_after) {
                $window = $this->ranked(3, after: (string) end($seen), direction: $direction);
                $seen = [...$seen, ...$this->ids($window)];
            }

            self::assertSame($this->expected($direction), $seen, (string) $direction);
        }
    }

    #[Test]
    public function it_walks_back_from_the_end_visiting_each_document_once(): void
    {
        foreach ([1, -1] as $direction) {
            $window = $this->ranked(4, direction: $direction, fromEnd: true);
            $seen = $this->ids($window);

            while ($window->more_before) {
                $window = $this->ranked(4, before: $seen[0], direction: $direction);
                $seen = [...$this->ids($window), ...$seen];
            }

            self::assertSame($this->expected($direction), $seen, (string) $direction);
        }
    }

    #[Test]
    public function it_puts_a_document_in_the_middle(): void
    {
        $order = $this->expected();
        $window = $this->ranked(5, around: $order[5]);

        self::assertSame(array_slice($order, 3, 5), $this->ids($window));
        self::assertTrue($window->more_before);
        self::assertTrue($window->more_after);
    }

    #[Test]
    public function it_is_empty_around_a_document_outside_the_list(): void
    {
        $window = $this->collection->find()->filter(['active' => true])->windowPaginate(5, around: 'r03', sort: 'rank');

        self::assertSame([], $window->items);
        self::assertFalse($window->more_before);
        self::assertFalse($window->more_after);
    }

    #[Test]
    public function it_refuses_a_cursor_outside_the_list_exactly_like_one_that_is_gone(): void
    {
        $refusal = function (string $cursor, string $way): string {
            try {
                if ($way === 'after') {
                    $this->collection->find()->filter(['active' => true])->windowPaginate(2, after: $cursor, sort: 'rank');
                } else {
                    $this->collection->find()->filter(['active' => true])->windowPaginate(2, before: $cursor, sort: 'rank');
                }
            } catch (InvalidCursorException $refused) {
                return $refused::class . '|' . $refused->getMessage() . '|' . $refused->getCode();
            }

            self::fail("A cursor outside the list ({$cursor}) was walked from.");
        };

        foreach (['after', 'before'] as $way) {
            self::assertSame($refusal('r99', $way), $refusal('r03', $way), 'a document the query does not hold, such as another tenant\'s');
            self::assertSame($refusal('r99', $way), $refusal('r07', $way));
        }
    }

    #[Test]
    public function it_leaves_a_projected_out_field_out_of_every_document_the_centre_included(): void
    {
        foreach (['rank', '_id'] as $sort) {
            $window = $this->collection->find()->projection(['active' => 1])->windowPaginate(3, around: 'r05', sort: $sort);

            self::assertCount(3, $window->items);
            self::assertContains('r05', $this->ids($window));

            foreach ($window->items as $one) {
                self::assertSame(['_id', 'active'], array_keys($one->getRaw()), $sort);
            }
        }

        $ranked = $this->collection->find()->projection(['active' => 1])->windowPaginate(3, around: 'r05', sort: 'rank');

        self::assertSame(['r03', 'r05', 'r09'], $this->ids($ranked), 'the hidden sort value still places the window');
    }

    #[Test]
    public function it_refuses_a_cursor_that_is_gone(): void
    {
        $this->collection->deleteOne()->filter(['_id' => 'r05'])->execute();

        $this->expectException(InvalidCursorException::class);

        $this->ranked(3, after: 'r05');
    }

    #[Test]
    public function a_gone_document_is_still_a_cursor_by_id(): void
    {
        $this->collection->deleteOne()->filter(['_id' => 'r05'])->execute();

        $window = $this->collection->find()->windowPaginate(2, after: 'r05');

        self::assertSame(['r06', 'r07'], $this->ids($window));
    }

    #[Test]
    public function it_reads_an_object_id_cursor_as_one(): void
    {
        $first = new ObjectId();
        $second = new ObjectId();
        $this->collection->insertMany([['_id' => $first, 'rank' => 9, 'active' => true], ['_id' => $second, 'rank' => 9, 'active' => true]]);

        $window = $this->collection->find()->filter(['rank' => 9])->windowPaginate(5, after: (string) $first, sort: 'rank');

        self::assertSame([(string) $second], array_map(static function (Document $one): string {
            $id = $one->id();
            self::assertNotNull($id);

            return (string) $id;
        }, $window->items));
    }

    #[Test]
    public function it_is_never_larger_than_asked(): void
    {
        $window = $this->ranked(1, around: 'r09');

        self::assertSame(['r09'], $this->ids($window));
        self::assertTrue($window->more_before);
        self::assertTrue($window->more_after);
    }

    #[Test]
    public function it_refuses_a_sorted_query(): void
    {
        $this->expectException(LogicException::class);

        $this->collection->find()->sort(['rank' => 1])->windowPaginate(3);
    }

    #[Test]
    public function it_refuses_two_cursors(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->collection->find()->windowPaginate(3, before: 'r01', after: 'r02');
    }

    #[Test]
    public function it_refuses_a_limited_or_skipped_query(): void
    {
        foreach ([$this->collection->find()->limit(5), $this->collection->find()->skip(2)] as $query) {
            try {
                $query->windowPaginate(3);
                self::fail('A query that carries its own limit or skip was walked.');
            } catch (LogicException $refused) {
                self::assertStringContainsString('windowPaginate()', $refused->getMessage());
            }
        }
    }

    #[Test]
    public function it_refuses_a_window_of_nothing_and_an_unknown_direction(): void
    {
        foreach ([[0, 1], [3, 0], [3, 2]] as [$perPage, $direction]) {
            try {
                $this->collection->find()->windowPaginate($perPage, direction: $direction);
                self::fail("perPage {$perPage} with direction {$direction} was accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function it_holds_what_there_is_around_a_document_near_the_start(): void
    {
        $order = $this->expected();
        $window = $this->ranked(5, around: $order[0]);

        self::assertSame(array_slice($order, 0, 3), $this->ids($window));
        self::assertFalse($window->more_before);
        self::assertTrue($window->more_after);
    }

    #[Test]
    public function it_walks_back_from_a_document_with_no_sort_value(): void
    {
        $window = $this->ranked(5, before: 'r08');

        self::assertSame(['r04'], $this->ids($window));
        self::assertFalse($window->more_before);
        self::assertTrue($window->more_after);
    }

    #[Test]
    public function it_says_nothing_follows_the_last_window(): void
    {
        $order = $this->expected();
        $window = $this->ranked(5, after: $order[6]);

        self::assertSame(array_slice($order, 7), $this->ids($window));
        self::assertTrue($window->more_before);
        self::assertFalse($window->more_after);
    }

    #[Test]
    public function it_orders_by_a_field_inside_a_document(): void
    {
        $this->collection->updateOne()->filter(['_id' => 'r02'])->update(['$set' => ['meta' => ['score' => 5]]])->execute();
        $this->collection->updateOne()->filter(['_id' => 'r06'])->update(['$set' => ['meta' => ['score' => 7]]])->execute();
        $this->collection->updateOne()->filter(['_id' => 'r09'])->update(['$set' => ['meta' => ['score' => 5]]])->execute();

        $window = $this->collection->find()->filter(['meta.score' => ['$exists' => true]])
            ->windowPaginate(5, after: 'r02', sort: 'meta.score');

        self::assertSame(['r09', 'r06'], $this->ids($window));
        self::assertFalse($window->more_after);
    }

    #[Test]
    public function it_keeps_an_or_in_the_filter_inside_the_list(): void
    {
        $window = $this->collection->find()->filter(['$or' => [['rank' => 1], ['rank' => 3]]])
            ->windowPaginate(10, after: 'r02', sort: 'rank');

        self::assertSame(['r06', 'r10', 'r01', 'r07'], $this->ids($window));
    }

    /**
     * @return WindowPaginator<Document>
     */
    private function ranked(
        int $perPage,
        null|string $before = null,
        null|string $after = null,
        null|string $around = null,
        int $direction = 1,
        bool $fromEnd = false,
    ): WindowPaginator {
        return $this->collection->find()->windowPaginate($perPage, $before, $after, $around, 'rank', $direction, $fromEnd);
    }

    /**
     * The seed's ids in the window's order: `rank` with missing and null smallest, then `_id`; reversed for -1.
     *
     * @return list<string>
     */
    private function expected(int $direction = 1): array
    {
        $ids = array_keys(self::SEED);

        usort($ids, static fn(string $a, string $b): int => [self::SEED[$a]['rank'] ?? PHP_INT_MIN, $a] <=> [self::SEED[$b]['rank'] ?? PHP_INT_MIN, $b]);

        return $direction === -1 ? array_reverse($ids) : $ids;
    }

    /**
     * @param WindowPaginator<Document> $window
     *
     * @return list<string>
     */
    private function ids(WindowPaginator $window): array
    {
        return array_map(static function (Document $one): string {
            $id = $one->getRaw()['_id'];
            self::assertIsString($id);

            return $id;
        }, $window->items);
    }
}
