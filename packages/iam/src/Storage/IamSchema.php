<?php

declare(strict_types=1);

/**
 * Creates the tables iam keeps its own records in.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Storage;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Schema\Blueprint;
use PHPdot\Iam\Config\IamConfig;

final readonly class IamSchema
{
    private const array TABLES = ['sessions', 'remember_tokens', 'known_devices', 'totp', 'backup_codes', 'signin_codes', 'passkeys', 'signin_links'];

    public function __construct(
        private DatabaseConnection $connection,
        private IamConfig $config,
    ) {}

    public function install(): void
    {
        $schema = $this->connection->schema();
        $sessions = $this->config->tablePrefix . 'sessions';
        $bare = self::bare($sessions);

        if (!$schema->hasTable($sessions)) {
            $schema->create($sessions, static function (Blueprint $blueprint) use ($bare): void {
                $blueprint->string('id', 32)->primary();
                $blueprint->string('token_hash', 64);
                $blueprint->string('identity_id', 191);
                $blueprint->string('identity_type', 64);
                $blueprint->string('device_id', 36);
                $blueprint->string('signed_in_with', 32);
                $blueprint->string('ip', 45)->nullable();
                $blueprint->string('city', 100)->nullable();
                $blueprint->string('country', 2)->nullable();
                $blueprint->text('agent');
                $blueprint->string('device_label', 191);
                $blueprint->bigInteger('created_at');
                $blueprint->bigInteger('last_seen_at');
                $blueprint->bigInteger('expires_at');
                $blueprint->bigInteger('ends_at');
                $blueprint->bigInteger('revoked_at')->nullable();
                $blueprint->string('revoked_reason', 64)->nullable();
                $blueprint->unique(['token_hash'], "{$bare}_token_unique");
                $blueprint->index(['identity_type', 'identity_id', 'device_id'], "{$bare}_identity_idx");
            });
        }

        $tokens = $this->config->tablePrefix . 'remember_tokens';
        $bare = self::bare($tokens);

        if (!$schema->hasTable($tokens)) {
            $schema->create($tokens, static function (Blueprint $blueprint) use ($bare): void {
                $blueprint->string('id', 32)->primary();
                $blueprint->string('identity_id', 191);
                $blueprint->string('identity_type', 64);
                $blueprint->string('device_id', 36);
                $blueprint->string('secret_hash', 64);
                $blueprint->bigInteger('created_at');
                $blueprint->bigInteger('expires_at');
                $blueprint->bigInteger('consumed_at')->nullable();
                $blueprint->bigInteger('revoked_at')->nullable();
                $blueprint->index(['identity_type', 'identity_id', 'device_id'], "{$bare}_identity_idx");
            });
        }

        $known = $this->config->tablePrefix . 'known_devices';
        $bare = self::bare($known);

        if (!$schema->hasTable($known)) {
            $schema->create($known, static function (Blueprint $blueprint) use ($bare): void {
                $blueprint->string('id', 32)->primary();
                $blueprint->string('identity_id', 191);
                $blueprint->string('identity_type', 64);
                $blueprint->string('device_id', 36);
                $blueprint->string('carried_from', 36)->nullable();
                $blueprint->bigInteger('created_at');
                $blueprint->bigInteger('forgotten_at')->nullable();
                $blueprint->index(['identity_type', 'identity_id'], "{$bare}_identity_idx");
                $blueprint->index(['device_id'], "{$bare}_device_idx");
            });
        }

        $apps = $this->config->tablePrefix . 'totp';
        $bare = self::bare($apps);

        if (!$schema->hasTable($apps)) {
            $schema->create($apps, static function (Blueprint $blueprint) use ($bare): void {
                $blueprint->string('id', 32)->primary();
                $blueprint->string('identity_id', 191);
                $blueprint->string('identity_type', 64);
                $blueprint->string('live_key', 64)->nullable();
                $blueprint->text('secret');
                $blueprint->bigInteger('created_at');
                $blueprint->bigInteger('confirmed_at')->nullable();
                $blueprint->bigInteger('last_used_step')->nullable();
                $blueprint->bigInteger('deleted_at')->nullable();
                $blueprint->unique(['live_key'], "{$bare}_live_unique");
            });
        }

        $codes = $this->config->tablePrefix . 'backup_codes';
        $bare = self::bare($codes);

        if (!$schema->hasTable($codes)) {
            $schema->create($codes, static function (Blueprint $blueprint) use ($bare): void {
                $blueprint->string('id', 32)->primary();
                $blueprint->string('identity_key', 64);
                $blueprint->string('identity_id', 191);
                $blueprint->string('identity_type', 64);
                $blueprint->string('batch_id', 32);
                $blueprint->string('code_hash', 64);
                $blueprint->bigInteger('created_at');
                $blueprint->bigInteger('used_at')->nullable();
                $blueprint->bigInteger('revoked_at')->nullable();
                $blueprint->index(['identity_key'], "{$bare}_identity_idx");
            });
        }

        $signInCodes = $this->config->tablePrefix . 'signin_codes';
        $bare = self::bare($signInCodes);

        if (!$schema->hasTable($signInCodes)) {
            $schema->create($signInCodes, static function (Blueprint $blueprint) use ($bare): void {
                $blueprint->string('id', 32)->primary();
                $blueprint->string('identity_key', 64);
                $blueprint->string('identity_id', 191);
                $blueprint->string('identity_type', 64);
                $blueprint->string('marker_hash', 64);
                $blueprint->bigInteger('issued_at');
                $blueprint->bigInteger('expires_at');
                $blueprint->bigInteger('consumed_at')->nullable();
                $blueprint->bigInteger('superseded_at')->nullable();
                $blueprint->index(['identity_key'], "{$bare}_identity_idx");
            });
        }

        $passkeys = $this->config->tablePrefix . 'passkeys';
        $bare = self::bare($passkeys);

        if (!$schema->hasTable($passkeys)) {
            $schema->create($passkeys, static function (Blueprint $blueprint) use ($bare): void {
                $blueprint->string('id', 32)->primary();
                $blueprint->string('identity_key', 64);
                $blueprint->string('identity_id', 191);
                $blueprint->string('identity_type', 64);
                $blueprint->string('live_key', 64)->nullable();
                $blueprint->text('record');
                $blueprint->bigInteger('counter');
                $blueprint->string('name', 100);
                $blueprint->bigInteger('added_at');
                $blueprint->bigInteger('last_used_at')->nullable();
                $blueprint->bigInteger('deleted_at')->nullable();
                $blueprint->unique(['live_key'], "{$bare}_live_unique");
                $blueprint->index(['identity_key'], "{$bare}_identity_idx");
            });
        }

        $links = $this->config->tablePrefix . 'signin_links';
        $bare = self::bare($links);

        if (!$schema->hasTable($links)) {
            $schema->create($links, static function (Blueprint $blueprint) use ($bare): void {
                $blueprint->string('id', 32)->primary();
                $blueprint->string('identity_key', 64);
                $blueprint->string('identity_id', 191);
                $blueprint->string('identity_type', 64);
                $blueprint->string('provider', 64);
                $blueprint->string('subject', 255);
                $blueprint->string('live_key', 64)->nullable();
                $blueprint->string('email', 320)->nullable();
                $blueprint->string('name', 255);
                $blueprint->text('avatar')->nullable();
                $blueprint->bigInteger('added_at');
                $blueprint->bigInteger('last_used_at')->nullable();
                $blueprint->bigInteger('deleted_at')->nullable();
                $blueprint->unique(['live_key'], "{$bare}_live_unique");
                $blueprint->index(['identity_key'], "{$bare}_identity_idx");
            });
        }
    }

    public function installed(): bool
    {
        foreach (self::TABLES as $table) {
            if (!$this->connection->schema()->hasTable($this->config->tablePrefix . $table)) {
                return false;
            }
        }

        return true;
    }

    public function drop(): void
    {
        foreach (self::TABLES as $table) {
            $this->connection->schema()->dropIfExists($this->config->tablePrefix . $table);
        }
    }

    private static function bare(string $table): string
    {
        $dot = strrpos($table, '.');

        return $dot === false ? $table : substr($table, $dot + 1);
    }
}
