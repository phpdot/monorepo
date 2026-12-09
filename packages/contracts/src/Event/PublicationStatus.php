<?php

declare(strict_types=1);

/**
 * Where a publication stands: pending until the relay queues it, processing while a worker runs
 * its listener, then completed — or failed when its attempts are spent.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Event;

enum PublicationStatus: string
{
    case PENDING = 'pending';
    case QUEUED = 'queued';
    case PROCESSING = 'processing';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
}
