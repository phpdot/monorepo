<?php

declare(strict_types=1);

/**
 * The Requirements table of every package README, generated from the package's composer.json.
 *
 *   php .github/scripts/readme-requirements-check.php           fails when a table is not what the manifest says
 *   php .github/scripts/readme-requirements-check.php --write   writes the tables
 *
 * The table is what a reader of the mirror sees before installing. Only the first table under `## Requirements` is
 * generated; a reason or a note about a requirement goes in the text under it, which is never touched.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

require __DIR__ . '/lib.php';

/**
 * @param array<string, string> $require
 */
function table(array $require): string
{
    $rows = ['| Requirement | Constraint |', '|---|---|'];

    foreach (['php' => $require['php'] ?? ''] + $require as $name => $constraint) {
        $shown = str_replace(['>=', '|'], ['>= ', '\\|'], $constraint);
        $rows[] = $name === 'php' ? "| PHP | `{$shown}` |" : "| `{$name}` | `{$shown}` |";
    }

    return implode("\n", $rows) . "\n";
}

$write = ($argv[1] ?? '') === '--write';
$problems = [];

foreach (packages() as $package) {
    $file = ROOT . "/packages/{$package}/README.md";
    $readme = is_file($file) ? (string) file_get_contents($file) : '';
    $section = '/^(## Requirements\n(?:(?!## |\|).*\n)*)((?:\|.*\n)+)/m';

    if (preg_match($section, $readme, $found, PREG_OFFSET_CAPTURE) !== 1) {
        $problems[] = "{$package}: README.md has no table under '## Requirements'";
        continue;
    }

    [$present, $at] = $found[2];
    $generated = table(packageManifest($package)['require'] ?? []);

    if ($present === $generated) {
        continue;
    }

    if ($write) {
        file_put_contents($file, substr_replace($readme, $generated, $at, strlen($present)));
        continue;
    }

    $problems[] = "{$package}: the Requirements table is not what composer.json says";
}

if ($problems !== []) {
    echo implode("\n", $problems), "\nwrite the tables with: php .github/scripts/readme-requirements-check.php --write\n";
    exit(1);
}
