<?php

declare(strict_types=1);

/**
 * The languages table owns the language list: the enabled languages, the default first, read once per request, so a
 * language turned on is spoken by the next request.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Translatable\Tests\Integration\PostgreSql;

use Closure;
use PHPdot\Contracts\Server\WorkerMemoryInterface;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Translatable\DatabaseLanguages;
use PHPdot\Translatable\Exception\TranslatableException;
use PHPUnit\Framework\Attributes\Test;

final class DatabaseLanguagesTest extends TranslatableTestCase
{
    #[Test]
    public function theListIsTheEnabledLanguagesTheDefaultFirst(): void
    {
        $languages = new DatabaseLanguages(fn(): DatabaseConnection => $this->db, $this->config);

        self::assertSame(['en', 'ar'], $languages->supported());
        self::assertSame('en', $languages->default());
    }

    #[Test]
    public function aRequestKeepsItsListAndTheNextOneReadsTheChange(): void
    {
        $request = new DatabaseLanguages(fn(): DatabaseConnection => $this->db, $this->config);
        $first = $request->supported();
        self::assertSame(['en', 'ar'], $first);

        $this->db->transaction(function (): void {
            $this->db->update("UPDATE {$this->schema}.languages SET is_enabled = true WHERE code = 'fr'");
            $this->db->update("UPDATE {$this->schema}.languages SET is_default = false WHERE code = 'en'");
            $this->db->update("UPDATE {$this->schema}.languages SET is_default = true WHERE code = 'ar'");
        });

        $again = $request->supported();
        self::assertSame($first, $again);

        $next = new DatabaseLanguages(fn(): DatabaseConnection => $this->db, $this->config);
        self::assertSame(['ar', 'en', 'fr'], $next->supported());
        self::assertSame('ar', $next->default());
    }

    #[Test]
    public function aWorkerThatHoldsTheListReadsItAgainOnceItIsLetGoOf(): void
    {
        $memory = new class implements WorkerMemoryInterface {
            /**
             * @var array<string, mixed>
             */
            private array $held = [];

            public function get(string $name, Closure $read): mixed
            {
                return $this->held[$name] ??= $read();
            }

            public function forget(string $name): void
            {
                unset($this->held[$name]);
            }
        };
        $first = new DatabaseLanguages(fn(): DatabaseConnection => $this->db, $this->config, $memory)->supported();
        $this->db->update("UPDATE {$this->schema}.languages SET is_enabled = true WHERE code = 'fr'");
        $held = new DatabaseLanguages(static fn(): never => self::fail('a held list asks for no connection'), $this->config, $memory)->supported();
        self::assertSame($first, $held);

        $memory->forget(DatabaseLanguages::HELD);
        self::assertSame(['en', 'ar', 'fr'], new DatabaseLanguages(fn(): DatabaseConnection => $this->db, $this->config, $memory)->supported());
    }

    #[Test]
    public function aTableWithNoDefaultLanguageIsAnErrorNotAGuess(): void
    {
        $this->db->beginTransaction();
        $this->db->update("UPDATE {$this->schema}.languages SET is_default = false");

        $this->expectException(TranslatableException::class);

        new DatabaseLanguages(fn(): DatabaseConnection => $this->db, $this->config)->default();
    }
}
