<?php

declare(strict_types=1);

/**
 * What is behind its latest version, since when, and what holds it.
 *
 *   php .github/scripts/freshness.php           prints the report
 *   php .github/scripts/freshness.php --issue   keeps it in the one issue "Dependencies behind"
 *
 * Covers the packages the root requires, majors included, the versions of .github/versions.env, the image the workflows
 * run on, and every pull request Dependabot has open: one that is open is an update that has not entered, whatever its
 * title. A version still inside the cooldown of dependabot.yml is not behind: waiting is the rule there. Neither are the
 * versions MONGODB_LEGACY_*, which are frozen: nothing later speaks to MongoDB 3.6. The issue is closed when nothing is
 * behind.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

require __DIR__ . '/lib.php';

const COOLDOWN_DAYS = 3;
const TITLE = 'Dependencies behind';
const ASSIGNEE = 'o3AM';

/**
 * Read from the network, with a limited number of further tries.
 */
function fetch(string $url): string
{
    $context = stream_context_create(['http' => ['timeout' => 20, 'user_agent' => 'dependency-report']]);

    for ($attempt = 1; $attempt <= 4; $attempt++) {
        $body = @file_get_contents($url, false, $context);

        if ($body !== false) {
            return $body;
        }

        sleep($attempt * 3);
    }

    throw new RuntimeException("{$url} did not answer.");
}

/**
 * @param list<string> $command
 */
function output(array $command): string
{
    exec(implode(' ', array_map(escapeshellarg(...), $command)), $lines, $code);

    if ($code !== 0) {
        throw new RuntimeException(implode(' ', $command) . " failed with {$code}.");
    }

    return implode("\n", $lines);
}

/**
 * The stable releases of a Composer package, by version.
 *
 * @return array<string, string> When each was released
 */
function composerReleases(string $package): array
{
    $releases = [];

    foreach (json_decode(fetch("https://repo.packagist.org/p2/{$package}.json"), true, 512, JSON_THROW_ON_ERROR)['packages'][$package] as $release) {
        $version = ltrim($release['version'], 'v');

        if (preg_match('/^\d+(\.\d+)*$/', $version) === 1) {
            $releases[$version] = $release['time'] ?? '';
        }
    }

    return $releases;
}

/**
 * The stable releases of an extension newer than ours, by version.
 *
 * @return array<string, string> When each was released
 */
function extensionReleases(string $extension, string $ours): array
{
    $releases = [];
    $list = simplexml_load_string(fetch("https://pecl.php.net/rest/r/{$extension}/allreleases.xml"));

    foreach ($list === false ? [] : $list->r as $release) {
        $version = (string) $release->v;

        if ((string) $release->s === 'stable' && version_compare($version, $ours, '>')) {
            $details = simplexml_load_string(fetch("https://pecl.php.net/rest/r/{$extension}/{$version}.xml"));
            $releases[$version] = $details === false ? '' : (string) $details->da;
        }
    }

    return $releases;
}

/**
 * The PHP lines after ours, each by its first release.
 *
 * @return array<string, string> When each line began
 */
function phpLines(string $ours): array
{
    $lines = [];
    [$major] = explode('.', $ours);

    foreach (json_decode(fetch("https://www.php.net/releases/index.php?json&version={$major}&max=200"), true, 512, JSON_THROW_ON_ERROR) as $version => $release) {
        $line = implode('.', array_slice(explode('.', (string) $version), 0, 2));

        if (is_array($release) && version_compare($line, $ours, '>')) {
            $lines[$line] = $release['date'] ?? '';
        }
    }

    return $lines;
}

/**
 * The latest version and the day we fell behind: the release of the first version newer than ours.
 *
 * @param array<string, string> $releases
 *
 * @return array{latest: string, since: int}|null Null when nothing newer is past the cooldown
 */
