<?php

declare(strict_types=1);

/**
 * Finds the classes with #[AsTool] methods in the folders config/mcp.php names. `optimize` keeps the list; the tool
 * registry then reads the tools from those classes without scanning.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Mcp\Tool;

use PHPdot\Attribute\Scanner;
use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\DiscoveryInterface;
use PHPdot\Contracts\Package\KeptDiscovery;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Mcp\Server\McpConfig;
use ReflectionMethod;

final readonly class ToolClasses implements DiscoveryInterface
{
    public const string NAME = 'mcp.tools';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return array{paths: list<string>, found: array<mixed>}
     */
    public function discover(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $configured = $config->dto('mcp', McpConfig::class)->discoveryDirs;
        $directories = self::existing($configured);

        if ($directories === []) {
            return KeptDiscovery::of($configured, []);
        }

        $classes = [];

        foreach (new Scanner()->scan($directories, filter: [AsTool::class], visibilityFilter: ReflectionMethod::IS_PUBLIC)->findMethodAttributes(AsTool::class) as $result) {
            $classes[] = $result->class;
        }

        return KeptDiscovery::of($configured, array_values(array_unique($classes)));
    }

    /**
     * The configured folders that exist: a missing one holds no tool.
     *
     * @param array<string> $directories
     *
     * @return list<string>
     */
    public static function existing(array $directories): array
    {
        return array_values(array_filter($directories, is_dir(...)));
    }
}
