<?php

declare(strict_types=1);

/**
 * What became of one publication a worker was handed.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox;

enum WorkOutcome: string
{
    case COMPLETED = 'completed';
    case RETRYING = 'retrying';
    case FAILED = 'failed';
    case SKIPPED = 'skipped';
}
