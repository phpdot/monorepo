<?php

declare(strict_types=1);

/**
 * Asset addresses from the build manifest: each call reads the manifest the last build wrote, so a rebuild is
 * picked up without restarting the worker.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Bun\Manifest;

use PHPdot\Bun\Resources\AssetPipeline;
use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Contracts\Asset\AssetUrlsInterface;

#[Singleton]
#[Binds(AssetUrlsInterface::class)]
final class ManifestAssetUrls implements AssetUrlsInterface
{
    /**
     * Read addresses through the pipeline's manifest.
     *
     * @param AssetPipeline $pipeline
     */
    public function __construct(
        private readonly AssetPipeline $pipeline,
    ) {}

    /**
     * @throws ManifestEntryNotFoundException When the build has no stylesheet for the entry
     * @throws ManifestNotReadableException When there is no readable manifest
     */
    public function css(string $entry): string
    {
        return $this->pipeline->manifest()->css($entry);
    }

    /**
     * @throws ManifestEntryNotFoundException When the build has no script for the entry
     * @throws ManifestNotReadableException When there is no readable manifest
     */
    public function js(string $entry): string
    {
        return $this->pipeline->manifest()->js($entry);
    }
}
