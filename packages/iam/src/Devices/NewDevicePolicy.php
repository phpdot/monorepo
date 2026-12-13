<?php

declare(strict_types=1);

/**
 * A device iam does not know is asked for a mailed code after the identifying step; a known one goes straight in.
 * The policy config/iam.php names `new-device`.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Devices;

use PHPdot\Iam\Authentication\AuthenticationContext;
use PHPdot\Iam\Authentication\Contract\AuthenticationPolicyInterface;
use PHPdot\Iam\Authentication\Requirement;
use PHPdot\Iam\Authentication\RequirementSet;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\SignInCode\SignInCodes;

final readonly class NewDevicePolicy implements AuthenticationPolicyInterface
{
    public function __construct(
        private KnownDevices $known,
        private DeviceScope $device,
        private IamConfig $config,
    ) {}

    public function requirementsFor(AuthenticationContext $context): RequirementSet
    {
        $identity = $context->identity;

        if ($this->known->knows((string) $identity->id(), $identity->type(), $this->device->current()->id ?? '')) {
            return RequirementSet::none();
        }

        return new RequirementSet([new Requirement(SignInCodes::FACTOR)->within($this->config->signInCodeSeconds)]);
    }
}
