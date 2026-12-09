<?php

declare(strict_types=1);

/**
 * A range source that answers what it was given and remembers the prefixes it was asked for.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Tests\Unit;

use PHPdot\Password\Contract\RangeSourceInterface;

final class RecordingSource implements RangeSourceInterface
{
    /**
     * @var list<string>
     */
    public array $asked = [];

    public function __construct(
        private readonly string|null $range,
    ) {}

    public function range(string $prefix): string|null
    {
        $this->asked[] = $prefix;

        return $this->range;
    }
}
