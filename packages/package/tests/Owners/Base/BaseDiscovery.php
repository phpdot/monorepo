<?php

declare(strict_types=1);

namespace PHPdot\Package\Tests\Owners\Base;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\DiscoveryInterface;
use PHPdot\Contracts\Package\ManifestInterface;

final class BaseDiscovery implements DiscoveryInterface
{
    public function name(): string
    {
        return 'base.greetings';
    }

    public function discover(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        return ['found by Base'];
    }
}
