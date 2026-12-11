<?php

declare(strict_types=1);

/**
 * The asset contract is two lookups, a stylesheet's address and a script's, each from an entry name.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Tests\Unit\Asset;

use PHPdot\Contracts\Asset\AssetUrlsInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionNamedType;

final class AssetUrlsInterfaceTest extends TestCase
{
    #[Test]
    public function eachLookupTakesAnEntryNameAndGivesAnAddress(): void
    {
        $shapes = [];

        foreach (['css', 'js'] as $name) {
            $method = new ReflectionMethod(AssetUrlsInterface::class, $name);
            $parameters = $method->getParameters();
            $returns = $method->getReturnType();
            $takes = $parameters[0]->getType();

            $shapes[$name] = [
                count($parameters),
                $parameters[0]->getName(),
                $takes instanceof ReflectionNamedType ? $takes->getName() : null,
                $returns instanceof ReflectionNamedType ? $returns->getName() : null,
            ];
        }

        self::assertSame(['css' => [1, 'entry', 'string', 'string'], 'js' => [1, 'entry', 'string', 'string']], $shapes);
        self::assertSame(['css', 'js'], array_map(static fn(ReflectionMethod $m): string => $m->getName(), new \ReflectionClass(AssetUrlsInterface::class)->getMethods()));
    }
}
