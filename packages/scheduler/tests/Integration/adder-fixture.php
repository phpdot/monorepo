<?php

declare(strict_types=1);

/**
 * A second server adding the same schedule while a first one's insert of it
 * is still open: it must wait, then make no row and not fail.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

use PHPdot\Database\Connection\MySql\MySqlConfig;
use PHPdot\Database\Connection\Postgres\PostgresConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Scheduler\Schedule\Pattern;
use PHPdot\Scheduler\Schedule\ScheduleDefinition;
use PHPdot\Scheduler\Store\RelationalStore;
use PHPdot\Scheduler\Tests\Support\RecordingTracer;

$autoload = __DIR__;

while (!is_file($autoload . '/vendor/autoload.php') && dirname($autoload) !== $autoload) {
    $autoload = dirname($autoload);
}

require $autoload . '/vendor/autoload.php';

$driver = $argv[1] ?? '';

if (!in_array($driver, ['mysql', 'pgsql'], true)) {
    fwrite(STDERR, "usage: php adder-fixture.php <mysql|pgsql>\n");
    exit(2);
}

$setting = static function (string $name, string $fallback): string {
    $value = getenv($name);

    return is_string($value) && $value !== '' ? $value : $fallback;
};

$connection = $driver === 'mysql'
    ? new DatabaseConnection(new MySqlConfig(
        host: $setting('MYSQL_HOST', '127.0.0.1'),
        port: (int) $setting('MYSQL_PORT', '3306'),
        database: $setting('MYSQL_DB', 'phpdot_test'),
        username: $setting('MYSQL_USER', 'root'),
        password: $setting('MYSQL_PASS', 'root'),
    ))
    : new DatabaseConnection(new PostgresConfig(
        database: $setting('PG_DB', 'phpdot_test'),
        host: $setting('PG_HOST', '127.0.0.1'),
        port: (int) $setting('PG_PORT', '5432'),
        username: $setting('PG_USER', 'postgres'),
        password: $setting('PG_PASS', 'postgres'),
    ));

$store = new RelationalStore($connection, new RecordingTracer());

fwrite(STDERR, "ready\n");

$made = $store->addDefinition(new ScheduleDefinition(id: 'nightly', command: 'dot reports:second', pattern: Pattern::cron('17 3 * * *')));

echo $made ? 'made' : 'left';
