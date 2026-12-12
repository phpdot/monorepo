<?php

declare(strict_types=1);

namespace PHPdot\Package\Tests\Fixtures;

use Closure;
use PHPdot\Container\Attribute\Inject;
use PHPdot\Container\Attribute\Singleton;

#[Singleton]
final class OptionalEveryKindService
{
    public function __construct(
        public readonly SimpleService $service,
        #[Inject('sample.named')]
        public readonly null|SampleInterface $named = null,
        public readonly SampleInterface|SecondInterface|null $either = null,
        public readonly null|Closure $closure = null,
        public readonly StringMode|null $mode = null,
        public readonly int $count = 3,
    ) {}
}
