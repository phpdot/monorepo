<?php

declare(strict_types=1);

/**
 * ListenerSignature resolves no event for a listener class that cannot be loaded.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server\Tests\Unit;

use PHPdot\Server\Listener\ListenerSignature;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ListenerBridgeUnloadableClassTest extends TestCase
{
    #[Test]
    public function signatureResolvesNoEventForAnUnloadableClass(): void
    {
        self::assertNull(ListenerSignature::eventTypeOf('PHPdot\\Server\\Tests\\Unit\\DoesNotExist'), 'unloadable → no event');
    }
}
