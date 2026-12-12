<?php

declare(strict_types=1);

/**
 * The migration that creates the connections table, as the text of a file the project keeps. The
 * package never runs it: `oauth:migration` writes it into the project, which runs it with its own.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Store;

use PHPdot\OAuth2\Client\Config\OAuth2ClientConfig;

final class ConnectionsMigration
{
    /**
     * The migration's name after its date; a migration of this name in the project is this one.
     */
    public const string NAME = 'oauth_keeps_its_connections';

    private const string SOURCE = <<<'PHP'
        <?php

        declare(strict_types=1);

        /**
         * The table phpdot/oauth2-client keeps its connections in, written by `php dot oauth:migration`. The file is
         * the project's: add the schema, roles, grants and row level security here, and keep `table` naming this table.
         */

        use PHPdot\Database\Migration\Migration;
        use PHPdot\Database\Schema\Blueprint;
        use PHPdot\Database\Schema\SchemaBuilder;

        return new class extends Migration {
            public function up(SchemaBuilder $schema): void
            {
                /**
                 * One account at one provider for one owner. The tokens are sealed; a refresh is claimed
                 * through lease_until, so only one refresher renews a connection at a time.
                 */
                $schema->create('{table}', static function (Blueprint $table): void {
                    $table->string('id', 32)->primary();
                    $table->string('owner', 191);
                    $table->string('provider', 64);
                    $table->string('account_id', 191);
                    $table->text('scopes');
                    $table->text('access_token');
                    $table->text('refresh_token')->nullable();
                    $table->bigInteger('expires_at')->nullable();
                    $table->string('status', 16);
                    $table->bigInteger('lease_until')->default(0);
                    $table->text('last_error')->nullable();
                    $table->bigInteger('refreshed_at')->nullable();
                    $table->bigInteger('created_at');
                    $table->unique(['owner', 'provider', 'account_id'], '{bare}_account_unique');
                    $table->index(['status', 'expires_at'], '{bare}_due_idx');
                });
            }

            public function down(SchemaBuilder $schema): void
            {
                $schema->dropIfExists('{table}');
            }
        };

        PHP;

    /**
     * The file's text, with the table name the configuration gives.
     */
    public static function source(OAuth2ClientConfig $config): string
    {
        $dot = strrpos($config->table, '.');

        return strtr(self::SOURCE, [
            '{table}' => $config->table,
            '{bare}' => $dot === false ? $config->table : substr($config->table, $dot + 1),
        ]);
    }
}
