<?php

declare(strict_types=1);

/**
 * Answers who holds an e-mail address: the identity that may sign in and has confirmed the
 * address as its own. Nobody else is ever offered a provider account that carries it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SignInLinks\Contract;

interface EmailHolderInterface
{
    /**
     * @return array{id: string, type: string}|null
     */
    public function holder(string $email): array|null;
}
