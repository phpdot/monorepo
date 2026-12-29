<?php

declare(strict_types=1);

/**
 * The translations service and the database language list, each on the connection config/translatable.php names.
 * The language list is not bound to LanguagesInterface here: the project chooses which list i18n reads.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Translatable;

use function PHPdot\Container\scoped;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Contracts\Server\WorkerMemoryInterface;
use PHPdot\Database\Config\DatabaseConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Translatable\Config\TranslatableConfig;
use PHPdot\Translatable\Exception\TranslatableException;
use Psr\Container\ContainerInterface;

#[Definitions]
final class TranslatableDefinitions implements DefinitionsProviderInterface
{
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $translatable = $config->dto('translatable', TranslatableConfig::class);
        $id = $config->dto('database', DatabaseConfig::class)->id($translatable->connection);

        return [
            Translations::class => scoped(static fn(ContainerInterface $c): Translations => new Translations(self::connection($c, $id), $translatable)),
            DatabaseLanguages::class => scoped(static fn(ContainerInterface $c): DatabaseLanguages => new DatabaseLanguages(static fn(): DatabaseConnection => self::connection($c, $id), $translatable, self::memory($c))),
        ];
    }

    private static function memory(ContainerInterface $c): WorkerMemoryInterface|null
    {
        $memory = $c->has(WorkerMemoryInterface::class) ? $c->get(WorkerMemoryInterface::class) : null;

        return $memory instanceof WorkerMemoryInterface ? $memory : null;
    }

    /**
     * @throws TranslatableException When the container does not hold the connection
     */
    private static function connection(ContainerInterface $c, string $id): DatabaseConnection
    {
        $connection = $c->get($id);

        return $connection instanceof DatabaseConnection ? $connection : throw new TranslatableException("The container did not yield the database connection '{$id}' for the translations.");
    }
}
