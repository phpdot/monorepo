<?php

declare(strict_types=1);

/**
 * Channel
 *
 * The infrastructure channels. A channel says who wrote the line: application code writes
 * on its own name, the platform on one of these. Each channel is one log file.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\TraceLog\Log\Channel;

enum Channel: string
{
    case HTTP = 'http';
    case QUEUE = 'queue';
    case REALTIME = 'realtime';
    case MAIL = 'mail';
    case SECURITY = 'security';
}
