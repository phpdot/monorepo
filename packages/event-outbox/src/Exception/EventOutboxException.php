<?php

declare(strict_types=1);

/**
 * The base of every failure this package raises.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Exception;

use RuntimeException;

class EventOutboxException extends RuntimeException {}
