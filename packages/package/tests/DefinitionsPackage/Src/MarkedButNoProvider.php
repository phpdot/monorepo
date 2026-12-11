<?php

declare(strict_types=1);

/**
 * A class marked #[Definitions] that does not implement the contract: the scan leaves it out.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Tests\DefinitionsPackage\Src;

use PHPdot\Package\Attribute\Definitions;

#[Definitions]
final class MarkedButNoProvider {}
