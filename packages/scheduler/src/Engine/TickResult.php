<?php

declare(strict_types=1);

/**
 * Everything one schedule can contribute to one tick pass.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Scheduler\Engine;

enum TickResult: string
{
    case NOT_DUE = 'not_due';
    case HOST_BUSY = 'host_busy';
    case OVERLAP_SKIPPED = 'overlap_skipped';
    case CLAIM_LOST = 'claim_lost';
    case PATTERN_ERROR = 'pattern_error';
    case STORE_ERROR = 'store_error';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
    case TIMED_OUT = 'timed_out';
    case INTERRUPTED = 'interrupted';
    case FENCED = 'fenced';
}
