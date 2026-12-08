<?php

declare(strict_types=1);

/**
 * A single proof the policy demands, named by the factor that satisfies it
 * (matching some AuthenticationStageInterface::factor()), with optional per-requirement
 * hints passed through to that stage. It may name alternatives: other factors any one of
 * which satisfies it as well.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authentication;

use PHPdot\Iam\Exception\InvalidRequirementException;

final readonly class Requirement
{
    /**
     * @param string $factor
     * @param array<string, mixed> $params
     * @param list<string> $alternatives Other factors that satisfy this requirement just as well
     */
    public function __construct(
        public string $factor,
        public array $params = [],
        public array $alternatives = [],
    ) {
        if ($factor === '' || in_array('', $alternatives, true)) {
            throw new InvalidRequirementException('Requirement factor must not be empty.');
        }

        if (count(array_unique([$factor, ...$alternatives])) !== count($alternatives) + 1) {
            throw new InvalidRequirementException('A requirement names each factor once.');
        }
    }

    /**
     * A requirement that any one of these factors satisfies.
     */
    public static function anyOf(string $factor, string ...$alternatives): self
    {
        return new self($factor, [], array_values($alternatives));
    }

    /**
     * @return list<string> Every factor that satisfies it, the first one named first
     */
    public function factors(): array
    {
        return [$this->factor, ...$this->alternatives];
    }

    public function metBy(string $factor): bool
    {
        return in_array($factor, $this->factors(), true);
    }
}
