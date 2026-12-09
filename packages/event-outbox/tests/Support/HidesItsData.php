<?php

declare(strict_types=1);

/**
 * A fixture for the serializer and worker tests.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Tests\Support;

use PHPdot\Contracts\Event\AsyncEventInterface;
use PHPdot\Contracts\Event\Envelope;

final readonly class HidesItsData implements AsyncEventInterface
{
    public Envelope $envelope;

    public function __construct(Envelope $envelope, private string $secret)
    {
        $this->envelope = $envelope;
    }

    public function secret(): string
    {
        return $this->secret;
    }
}
