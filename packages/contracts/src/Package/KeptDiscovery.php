<?php

declare(strict_types=1);

/**
 * What `optimize` keeps for a discovery: the folders it scanned next to what it found. A kept list is used only while
 * config still names the same folders; made under another environment or before a config change, it stops the boot
 * instead of serving what another setting found.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Package;

use RuntimeException;

final class KeptDiscovery
{
    /**
     * The value a discovery returns to `optimize`.
     *
     * @param list<string> $paths The folders scanned, as config names them
     * @param array<mixed> $found What the scan found
     *
     * @return array{paths: list<string>, found: array<mixed>}
     */
    public static function of(array $paths, array $found): array
    {
        return ['paths' => $paths, 'found' => $found];
    }

    /**
     * What `optimize` kept under the name, or null when nothing was kept.
     *
     * @param ManifestInterface $manifest
     * @param string $name The discovery's name
     * @param list<string> $paths The folders config names now
     *
     * @throws RuntimeException When the kept value is unreadable, or was made for other folders
     *
     * @return array<mixed>|null
     */
    public static function found(ManifestInterface $manifest, string $name, array $paths): array|null
    {
        $kept = $manifest->cached($name);

        if ($kept === null) {
            return null;
        }

        $was = $kept['paths'] ?? null;
        $found = $kept['found'] ?? null;

        if (!is_array($was) || !array_is_list($was) || !is_array($found)) {
            throw new RuntimeException("What optimize kept for '{$name}' cannot be read: run optimize again, or optimize:clear.");
        }

        if ($was !== $paths) {
            throw new RuntimeException(sprintf(
                "What optimize kept for '%s' was found in other folders (%s) than config names now (%s), as when it ran under another environment: run optimize again, or optimize:clear.",
                $name,
                implode(', ', array_map(strval(...), array_filter($was, is_string(...)))),
                implode(', ', $paths),
            ));
        }

        return $found;
    }
}
