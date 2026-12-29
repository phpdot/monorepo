<?php

declare(strict_types=1);

/**
 * `composer validate --strict` for every package, in one process.
 *
 * Starting Composer once per package takes most of a minute on a busy machine; its own validator, loaded from the
 * installed composer.phar, reads all of them in a second.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

use Composer\IO\NullIO;
use Composer\Util\ConfigValidator;

require __DIR__ . '/lib.php';

$composer = trim((string) shell_exec('command -v composer'));
Phar::loadPhar((string) realpath($composer), 'composer.phar');
require 'phar://composer.phar/vendor/autoload.php';

$validator = new ConfigValidator(new NullIO());
$found = [];

foreach (packages() as $package) {
    foreach (array_merge(...$validator->validate(ROOT . "/packages/{$package}/composer.json")) as $problem) {
        $found[] = "{$package}: {$problem}";
    }
}

echo implode("\n", $found), $found === [] ? '' : "\n";
exit($found === [] ? 0 : 1);
