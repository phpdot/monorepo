<?php

declare(strict_types=1);

/**
 * A serializer the container builds finds the cipher the application bound.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Tests\Integration;

use PHPdot\Container\ContainerBuilder;
use PHPdot\Contracts\Crypt\CipherInterface;
use PHPdot\EventOutbox\EventSerializer;
use PHPdot\EventOutbox\Exception\UnstorableEventException;
use PHPdot\EventOutbox\Tests\Support\PasswordResetRequested;
use PHPdot\EventOutbox\Tests\Support\XorCipher;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ContainerWiringTest extends TestCase
{
    #[Test]
    public function aSerializerBuiltByTheContainerEncryptsWithTheBoundCipher(): void
    {
        $serializer = new ContainerBuilder()
            ->addDefinitions([CipherInterface::class => new XorCipher()])
            ->build()
            ->get(EventSerializer::class);

        self::assertInstanceOf(EventSerializer::class, $serializer);

        $serializer->validate(PasswordResetRequested::class);
    }

    #[Test]
    public function aSerializerBuiltByTheContainerWithNoCipherBoundRefusesASensitiveEvent(): void
    {
        $serializer = new ContainerBuilder()->build()->get(EventSerializer::class);

        self::assertInstanceOf(EventSerializer::class, $serializer);

        $this->expectException(UnstorableEventException::class);
        $this->expectExceptionMessage('no cipher is bound');

        $serializer->validate(PasswordResetRequested::class);
    }
}
