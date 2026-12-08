<?php

declare(strict_types=1);

/**
 * A sign-in for tests: it registers a session for whoever it admits and records who it was asked to let in.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Support;

use PHPdot\Iam\Devices\Device;
use PHPdot\Iam\Remember\Contract\RememberedSignInInterface;
use PHPdot\Iam\Remember\Redemption;
use PHPdot\Iam\Sessions\Contract\SessionRegistryInterface;

final class FakeRememberedSignIn implements RememberedSignInInterface
{
    public string|null $current = null;

    public bool $admits = true;

    /**
     * @var list<Redemption>
     */
    public array $asked = [];

    public function __construct(
        private readonly SessionRegistryInterface $sessions,
    ) {}

    public function current(): string|null
    {
        return $this->current;
    }

    public function reenter(Redemption $remembered): string|null
    {
        $this->asked[] = $remembered;

        if (!$this->admits) {
            return null;
        }

        return $this->current = $this->sessions->open($remembered->identityId, $remembered->identityType, new Device($remembered->deviceId), bin2hex(random_bytes(8)), 'remembered', 3600, endsAt: $remembered->expiresAt);
    }
}
