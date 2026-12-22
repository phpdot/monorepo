<?php

declare(strict_types=1);

/**
 * Listeners are found by table, action and what their __invoke accepts; one the drain could
 * never call correctly is refused when they are found.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Unit;

use PHPdot\Cdc\ChangeListeners;
use PHPdot\Cdc\Config\CdcConfig;
use PHPdot\Cdc\Exception\InvalidListenerException;
use PHPdot\Cdc\Tests\Support\Listeners\BreaksOnDelete;
use PHPdot\Cdc\Tests\Support\Listeners\CountsFolders;
use PHPdot\Cdc\Tests\Support\Listeners\TellsPosts;
use PHPdot\Cdc\Tests\Support\Listeners\TellsRepliesTogether;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ChangeListenersTest extends TestCase
{
    #[Test]
    public function aChangeReachesOnlyTheListenersOfItsTable(): void
    {
        $listeners = $this->listeners();

        self::assertSame([TellsPosts::class], $listeners->of('public.posts', 'insert'));
        self::assertSame([CountsFolders::class], $listeners->of('mail.messages', 'insert'));
        self::assertSame([], $listeners->of('public.comments', 'insert'));
    }

    #[Test]
    public function aListenerHearsOnlyTheActionsItNamed(): void
    {
        $listeners = $this->listeners();

        self::assertSame([CountsFolders::class], $listeners->of('mail.folders', 'update'));
        self::assertSame([], $listeners->of('mail.folders', 'insert'));
        self::assertEqualsCanonicalizing([TellsPosts::class, BreaksOnDelete::class], $listeners->of('public.posts', 'delete'));
    }

    #[Test]
    public function aListenerThatTakesRowsChangedHearsBatchesAndOnlyBatches(): void
    {
        $listeners = $this->listeners();

        self::assertSame([TellsRepliesTogether::class], $listeners->batchesOf('public.replies', 'update'));
        self::assertSame([], $listeners->of('public.replies', 'update'), 'never also told each change alone');
        self::assertSame([CountsFolders::class], $listeners->of('public.likes', 'insert'));
        self::assertSame([], $listeners->batchesOf('public.posts', 'insert'));
    }

    #[Test]
    public function oneClassMayListenToSeveralTables(): void
    {
        $tables = array_keys($this->listeners()->all());

        self::assertSame(['mail.folders', 'mail.messages', 'public.likes', 'public.posts', 'public.replies'], $tables);
    }

    #[Test]
    #[DataProvider('invalid')]
    public function aListenerThatCouldNeverBeCalledCorrectlyIsRefused(string $directory, string $reason): void
    {
        $this->expectException(InvalidListenerException::class);
        $this->expectExceptionMessage($reason);

        new ChangeListeners(new CdcConfig([dirname(__DIR__) . '/Support/Invalid/' . $directory]))->all();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalid(): array
    {
        return [
            'a table without its schema' => ['NoSchema', "names the table 'posts'; a table is written schema.table"],
            'an action that is not a row change' => ['Action', 'must name at least one of insert, update, delete, and nothing else'],
            'no action' => ['NoAction', 'must name at least one of insert, update, delete'],
            'an untyped parameter' => ['Untyped', 'one parameter typed RowChanged'],
            'a parameter that accepts something else' => ['Other', 'one parameter typed RowChanged'],
            'nothing to call' => ['NotCallable', 'needs an __invoke'],
        ];
    }

    private function listeners(): ChangeListeners
    {
        return new ChangeListeners(new CdcConfig([dirname(__DIR__) . '/Support/Listeners']));
    }
}
