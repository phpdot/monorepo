<?php

declare(strict_types=1);

/**
 * The checks of the tree itself: manifests, required files, the line, junk that must not ship.
 *
 * They install nothing and start nothing, so they run in seconds, before every push and once in the pipeline. The
 * split copies `packages/` verbatim into public repositories, which is why a missing file or a stray cache stops here.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

require __DIR__ . '/lib.php';

const JUNK = '#(^|/)(\.DS_Store|Thumbs\.db|Desktop\.ini|\._[^/]+|\.Spotlight-V100|\.Trashes|[^/]*\.swp|\.phpunit(\.result)?\.cache|\.php-cs-fixer\.cache)$|(^|/)\.phpdot/#i';
const LARGEST_FILE = 1_048_576;
const SCRIPTS = ['test', 'analyse', 'cs-fix', 'cs-check', 'check'];

/**
 * @return list<string> Tracked caches, editor droppings and oversized files
 */
function junk(): array
{
    $found = [];

    foreach (explode("\0", rtrim((string) shell_exec('git -C ' . escapeshellarg(ROOT) . ' ls-files -z'), "\0")) as $file) {
        if (preg_match(JUNK, $file) === 1) {
            $found[] = "{$file}: a cache or an editor's file, which must never be committed";
        } elseif (is_file(ROOT . "/{$file}") && filesize(ROOT . "/{$file}") > LARGEST_FILE) {
            $found[] = "{$file}: larger than 1 MiB";
        }
    }

    return $found;
}

/**
 * @return list<string> What a package lacks to stand alone in its mirror, or states differently from the root
 */
function standing(string $package): array
{
    $found = [];
    $root = manifest(ROOT . '/composer.json');
    $manifest = packageManifest($package);
    $dir = ROOT . "/packages/{$package}";
    $php = $manifest['require']['php'] ?? '(missing)';

    if (!str_contains((string) file_get_contents(ROOT . '/README.md'), "](packages/{$package}) |")) {
        $found[] = "{$package}: the table of packages in the root README.md has no row for it";
    }

    if (!isset($root['replace'][$manifest['name']])) {
        $found[] = "{$package}: {$manifest['name']} is missing from the root replace map";
    }

    if ($php !== $root['require']['php']) {
        $found[] = "{$package}: requires php \"{$php}\" but the root requires \"{$root['require']['php']}\"";
    }

    foreach (['README.md', 'LICENSE', 'phpstan.neon', '.php-cs-fixer.php', 'phpunit.xml'] as $file) {
        if (!is_file("{$dir}/{$file}")) {
            $found[] = "{$package}: has no {$file}";
        }
    }

    foreach (array_diff(SCRIPTS, array_keys($manifest['scripts'] ?? [])) as $script) {
        $found[] = "{$package}: composer.json has no '{$script}' script";
    }

    if (is_file("{$dir}/phpstan.neon")) {
        $neon = (string) file_get_contents("{$dir}/phpstan.neon");

        foreach (['level max' => '/^\s*level:\s*max\s*$/m', 'the path src' => '/^\s*- src\s*$/m', 'the path tests' => '/^\s*- tests\s*$/m'] as $what => $pattern) {
            if (preg_match($pattern, $neon) !== 1) {
                $found[] = "{$package}: phpstan.neon does not have {$what}";
            }
        }
    }

    if (is_file("{$dir}/.php-cs-fixer.php") && md5_file("{$dir}/.php-cs-fixer.php") !== md5_file(ROOT . '/packages/contracts/.php-cs-fixer.php')) {
        $found[] = "{$package}: .php-cs-fixer.php differs from the other packages'; copy packages/contracts/.php-cs-fixer.php";
    }

    return [...$found, ...unlistedTests($package)];
}

/**
 * @return list<string> Test files no suite of the package's phpunit.xml reaches, which its mirror would never run
 */
function unlistedTests(string $package): array
{
    $dir = ROOT . "/packages/{$package}";

    if (!is_file("{$dir}/phpunit.xml") || !is_dir("{$dir}/tests")) {
        return [];
    }

    $suites = simplexml_load_file("{$dir}/phpunit.xml")->xpath('//testsuite/directory') ?: [];
    $listed = array_map(static fn(SimpleXMLElement $suite): string => trim((string) $suite, '/') . '/', $suites);
    $found = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$dir}/tests", FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = substr($file->getPathname(), strlen($dir) + 1);

        if (!str_ends_with($path, 'Test.php') || str_starts_with($path, 'tests/Psr7/')) {
            continue;
        }

        if (array_filter($listed, static fn(string $suite): bool => str_starts_with($path, $suite)) === []) {
            $found[] = "{$package}: {$path} is in no suite of phpunit.xml";
        }
    }

    return $found;
}

/**
 * @return list<string> Aliases and phpdot constraints that are not on the current line
 */
function offTheLine(): array
{
    $line = currentLine();
    $expected = constraintOf($line);
    $found = [];

    foreach (packages() as $package) {
        $manifest = packageManifest($package);
        $alias = $manifest['extra']['branch-alias']['dev-main'] ?? '(missing)';

        if ($alias !== "{$line}.x-dev") {
            $found[] = "{$package}: the branch alias is {$alias}, not {$line}.x-dev";
        }

        foreach (($manifest['require'] ?? []) + ($manifest['require-dev'] ?? []) as $name => $constraint) {
            if (str_starts_with($name, 'phpdot/') && $constraint !== $expected) {
                $found[] = "{$package}: requires {$name} \"{$constraint}\", not \"{$expected}\"";
            }
        }
    }

    return $found === [] ? [] : [...$found, "put everything on the line with: bin/line {$line}"];
}

/**
 * @return list<string> Where the root's platform pin and the version the workflows install disagree
 */
function pins(): array
{
    $platform = manifest(ROOT . '/composer.json')['config']['platform']['ext-mongodb'] ?? '(missing)';
    $pinned = pinnedVersions()['MONGODB_VERSION'];

    return $platform === $pinned ? [] : ["composer.json pins ext-mongodb to {$platform} and .github/versions.env to {$pinned}"];
}

$checks = [
    'no caches, editor files or large files' => junk(...),
    'every package can stand alone' => static fn(): array => array_merge(...array_map(standing(...), packages())),
    'aliases and constraints are on the line' => offTheLine(...),
    'one ext-mongodb version' => pins(...),
];
$failed = 0;
$say = static function (string $check, array $problems) use (&$failed): void {
    echo $problems === [] ? '  ok    ' : '  FAIL  ', $check, "\n";

    foreach ($problems as $problem) {
        echo "          {$problem}\n";
    }

    $failed += $problems === [] ? 0 : 1;
};

foreach ($checks as $name => $check) {
    try {
        $say($name, $check());
    } catch (Throwable $broken) {
        $say($name, [$broken->getMessage()]);
    }
}

$commands = [
    'src imports are declared' => ['command' => [PHP_BINARY, __DIR__ . '/require-check.php']],
    'README Requirements tables' => ['command' => [PHP_BINARY, __DIR__ . '/readme-requirements-check.php']],
    'every composer.json is valid' => ['command' => [PHP_BINARY, __DIR__ . '/validate-manifests.php']],
    'the root composer.json is valid and locked' => ['command' => ['composer', 'validate', '--strict', '--no-interaction', '--no-plugins']],
];
sideBySide($commands, count($commands), static function (string $name, int $exit, string $output) use ($say): void {
    $say($name, $exit === 0 ? [] : array_values(array_filter(explode("\n", $output), static fn(string $line): bool => trim($line) !== '')));
});

exit($failed === 0 ? 0 : 1);
