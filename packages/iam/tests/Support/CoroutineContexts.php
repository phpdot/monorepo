<?php

declare(strict_types=1);

/**
 * A context per Swoole coroutine, each able to read what its ancestors hold.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Support;

use PHPdot\Container\Context\ArrayContext;
use PHPdot\Contracts\Container\ContextAncestryInterface;
use PHPdot\Contracts\Container\ContextInterface;
use PHPdot\Contracts\Container\ContextProviderInterface;
use Swoole\Coroutine;

final class CoroutineContexts implements ContextProviderInterface, ContextAncestryInterface
{
    /** @var array<int, ArrayContext> */
    private array $contexts = [];

    public function getContext(): ContextInterface
    {
        return $this->contexts[$this->id()] ??= new ArrayContext();
    }

    public function inherited(string $id): object|null
    {
        $coroutine = Coroutine::getPcid();

        while (is_int($coroutine) && $coroutine > 0) {
            $entry = isset($this->contexts[$coroutine]) ? $this->contexts[$coroutine]->get($id) : null;

            if ($entry !== null) {
                return $entry;
            }

            $coroutine = Coroutine::getPcid($coroutine);
        }

        return null;
    }

    private function id(): int
    {
        $id = Coroutine::getCid();

        return is_int($id) ? $id : 0;
    }
}
