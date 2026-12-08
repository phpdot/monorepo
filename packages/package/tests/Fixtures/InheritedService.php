<?php

declare(strict_types=1);

namespace PHPdot\Package\Tests\Fixtures;

use PHPdot\Container\Attribute\Scoped;

#[Scoped(inherit: true)]
final class InheritedService {}
