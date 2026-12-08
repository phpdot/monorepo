<?php

declare(strict_types=1);

/**
 * Thrown by a background listener when trying again cannot help — an address that does not
 * exist, a record that is gone. The publication fails at once instead of being retried.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Event;

use RuntimeException;

final class PermanentFailure extends RuntimeException {}
