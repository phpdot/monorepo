<?php

declare(strict_types=1);

/**
 * Per-package metadata extracted from installed.json.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Scanner;

final readonly class PackageMeta
{
    /**
     * Create the package metadata value object.
     *
     * @param string $name Composer package name
     * @param string $description Package description
     * @param string $url Package source URL
     * @param string $author Author formatted as "Name <email>"
     * @param string $path Absolute path of the package root; empty when it could not be resolved
     * @param list<string> $requires The packages it requires
     */
    public function __construct(
        public string $name,
        public string $description = '',
        public string $url = '',
        public string $author = '',
        public string $path = '',
        public array $requires = [],
    ) {}
}
