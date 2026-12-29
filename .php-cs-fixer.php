<?php

declare(strict_types=1);

/**
 * `composer cs-fix` over the whole tree, with the rules every package carries: the copies are held identical by
 * `bin/check --fast`, and this takes them from one.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

$finder = PhpCsFixer\Finder::create()
    ->in([...glob(__DIR__ . '/packages/*/src'), ...glob(__DIR__ . '/packages/*/tests')])
    ->exclude('Psr7')
    ->name('*.php');

return (require __DIR__ . '/packages/contracts/.php-cs-fixer.php')->setFinder($finder);
