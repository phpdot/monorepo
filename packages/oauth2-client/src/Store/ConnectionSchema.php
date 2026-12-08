<?php

declare(strict_types=1);

/**
 * Creates the connections table.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Store;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Schema\Blueprint;
use PHPdot\OAuth2\Client\Config\OAuth2ClientConfig;

final readonly class ConnectionSchema
{
    public function __construct(
        private DatabaseConnection $connection,
        private OAuth2ClientConfig $config,
    ) {}

    public function install(): void
    {
        $schema = $this->connection->schema();

        if ($schema->hasTable($this->config->table)) {
            return;
        }

        $dot = strrpos($this->config->table, '.');
        $bare = $dot === false ? $this->config->table : substr($this->config->table, $dot + 1);

        $schema->create($this->config->table, static function (Blueprint $blueprint) use ($bare): void {
            $blueprint->string('id', 32)->primary();
            $blueprint->string('owner', 191);
            $blueprint->string('provider', 64);
            $blueprint->string('account_id', 191);
            $blueprint->text('scopes');
            $blueprint->text('access_token');
            $blueprint->text('refresh_token')->nullable();
            $blueprint->bigInteger('expires_at')->nullable();
            $blueprint->string('status', 16);
            $blueprint->bigInteger('lease_until')->default(0);
            $blueprint->text('last_error')->nullable();
            $blueprint->bigInteger('refreshed_at')->nullable();
            $blueprint->bigInteger('created_at');
            $blueprint->unique(['owner', 'provider', 'account_id'], "{$bare}_account_unique");
            $blueprint->index(['status', 'expires_at'], "{$bare}_due_idx");
        });
    }

    public function installed(): bool
    {
        return $this->connection->schema()->hasTable($this->config->table);
    }

    public function drop(): void
    {
        $this->connection->schema()->dropIfExists($this->config->table);
    }
}
