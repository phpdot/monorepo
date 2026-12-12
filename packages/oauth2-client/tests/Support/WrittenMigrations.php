<?php

declare(strict_types=1);

/**
 * Writes a migration into a throwaway project exactly as a command would, and loads it. Each distinct
 * file is loaded once per run.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Tests\Support;

use PHPdot\Database\Migration\Migration;
use PHPdot\Database\Migration\MigrationWriter;
use RuntimeException;

final class WrittenMigrations
{
    /**
     * @var array<string, Migration>
     */
    private static array $loaded = [];

    public static function load(string $name, string $source): Migration
    {
        $key = hash('sha256', $name . "\0" . $source);

        if (isset(self::$loaded[$key])) {
            return self::$loaded[$key];
        }

        $project = new TemporaryProject();

        try {
            $migration = require new MigrationWriter($project)->write($name, $source)->file;
        } finally {
            $project->remove();
        }

        if (!$migration instanceof Migration) {
            throw new RuntimeException("The written migration {$name} does not return a Migration.");
        }

        return self::$loaded[$key] = $migration;
    }
}
