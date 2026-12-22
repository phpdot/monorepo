<?php

declare(strict_types=1);

/**
 * A class marked #[OnChange] that the drain could never call correctly; raised when listeners
 * are discovered, before any change is taken.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Exception;

final class InvalidListenerException extends CdcException
{
    public static function table(string $listener, string $table): self
    {
        return new self("Change listener {$listener} names the table '{$table}'; a table is written schema.table.");
    }

    public static function actions(string $listener, string $table): self
    {
        return new self("Change listener {$listener} on {$table} must name at least one of insert, update, delete, and nothing else.");
    }

    public static function shape(string $listener): self
    {
        return new self("Change listener {$listener} needs an __invoke with one parameter typed RowChanged or RowsChanged.");
    }

    public static function kept(): self
    {
        return new self('The change listeners optimize kept name a class that no longer exists: run optimize again or optimize:clear.');
    }
}
