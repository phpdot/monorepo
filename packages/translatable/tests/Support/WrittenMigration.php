<?php

declare(strict_types=1);

/**
 * The migration translatable:migration writes, written into a temporary project and loaded the way the project's
 * migrator loads it, so the tests run exactly the file a project gets.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Translatable\Tests\Support;

use PHPdot\Database\Migration\Migration;
use PHPdot\Database\Migration\MigrationWriter;
use PHPdot\Translatable\Config\TranslatableConfig;
use PHPdot\Translatable\Store\TranslatableMigration;
use RuntimeException;

final class WrittenMigration
{
    public static function load(TranslatableConfig $config, string $language = 'en'): Migration
    {
        $project = new TemporaryProject();

        try {
            $migration = require new MigrationWriter($project)->write(TranslatableMigration::NAME, TranslatableMigration::source($config, $language))->file;
        } finally {
            $project->remove();
        }

        return $migration instanceof Migration ? $migration : throw new RuntimeException('The written migration does not return a Migration.');
    }
}