function behind(string $ours, array $releases): ?array
{
    $newer = array_filter(
        array_map(static fn(string $time): int => (int) strtotime($time), $releases),
        static fn(int $time, string|int $version): bool => version_compare((string) $version, $ours, '>') && $time < time() - COOLDOWN_DAYS * 86400,
        ARRAY_FILTER_USE_BOTH,
    );

    if ($newer === []) {
        return null;
    }

    uksort($newer, static fn(string|int $a, string|int $b): int => version_compare((string) $b, (string) $a));

    return ['latest' => (string) array_key_first($newer), 'since' => min($newer)];
}

/**
 * The Ubuntu the workflows run on; the oldest, should they differ.
 */
function runnerImage(): string
{
    preg_match_all('/^\s*runs-on: ubuntu-(\d+\.\d+)$/m', implode("\n", array_map(file_get_contents(...), glob(ROOT . '/.github/workflows/*.yml') ?: [])), $found);
    $images = $found[1];
    usort($images, version_compare(...));

    return $images[0] ?? throw new RuntimeException('No workflow says which Ubuntu it runs on.');
}

/**
 * The newest Ubuntu GitHub offers as stable, from the table of images in its own repository, where an image that is not
 * stable yet is marked as beta or preview.
 */
function newestImage(): string
{
    $images = [];

    foreach (explode("\n", fetch('https://raw.githubusercontent.com/actions/runner-images/main/README.md')) as $line) {
        if (preg_match('/^\|.*`ubuntu-(\d+\.\d+)`/', $line, $label) === 1 && preg_match('/\b(beta|preview)\b/i', $line) !== 1) {
            $images[] = $label[1];
        }
    }

    usort($images, version_compare(...));

    return array_last($images) ?? throw new RuntimeException('The table of runner images could not be read.');
}

/**
 * What the pipeline said of a pull request's head.
 */
function passed(string $head): bool
{
    $runs = json_decode(output(['gh', 'api', "repos/phpdot/monorepo/commits/{$head}/check-runs?check_name=result&filter=latest"]), true, 512, JSON_THROW_ON_ERROR);

    return array_any($runs['check_runs'], static fn(array $run): bool => $run['conclusion'] === 'success');
}

/**
 * Why a pull request is still open. The size of an update is what its commits say, as merge-dependencies.sh reads it:
 * the title of a group with one update looks like that of a major.
 *
 * @param array{number: int, headRefOid: string, headRefName: string} $pull
 */
function stateOf(array $pull): string
{
    $said = output(['gh', 'api', '--paginate', "repos/phpdot/monorepo/pulls/{$pull['number']}/commits", '--jq', '.[].commit.message']);
    $size = match (true) {
        str_contains($said, 'version-update:semver-major') => 'a major, merged by hand',
        str_starts_with($pull['headRefName'], 'dependabot/composer/') => '',
        !eachIsSmall($said) => 'does not say that it is no major, merged by hand',
        default => '',
    };
    $result = passed($pull['headRefOid']) ? 'passed, not merged yet' : 'its pipeline has not passed';

    return $size === '' ? $result : "{$size}; " . ($result === 'passed, not merged yet' ? 'its pipeline passed' : $result);
}

/**
 * Whether each update says that it is a minor or a patch, by the size Dependabot names or, where it names none, as for
 * a tag such as v1.35.1, by the two versions. merge-dependencies.sh merges by the same rule.
 */
function eachIsSmall(string $said): bool
{
    $updates = array_slice(explode('- dependency-name: ', $said), 1);

    foreach ($updates as $update) {
        $name = preg_quote(strtok($update, "\n"), '/');
        $versions = "/^(?:Updates `{$name}`|Bumps {$name}|Bumps \\[{$name}\\]\\(\\S*\\)) from v?(\\d+)\\.\\S* to v?(\\d+)\\./m";
        $small = str_contains($update, 'update-type: ')
            ? preg_match('/update-type: version-update:semver-(minor|patch)/', $update) === 1
            : preg_match($versions, $said, $found) === 1 && $found[1] === $found[2];

        if (!$small) {
            return false;
        }
    }

    return $updates !== [];
}

/**
 * @param list<array{number: int, title: string, body: string, url: string, headRefOid: string, headRefName: string}> $pulls
 */
