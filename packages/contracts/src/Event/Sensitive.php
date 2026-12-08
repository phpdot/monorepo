<?php

declare(strict_types=1);

/**
 * Marks a constructor parameter of a background event as a secret: it is encrypted before the
 * event is stored and decrypted when the event is read back.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Event;

use Attribute;

#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class Sensitive {}
