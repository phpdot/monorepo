<?php

declare(strict_types=1);

/**
 * A translation asked for in a way the package refuses: outside a transaction, without the default language's text,
 * for a language that does not exist, or with a configuration that cannot work.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Translatable\Exception;

use RuntimeException;

final class TranslatableException extends RuntimeException {}
