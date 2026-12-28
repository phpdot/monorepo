<?php

declare(strict_types=1);

/**
 * Where someone already signed in goes when they come to a door meant for the guest: the page they were on their way
 * to, when the door's address says which. RequireGuest asks it when the application binds one; without it, or when it
 * names nowhere, they are sent to the home route.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Http\Contract;

interface SignedInPlaceInterface
{
    /**
     * @param array<array-key, mixed> $query What the door's address carried, as anyone may have written it: the
     *                                       application answers only with an address it made itself
     */
    public function place(array $query): string|null;
}
