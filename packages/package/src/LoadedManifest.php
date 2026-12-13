<?php

declare(strict_types=1);

/**
 * What the built manifest knows, as a definitions provider reads it: translation folders, the services that
 * implement a type, and what `optimize` cached.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package;

use PHPdot\Contracts\Package\ManifestInterface;

final readonly class LoadedManifest implements ManifestInterface
{
    /**
     * @param PackageManager $manager The manager that built the manifest
     */
    public function __construct(
        private PackageManager $manager,
    ) {}

    /**
     * @return list<string>
     */
    public function translationPaths(): array
    {
        return $this->manager->translationPaths();
    }

    /**
     * @param class-string $attribute
     *
     * @return list<class-string>
     */
    public function attributed(string $attribute): array
    {
        return $this->manager->attributed($attribute);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return list<class-string<T>>
     */
    public function implementing(string $type): array
    {
        $manifest = $this->manager->manifest();

        if ($manifest === null) {
            return [];
        }

        $found = [];

        foreach (array_keys($manifest->allServices()) as $class) {
            if (class_exists($class) && is_a($class, $type, true)) {
                $found[] = $class;
            }
        }

        return $found;
    }

    /**
     * @param string $name
     *
     * @return array<mixed>|null
     */
    public function cached(string $name): array|null
    {
        return $this->manager->cached($name);
    }
}
