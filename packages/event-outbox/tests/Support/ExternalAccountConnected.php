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

final readonly class ExternalAccountConnected implements AsyncEventInterface
{
    public function __construct(
        public Envelope $envelope,
        public string $user_id,
        public string $provider,
        public string $subject = '',
    ) {}
}
