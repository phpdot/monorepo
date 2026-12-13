<?php

declare(strict_types=1);

/**
 * What the package manifest knows, read only, for a package's definitions provider: the packages' translation
 * folders, the services that implement an interface, and what `optimize` cached.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Package;

interface ManifestInterface
{
    /**
     * The translation folders the installed packages ship, absolute, in package-name order.
     *
     * @return list<string>
     */
    public function translationPaths(): array;

    /**
     * Every service of every installed package that implements or extends the type, in package-name order.
     *
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return list<class-string<T>>
     */
    public function implementing(string $type): array;

    /**
     * Every class of every installed package that carries the attribute, in package-name order: how a package finds
     * what other packages mark for it (event's listeners).
     *
     * @param class-string $attribute
     *
     * @return list<class-string>
     */
    public function attributed(string $attribute): array;

    /**
     * What `optimize` wrote for one discovery, or null when nothing is cached and the caller scans.
     *
     * @param string $name The discovery's name, such as `routes`
     *
     * @return array<mixed>|null
     */
    public function cached(string $name): array|null;
}