function heldBy(string $package, string $status, array $pulls): string
{
    if ($status !== 'semver-safe-update') {
        return 'outside our constraint, as a major is: raised by hand';
    }

    foreach ($pulls as $pull) {
        if (str_contains($pull['title'] . ' ' . $pull['body'], $package)) {
            return (passed($pull['headRefOid']) ? 'passed, not merged yet: ' : 'its pull request has not passed: ') . $pull['url'];
        }
    }

    return 'no pull request is open for it';
}

$pulls = json_decode(
    output(['gh', 'pr', 'list', '--repo', 'phpdot/monorepo', '--state', 'open', '--base', 'next', '--author', 'app/dependabot', '--limit', '100', '--json', 'number,title,body,url,createdAt,headRefOid,headRefName']),
    true,
    512,
    JSON_THROW_ON_ERROR,
);
$rows = [];
$add = static function (string $name, string $ours, ?array $found, string $why) use (&$rows): void {
    if ($found !== null) {
        $rows[] = "| {$name} | {$ours} | {$found['latest']} | " . date('Y-m-d', $found['since']) . " | {$why} |";
    }
};

$outdated = json_decode(output(['composer', '--working-dir=' . ROOT, 'outdated', '--direct', '--locked', '--format=json', '--no-plugins']), true, 512, JSON_THROW_ON_ERROR);

foreach ($outdated['locked'] ?? [] as $package) {
    $ours = ltrim($package['version'], 'v');
    $found = behind($ours, composerReleases($package['name']));

    if ($found !== null) {
        $add($package['name'], $ours, $found, heldBy($package['name'], $package['latest-status'], $pulls));
    }
}

$pins = pinnedVersions();
$byHand = 'raised by hand in `.github/versions.env`';
$add('PHP', $pins['PHP_VERSION'], behind($pins['PHP_VERSION'], phpLines($pins['PHP_VERSION'])), $byHand);
$add('Composer', $pins['COMPOSER_VERSION'], behind($pins['COMPOSER_VERSION'], composerReleases('composer/composer')), $byHand);

foreach (['swoole' => 'SWOOLE_VERSION', 'mongodb' => 'MONGODB_VERSION', 'redis' => 'REDIS_VERSION'] as $extension => $pin) {
    $add("ext-{$extension}", $pins[$pin], behind($pins[$pin], extensionReleases($extension, $pins[$pin])), $byHand);
}

$image = runnerImage();
$newest = newestImage();

if (version_compare($newest, $image, '>')) {
    $rows[] = "| Runner image | ubuntu-{$image} | ubuntu-{$newest} | | raised by hand in `.github/workflows` |";
}

foreach ($pulls as $pull) {
    if (!str_contains(implode("\n", $rows) . "\n", "{$pull['url']} |\n")) {
        $rows[] = "| {$pull['title']} | | | " . substr($pull['createdAt'], 0, 10) . ' | ' . stateOf($pull) . ": {$pull['url']} |";
    }
}

$report = $rows === [] ? '' : "| | Ours | Latest | Behind since | Held by |\n|---|---|---|---|---|\n" . implode("\n", $rows) . "\n";
echo $report === '' ? "nothing is behind\n" : $report;

if (($argv[1] ?? '') !== '--issue') {
    exit(0);
}

$issues = json_decode(output(['gh', 'issue', 'list', '--repo', 'phpdot/monorepo', '--state', 'open', '--author', 'app/github-actions', '--limit', '100', '--json', 'number,title']), true, 512, JSON_THROW_ON_ERROR);
$open = array_values(array_filter($issues, static fn(array $issue): bool => $issue['title'] === TITLE))[0]['number'] ?? null;

if ($report === '') {
    if ($open !== null) {
        output(['gh', 'issue', 'close', (string) $open, '--repo', 'phpdot/monorepo', '--comment', 'Nothing is behind.']);
    }

    exit(0);
}

output($open === null
    ? ['gh', 'issue', 'create', '--repo', 'phpdot/monorepo', '--title', TITLE, '--assignee', ASSIGNEE, '--body', $report]
    : ['gh', 'issue', 'edit', (string) $open, '--repo', 'phpdot/monorepo', '--body', $report]);
