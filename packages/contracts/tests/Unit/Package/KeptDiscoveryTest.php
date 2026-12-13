<?php

declare(strict_types=1);

/**
 * A kept discovery is used only for the folders it was made from; made for others, it stops the boot.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Tests\Unit\Package;

use PHPdot\Contracts\Package\KeptDiscovery;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class KeptDiscoveryTest extends TestCase
{
    #[Test]
    public function whatWasKeptForTheSameFoldersIsGivenBack(): void
    {
        $manifest = self::keeping(['routes' => KeptDiscovery::of(['/app/Site', '/app/Apps'], ['A', 'B'])]);

        self::assertSame(['A', 'B'], KeptDiscovery::found($manifest, 'routes', ['/app/Site', '/app/Apps']));
        self::assertNull(KeptDiscovery::found($manifest, 'listeners', ['/app/Site']));
    }

    #[Test]
    public function aListKeptForOtherFoldersStopsTheBoot(): void
    {
        $manifest = self::keeping(['routes' => KeptDiscovery::of(['/app/Site', '/app/Apps', '/app/Demo'], ['A'])]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("What optimize kept for 'routes' was found in other folders (/app/Site, /app/Apps, /app/Demo) than config names now (/app/Site, /app/Apps)");

        KeptDiscovery::found($manifest, 'routes', ['/app/Site', '/app/Apps']);
    }

    #[Test]
    public function aValueNotWrittenByOptimizeIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("What optimize kept for 'routes' cannot be read");

        KeptDiscovery::found(self::keeping(['routes' => ['A', 'B']]), 'routes', []);
    }

    /**
     * @param array<string, array<mixed>> $kept
     */
    private static function keeping(array $kept): ManifestInterface
    {
        return new readonly class ($kept) implements ManifestInterface {
            /**
             * @param array<string, array<mixed>> $kept
             */
            public function __construct(
                private array $kept,
            ) {}

            public function translationPaths(): array
            {
                return [];
            }

            public function implementing(string $type): array
            {
                return [];
            }

            public function attributed(string $attribute): array
            {
                return [];
            }

            public function cached(string $name): array|null
            {
                return $this->kept[$name] ?? null;
            }
        };
    }
}
