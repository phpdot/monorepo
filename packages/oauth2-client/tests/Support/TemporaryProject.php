<?php

declare(strict_types=1);

/**
 * A project folder in the system's temporary directory, mapped the way phpdot/path maps a real one.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Tests\Support;

use FilesystemIterator;
use PHPdot\Path\Contract\PathRegistryInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final readonly class TemporaryProject implements PathRegistryInterface
{
    private string $base;

    public function __construct()
    {
        $base = sys_get_temp_dir() . '/phpdot-project-' . bin2hex(random_bytes(6));
        mkdir($base, 0o700, true);
        $this->base = (string) realpath($base);
    }

    public function base(): string
    {
        return $this->base;
    }

    public function config(): string
    {
        return $this->get('config');
    }

    public function vendor(): string
    {
        return $this->get('vendor');
    }

    public function public(): string
    {
        return $this->get('public');
    }

    public function protected(): string
    {
        return $this->get('protected');
    }

    public function get(string $name): string
    {
        return "{$this->base}/{$name}";
    }

    public function has(string $name): bool
    {
        return true;
    }

    public function remove(): void
    {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($entries as $entry) {
            if ($entry instanceof SplFileInfo) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
        }

        rmdir($this->base);
    }
}
