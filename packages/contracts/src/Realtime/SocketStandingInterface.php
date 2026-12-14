<?php

declare(strict_types=1);

/**
 * Says which socket identities are no longer allowed to stay connected.
 *
 * Asked periodically with every identity a worker holds, in one batch: a session that expired
 * on its own, an account an administrator disabled. Whoever owns sessions implements it. The
 * answer is identities, never bare ids: one user signed in on two devices is two identities, and
 * signing out on one leaves the other standing.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Realtime;

interface SocketStandingInterface
{
    /**
     * @param list<SocketIdentity> $identities Every distinct identity the worker's sockets carry
     *
     * @return list<SocketIdentity> The identities, among those given, that are no longer allowed
     */
    public function revoked(array $identities): array;
}
