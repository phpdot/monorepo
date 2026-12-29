<?php

declare(strict_types=1);

/**
 * What the repository's scripts share: where things are, what the manifests say, and running commands side by side.
 *
 * Nothing here needs `vendor/`: the tree checks run on a fresh clone.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

const ROOT = __DIR__ . '/../..';

/**
 * @return list<string> The directory name of every package, sorted
 */
function packages(): array
{
    return array_map(static fn(string $file): string => basename(dirname($file)), glob(ROOT . '/packages/*/composer.json') ?: []);
}

/**
 * @return array<string, mixed>
 */
function manifest(string $file): array
{
    return json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * @return array<string, mixed>
 */
function packageManifest(string $package): array
{
    return manifest(ROOT . "/packages/{$package}/composer.json");
}

/**
 * The line this tree is on, `0.8`, as the root's branch alias says it: the coming minor on `main`, its own on a
 * released line.
 */
function currentLine(): string
{
    $alias = manifest(ROOT . '/composer.json')['extra']['branch-alias']['dev-main'] ?? '';

    if (preg_match('/^(\d+\.\d+)\.x-dev$/', $alias, $found) !== 1) {
        throw new RuntimeException("composer.json: extra.branch-alias.dev-main is '{$alias}', not a line like 0.8.x-dev. Run bin/line.");
    }

    return $found[1];
}

/**
 * How a package requires another on a line: the caret narrows to the minor below 1.0, and to the major from there.
 */
function constraintOf(string $line): string
{
    [$major] = explode('.', $line);

    return $major === '0' ? "^{$line}" : "^{$major}.0";
}

/**
 * The versions the workflows install and the freshness report compares, from the one file that holds them.
 *
 * @return array<string, string>
 */
function pinnedVersions(): array
{
    return array_map(strval(...), parse_ini_file(ROOT . '/.github/versions.env', false, INI_SCANNER_RAW) ?: []);
}

/**
 * How many processors this machine has.
 */
function processors(): int
{
    return max(1, (int) shell_exec('getconf _NPROCESSORS_ONLN'));
}

/**
 * Run commands side by side, a limited number at once, and hand each result over as it ends.
 *
 * @param array<string, array{command: list<string>, cwd?: string, env?: array<string, string>}> $commands By name
 * @param int $limit How many run at once
 * @param callable(string, int, string): void $ended Given the name, the exit code and what was printed
 */
function sideBySide(array $commands, int $limit, callable $ended): void
{
    $running = [];

    while ($commands !== [] || $running !== []) {
        while ($commands !== [] && count($running) < $limit) {
            $name = (string) array_key_first($commands);
            $command = $commands[$name];
            unset($commands[$name]);
            $output = tmpfile();
            $process = proc_open(
                $command['command'],
                [['file', '/dev/null', 'r'], $output, $output],
                $pipes,
                $command['cwd'] ?? ROOT,
                isset($command['env']) ? $command['env'] + getenv() : null,
            );

            if ($process === false) {
                throw new RuntimeException("{$name}: could not be started.");
            }

            $running[$name] = [$process, $output];
        }

        foreach ($running as $name => [$process, $output]) {
            $status = proc_get_status($process);

            if ($status['running']) {
                continue;
            }

            proc_close($process);
            rewind($output);
            $ended($name, $status['exitcode'], (string) stream_get_contents($output));
            unset($running[$name]);
        }

        usleep(20_000);
    }
}
