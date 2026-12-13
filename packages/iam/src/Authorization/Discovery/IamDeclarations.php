<?php

declare(strict_types=1);

/**
 * The permissions and policies the apps declare in the folders config/iam.php names, as plain values `optimize` can
 * keep; the catalogs are then built from the kept values without scanning.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authorization\Discovery;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\DiscoveryInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Exception\IamException;

final readonly class IamDeclarations implements DiscoveryInterface
{
    public const string NAME = 'iam.declarations';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return array{permissions: list<array{key: string, name: string, description: string, root: bool, declaredBy: string}>, policies: list<array{policy: string, resource: string}>}
     */
    public function discover(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $found = new IamScan()->run($config->dto('iam', IamConfig::class)->discoveryPaths);

        return [
            'permissions' => array_map(static fn(DiscoveredPermission $one): array => [
                'key' => $one->key,
                'name' => $one->name,
                'description' => $one->description,
                'root' => $one->root,
                'declaredBy' => $one->declaredBy,
            ], $found['permissions']),
            'policies' => array_map(static fn(DiscoveredPolicy $one): array => ['policy' => $one->policy, 'resource' => $one->resource], $found['policies']),
        ];
    }

    /**
     * What a scan found, from the values `optimize` kept.
     *
     * @param array<mixed> $kept
     *
     * @throws IamException When the kept values are not what this discovery writes
     *
     * @return array{permissions: list<DiscoveredPermission>, policies: list<DiscoveredPolicy>}
     */
    public static function restore(array $kept): array
    {
        $permissions = [];
        $policies = [];

        foreach (self::listOf($kept, 'permissions') as $one) {
            $permissions[] = new DiscoveredPermission(
                key: self::text($one, 'key'),
                name: self::text($one, 'name'),
                description: self::text($one, 'description'),
                root: ($one['root'] ?? null) === true,
                declaredBy: self::text($one, 'declaredBy'),
            );
        }

        foreach (self::listOf($kept, 'policies') as $one) {
            $policies[] = new DiscoveredPolicy(policy: self::text($one, 'policy'), resource: self::text($one, 'resource'));
        }

        return ['permissions' => $permissions, 'policies' => $policies];
    }

    /**
     * @param array<mixed> $kept
     *
     * @return list<array<mixed>>
     */
    private static function listOf(array $kept, string $key): array
    {
        $list = $kept[$key] ?? null;

        if (!is_array($list)) {
            throw self::unreadable();
        }

        $rows = [];

        foreach ($list as $row) {
            $rows[] = is_array($row) ? $row : throw self::unreadable();
        }

        return $rows;
    }

    /**
     * @param array<mixed> $row
     */
    private static function text(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        return is_string($value) ? $value : throw self::unreadable();
    }

    private static function unreadable(): IamException
    {
        return new IamException('The permissions and policies optimize kept cannot be read: run optimize again or optimize:clear.');
    }
}
