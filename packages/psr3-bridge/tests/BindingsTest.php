<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Psr3Bridge\Tests;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Inject;
use PHPdot\Psr3Bridge\Psr3Writer;
use PHPdot\Psr3Bridge\TracerLogger;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionMethod;

final class BindingsTest extends TestCase
{
    #[Test]
    public function theTracerIsTheApplicationsLogger(): void
    {
        self::assertSame(LoggerInterface::class, new ReflectionClass(TracerLogger::class)->getAttributes(Binds::class)[0]->newInstance()->interface);
    }

    #[Test]
    public function theWriterForwardsToItsOwnTargetNeverToTheTracersLogger(): void
    {
        $logger = new ReflectionMethod(Psr3Writer::class, '__construct')->getParameters()[0];

        self::assertSame('psr3.target', $logger->getAttributes(Inject::class)[0]->newInstance()->name);
    }
}
