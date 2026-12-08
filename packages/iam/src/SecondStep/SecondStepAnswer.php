<?php

declare(strict_types=1);

/**
 * What became of one second-step answer: right, wrong with so many answers left, or refused
 * because the identity's door is closed.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SecondStep;

final readonly class SecondStepAnswer
{
    /**
     * @param string $kind The factor answered with
     * @param bool $right
     * @param bool $closed Whether the answer was refused unread: too many wrong ones came before it
     * @param int $left Wrong answers still allowed in the window
     */
    private function __construct(
        public string $kind,
        public bool $right,
        public bool $closed,
        public int $left,
    ) {}

    public static function right(string $kind, int $left): self
    {
        return new self($kind, true, false, $left);
    }

    public static function wrong(string $kind, int $left): self
    {
        return new self($kind, false, false, $left);
    }

    public static function closed(string $kind): self
    {
        return new self($kind, false, true, 0);
    }
}
