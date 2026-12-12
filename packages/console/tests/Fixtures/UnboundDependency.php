<?php

declare(strict_types=1);

namespace PHPdot\Console\Tests\Fixtures;

/**
 * An interface no container binds.
 */
interface UnboundDependency
{
    public function answer(): string;
}
