<?php

declare(strict_types=1);

/**
 * The public address of a built stylesheet or script, named by the entry that produced it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Asset;

interface AssetUrlsInterface
{
    /**
     * The address of the stylesheet built from an entry.
     */
    public function css(string $entry): string;

    /**
     * The address of the script built from an entry.
     */
    public function js(string $entry): string;
}
