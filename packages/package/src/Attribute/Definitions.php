<?php

declare(strict_types=1);

/**
 * Definitions
 *
 * Marks a class as a definitions provider. phpdot/package discovers it during the
 * `post-autoload-dump` scan and calls it in `load()`, with the application's
 * configuration, so a package can bind entries whose ids come from config. The class
 * must implement {@see \PHPdot\Package\Contract\DefinitionsProvider}.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final class Definitions {}
