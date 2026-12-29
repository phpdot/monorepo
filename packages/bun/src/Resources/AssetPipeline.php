<?php

declare(strict_types=1);

/**
 * The asset pipeline — HOW a recipe is built, stage by stage.
 *
 * The pipeline knows no tool: it runs whatever steps the recipe declares —
 * installed tools through bunx, the application's own scripts through bun
 * run, each from home so the local binary is found and a global cache never
 * is — as one fail-fast task flow where the first failing step fails the
 * build and nothing after it runs. It wipes the output directory first, bundles the declared
 * entrypoints — minified and hash-named in build mode, stable-named with
 * linked sourcemaps in watch, where the recipe's watch steps run as
 * first-class side processes beside bun's own watcher, torn down together —
 * and stamps a charset declaration onto built css so served encodings cannot
 * drift. The manifest lands in the output directory, resolved against the
 * configured URL base.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Bun\Resources;

use FilesystemIterator;
use PHPdot\Bun\Build\BuildSpec;
use PHPdot\Bun\Bun;
use PHPdot\Bun\Config\BunConfig;
use PHPdot\Bun\Exception\RecipeException;
use PHPdot\Bun\Manifest\Manifest;
use PHPdot\Bun\Task\Flow;
use PHPdot\Bun\Task\Task;
use PHPdot\Container\Attribute\Singleton;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Process\Process;

#[Singleton]
final class AssetPipeline
{
    private Manifest|null $manifest = null;

    /**
     * Which file that manifest was read from: its inode, its time and its size.
     */
    private string $written = '';

    /**
     * Wire the pipeline to the toolchain and its configuration.
     *
     * @param Bun $bun The pinned Bun toolchain
     * @param BunConfig $config Home, resources, output, and URL base
     */
    public function __construct(
        private readonly Bun $bun,
        private readonly BunConfig $config,
    ) {}

    /**
     * Run the recipe through every stage.
     *
     * @param Recipe $recipe The developer's declaration of WHAT to build
     * @param bool $watch Stable names, linked sourcemaps, side watchers — the dev loop
     *
     * @throws RecipeException When the recipe declares no entrypoints
     *
     * @return int The first failing step's exit code, or 0
     */
    public function build(Recipe $recipe, bool $watch = false): int
    {
        $entries = $recipe->entryPoints();

        if ($entries === []) {
            throw RecipeException::noEntrypoints();
        }

        $this->clean();
        $tsconfig = $this->tsconfig();

        $exit = $this->ensureDependencies();

        if ($exit !== 0) {
            return $exit;
        }

        $watchers = [];
        $tasks = [];

        foreach ($recipe->steps() as $step) {
            if ($watch && $step['watchArgs'] !== null) {
                $watchers[] = $this->startWatcher($step);
            }

            if ($step['args'] === [] && $step['watchArgs'] !== null) {
                continue;
            }

            $tasks[] = new Task($this->taskName($step), fn(): int => $this->runStep($step));
        }

        $flow = (new Flow($tasks))->run($this->bun);

        if (!$flow->successful()) {
            $this->stopWatchers($watchers);

            return $flow->exitCode();
        }

        try {
            $exit = $this->bundle($entries, $watch, $tsconfig);
        } finally {
            $this->stopWatchers($watchers);
        }

        if ($exit === 0 && !$watch) {
            $this->fontFiles();
            $this->stampCharset();
        }

        return $exit;
    }

    /**
     * The manifest the last build wrote, resolving entries against the
     * configured URL base. One and the same until a build writes another: a
     * page asks for every address it prints, and none of them reads the file.
     */
    public function manifest(): Manifest
    {
        $path = $this->config->outputDir . '/manifest.json';
        clearstatcache(true, $path);
        $written = is_file($path) ? fileinode($path) . ' ' . filemtime($path) . ' ' . filesize($path) : '';

        if ($this->manifest === null || $written === '' || $written !== $this->written) {
            /**
             * A file is dated to the second: one read this young may be written again without looking any different, so
             * what was read of it is not taken for it at the next asking.
             */
            $isYoung = $written !== '' && time() - (int) filemtime($path) < 2;
            $this->manifest = new Manifest($path, $this->config->assetPrefix(), $this->config->resourcesDir);
            $this->written = $isYoung ? '' : $written;
        }

        return $this->manifest;
    }

    /**
     * The home tsconfig.json, provisioned on first build when absent. Bun
     * resolves bare imports by walking up from the entrypoint, and
     * home/node_modules is on no entrypoint's ancestor chain — the `paths`
     * mapping is what makes `import 'x'` in resources find it, and the
     * `@build/*` alias is how an authored entry imports a tool's intermediate
     * from home/build without naming the home path. Once written the file is
     * the developer's: they add targets, libs, strictness.
     *
     * The same file is what `bun:test` hands to bun test, so a test resolves
     * its imports exactly as the build does.
     *
     * @return string The absolute path passed as --tsconfig-override
     */
    public function tsconfig(): string
    {
        $dir = $this->config->homeDir;

        if (!is_dir($dir)) {
            mkdir($dir, 0o755, true);
        }

        $path = $dir . '/tsconfig.json';

        if (!is_file($path)) {
            file_put_contents($path, (string) json_encode([
                'compilerOptions' => [
                    'target' => 'ES2022',
                    'module' => 'ESNext',
                    'moduleResolution' => 'bundler',
                    'lib' => ['ES2022', 'DOM', 'DOM.Iterable'],
                    'strict' => true,
                    'skipLibCheck' => true,
                    'isolatedModules' => true,
                    'noEmit' => true,
                    'paths' => ['*' => ['./node_modules/*'], '@build/*' => ['./build/*']],
                ],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        }

        return $path;
    }

    /**
     * Repair a fresh clone before any step runs: a committed manifest whose
     * node_modules is missing installs from the lockfile; no manifest means
     * no JavaScript dependencies, and there is nothing to do.
     *
     * @return int bun install's exit code, or 0 when there is nothing to install
     */
    private function ensureDependencies(): int
    {
        $home = $this->config->homeDir;

        if (!is_file($home . '/package.json') || is_dir($home . '/node_modules')) {
            return 0;
        }

        return $this->bun->install([]);
    }

    /**
     * Wipe the output directory — a build starts from nothing.
     */
    private function clean(): void
    {
        $dir = $this->config->outputDir;

        if (!is_dir($dir)) {
            return;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo) {
                continue;
            }

            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
    }

    /**
     * Execute one declared step — an installed tool through bunx or the
     * application's own script through bun run — from home, so resolution
     * never leaves the project's own yard.
     *
     * @param array{kind: 'bunx'|'run', command: string, args: list<string>, watchArgs: null|list<string>} $step
     *
     * @return int The step's exit code
     */
    private function runStep(array $step): int
    {
        return $step['kind'] === 'run'
            ? $this->bun->run($step['command'], $step['args'])
            : $this->bun->x($step['command'], $step['args']);
    }

    /**
     * The flow-task label for a step: the tool's name, or the script's file
     * name under a run: prefix.
     *
     * @param array{kind: 'bunx'|'run', command: string, args: list<string>, watchArgs: null|list<string>} $step
     *
     * @return string
     */
    private function taskName(array $step): string
    {
        return $step['kind'] === 'run'
            ? 'run:' . basename($step['command'])
            : 'bunx:' . $step['command'];
    }

    /**
     * Start a step's own watcher as a side process — the tools and scripts
     * already know how to watch; the platform composes them.
     *
     * @param array{kind: 'bunx'|'run', command: string, args: list<string>, watchArgs: null|list<string>} $step
     */
    private function startWatcher(array $step): Process
    {
        $verb = $step['kind'] === 'run' ? 'run' : 'x';
        $process = new Process(
            [$this->bun->binary(), $verb, $step['command'], ...$step['args'], ...($step['watchArgs'] ?? [])],
            $this->config->homeDir,
        );
        $process->setTimeout(null);
        $process->start();

        return $process;
    }

    /**
     * Tear the side watchers down with the build they serve.
     *
     * @param list<Process> $watchers The running side processes
     */
    private function stopWatchers(array $watchers): void
    {
        foreach ($watchers as $watcher) {
            $watcher->stop(1.0, 9);
        }
    }

    /**
     * Bundle the entrypoints through the configured verb — build carries
     * minify/splitting/hashed names, watch carries stable names and linked
     * sourcemaps — both under the [ext]/ naming layout, into the configured
     * output directory, manifest distilled beside the outputs.
     *
     * @param list<string> $entries Absolute entrypoint paths
     * @param bool $watch Which verb to ride
     * @param string $tsconfig The home tsconfig that maps bare imports to home/node_modules
     *
     * @return int bun's exit code
     */
    private function bundle(array $entries, bool $watch, string $tsconfig): int
    {
        $outputDir = $this->config->outputDir;
        $root = self::commonRoot($entries);

        $configure = static function (BuildSpec $spec) use ($watch, $outputDir, $tsconfig, $root): BuildSpec {
            $hashed = !$watch;

            return $spec
                ->outDir($outputDir)
                ->tsconfig($tsconfig)
                ->root($root)
                ->entryNaming($hashed ? '[ext]/[dir]/[name]-[hash].[ext]' : '[ext]/[dir]/[name].[ext]')
                ->chunkNaming('js/chunk-[hash].[ext]')
                ->assetNaming('assets/[name]-[hash].[ext]');
        };

        if ($watch) {
            return $this->bun->watch($entries, $configure, cwd: $this->config->homeDir);
        }

        return $this->bun->build($entries, $configure, cwd: $this->config->homeDir);
    }

    /**
     * The deepest directory every entry shares — the root [dir] is relative to, so an output
     * carries the segments below it: surface, app and module stay in the URL instead of
     * collapsing into the basename, where two apps' same-named modules would be
     * indistinguishable.
     *
     * @param list<string> $entries Absolute entrypoint paths
     *
     * @return string
     */
    private static function commonRoot(array $entries): string
    {
        $shared = explode('/', dirname((string) reset($entries)));

        foreach (array_slice($entries, 1) as $entry) {
            $segments = explode('/', dirname($entry));
            $keep = [];

            foreach ($segments as $index => $segment) {
                if (!isset($shared[$index]) || $shared[$index] !== $segment) {
                    break;
                }

                $keep[] = $segment;
            }

            $shared = $keep;
        }

        return implode('/', $shared);
    }

    /**
     * Move every font bun inlined into a stylesheet out to a file of its own. Bun inlines any url() asset under about
     * 128 KB as a data URL, with no option to stop it; a font inlined is downloaded by every page that links the
     * stylesheet, whether the page shows that script or not, and is never cached apart from it. Each font is written
     * to assets/<name>-<hash>.<ext>, its name taken from the source font with the same bytes, and the stylesheet
     * points at it with a relative url().
     *
     * Public as a stage: the pipeline runs it after a successful build, and a step-by-step caller may run it alone.
     */
    public function fontFiles(): void
    {
        $dir = $this->config->outputDir;

        if (!is_dir($dir)) {
            return;
        }

        $names = null;

        foreach ($this->stylesheets($dir) as $path) {
            $css = @file_get_contents($path);

            if ($css === false || !str_contains($css, 'data:')) {
                continue;
            }

            $names ??= $this->sourceFonts();
            $moved = preg_replace_callback(
                '#url\(\s*(["\']?)data:(font/(?:woff2|woff|ttf|otf|sfnt|collection)|application/(?:font-woff2?|x-font-ttf|x-font-otf|vnd\.ms-fontobject));base64,([A-Za-z0-9+/=]+)\1\s*\)#',
                function (array $font) use ($dir, $path, $names): string {
                    $url = $this->fontFile($dir, dirname($path), $font[2], $font[3], $names);

                    return $url === null ? $font[0] : sprintf('url("%s")', $url);
                },
                $css,
            );

            if ($moved !== null && $moved !== $css) {
                file_put_contents($path, $moved);
            }
        }
    }

    /**
     * Prepend a charset declaration to every built stylesheet. A served css
     * file with no declared encoding inherits the referring document's —
     * mojibake that appears only sometimes, whenever a document's encoding
     * differs. The declaration must lead the file to count.
     *
     * Public as a stage: the pipeline runs it after a successful build, and a
     * step-by-step caller may run it alone.
     */
    public function stampCharset(): void
    {
        $dir = $this->config->outputDir;

        if (!is_dir($dir)) {
            return;
        }

        foreach ($this->stylesheets($dir) as $path) {
            $css = @file_get_contents($path);

            if ($css === false || $css === '' || str_starts_with($css, '@charset')) {
                continue;
            }

            file_put_contents($path, '@charset "UTF-8";' . $css);
        }
    }

    /**
     * Every built stylesheet under the output directory.
     *
     * @return list<string>
     */
    private function stylesheets(string $dir): array
    {
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'css') {
                $found[] = $file->getPathname();
            }
        }

        sort($found);

        return $found;
    }

    /**
     * The developer's own font files, by the hash of their bytes: the name an inlined font is written back under.
     * The JavaScript yard is left out; a font from a package is written under "font".
     *
     * @return array<string, string> sha-256 => file name without its extension
     */
    private function sourceFonts(): array
    {
        $names = [];
        $root = $this->config->resourcesDir;

        if (!is_dir($root)) {
            return $names;
        }

        $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            fn(SplFileInfo $file): bool => $file->getPathname() !== $this->config->homeDir,
        ));

        foreach ($files as $file) {
            if ($file instanceof SplFileInfo && in_array(strtolower($file->getExtension()), ['woff2', 'woff', 'ttf', 'otf', 'eot'], true)) {
                $hash = @hash_file('sha256', $file->getPathname());

                if ($hash !== false) {
                    $names[$hash] = $file->getBasename('.' . $file->getExtension());
                }
            }
        }

        return $names;
    }

    /**
     * Write one inlined font to the assets directory, once, and answer its url relative to the stylesheet; null when
     * the data is not base64, left inlined as bun wrote it.
     *
     * @param array<string, string> $names
     */
    private function fontFile(string $dir, string $from, string $type, string $base64, array $names): string|null
    {
        $bytes = base64_decode($base64, true);

        if ($bytes === false || $bytes === '') {
            return null;
        }

        $hash = hash('sha256', $bytes);
        $extension = match ($type) {
            'font/woff', 'application/font-woff' => 'woff',
            'font/ttf', 'font/sfnt', 'application/x-font-ttf' => 'ttf',
            'font/otf', 'application/x-font-otf' => 'otf',
            'font/collection' => 'ttc',
            'application/vnd.ms-fontobject' => 'eot',
            default => 'woff2',
        };
        $name = sprintf('assets/%s-%s.%s', $names[$hash] ?? 'font', substr($hash, 0, 8), $extension);
        $target = $dir . '/' . $name;

        if (!is_file($target)) {
            @mkdir(dirname($target), 0o755, true);
            file_put_contents($target, $bytes);
        }

        $below = trim(substr($from, strlen(rtrim($dir, '/'))), '/');

        return str_repeat('../', $below === '' ? 0 : substr_count($below, '/') + 1) . $name;
    }
}
