<?php

declare(strict_types=1);

/**
 * The migration that creates iam's tables, as the text of a file the project keeps. iam never runs
 * it: `iam:migration` writes it into the project, which edits it freely and runs it with its own.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Storage;

use PHPdot\Iam\Config\IamConfig;

final class IamMigration
{
    /**
     * The migration's name after its date; a migration of this name in the project is this one.
     */
    public const string NAME = 'iam_keeps_its_records';

    private const array TABLES = ['sessions', 'remember_tokens', 'known_devices', 'totp', 'backup_codes', 'signin_codes', 'passkeys', 'signin_links'];

    private const string SOURCE = <<<'PHP'
        <?php

        declare(strict_types=1);

        /**
         * The tables phpdot/iam keeps its records in, written by `php dot iam:migration`. The file is the project's:
         * add the schema, roles, grants and row level security here, and keep iam's `tablePrefix` naming these tables.
         */

        use PHPdot\Database\Migration\Migration;
        use PHPdot\Database\Schema\Blueprint;
        use PHPdot\Database\Schema\SchemaBuilder;

        return new class extends Migration {
            public function up(SchemaBuilder $schema): void
            {
                /**
                 * A sign-in. Only its token's hash is kept; the device is kept as what its browser said
                 * (agent), and iam reads the browser, the system and whether it is handheld from it.
                 */
                $schema->create('{sessions}', static function (Blueprint $table): void {
                    $table->string('id', 32)->primary();
                    $table->string('token_hash', 64);
                    $table->string('identity_id', 191);
                    $table->string('identity_type', 64);
                    $table->string('device_id', 36);
                    $table->string('signed_in_with', 32);
                    $table->string('ip', 45)->nullable();
                    $table->string('city', 100)->nullable();
                    $table->string('country', 2)->nullable();
                    $table->text('agent');
                    $table->bigInteger('created_at');
                    $table->bigInteger('last_seen_at');
                    $table->bigInteger('expires_at');
                    $table->bigInteger('ends_at');
                    $table->bigInteger('revoked_at')->nullable();
                    $table->string('revoked_reason', 64)->nullable();
                    $table->unique(['token_hash'], '{sessions:bare}_token_unique');
                    $table->index(['identity_type', 'identity_id', 'device_id'], '{sessions:bare}_identity_idx');
                });

                /**
                 * A browser kept signed in. Only the secret's hash is kept; a token is spent on every use.
                 */
                $schema->create('{remember_tokens}', static function (Blueprint $table): void {
                    $table->string('id', 32)->primary();
                    $table->string('identity_id', 191);
                    $table->string('identity_type', 64);
                    $table->string('device_id', 36);
                    $table->string('secret_hash', 64);
                    $table->bigInteger('created_at');
                    $table->bigInteger('expires_at');
                    $table->bigInteger('consumed_at')->nullable();
                    $table->bigInteger('revoked_at')->nullable();
                    $table->index(['identity_type', 'identity_id', 'device_id'], '{remember_tokens:bare}_identity_idx');
                });

                /**
                 * A device an identity has signed in on before, once for each identity; a sign-in from one not
                 * known here is news.
                 */
                $schema->create('{known_devices}', static function (Blueprint $table): void {
                    $table->string('id', 32)->primary();
                    $table->string('identity_id', 191);
                    $table->string('identity_type', 64);
                    $table->string('device_id', 36);
                    $table->string('carried_from', 36)->nullable();
                    $table->bigInteger('created_at');
                    $table->bigInteger('forgotten_at')->nullable();
                    $table->unique(['identity_type', 'identity_id', 'device_id'], '{known_devices:bare}_identity_device_unique');
                    $table->index(['device_id'], '{known_devices:bare}_device_idx');
                });

                /**
                 * An authenticator app. The secret is sealed; the last step used is kept so a code is
                 * never accepted twice.
                 */
                $schema->create('{totp}', static function (Blueprint $table): void {
                    $table->string('id', 32)->primary();
                    $table->string('identity_id', 191);
                    $table->string('identity_type', 64);
                    $table->string('live_key', 64)->nullable();
                    $table->text('secret');
                    $table->bigInteger('created_at');
                    $table->bigInteger('confirmed_at')->nullable();
                    $table->bigInteger('last_used_step')->nullable();
                    $table->bigInteger('deleted_at')->nullable();
                    $table->unique(['live_key'], '{totp:bare}_live_unique');
                });

                /**
                 * A recovery code, kept as its hash; a new batch revokes the one before.
                 */
                $schema->create('{backup_codes}', static function (Blueprint $table): void {
                    $table->string('id', 32)->primary();
                    $table->string('identity_key', 64);
                    $table->string('identity_id', 191);
                    $table->string('identity_type', 64);
                    $table->string('batch_id', 32);
                    $table->string('code_hash', 64);
                    $table->bigInteger('created_at');
                    $table->bigInteger('used_at')->nullable();
                    $table->bigInteger('revoked_at')->nullable();
                    $table->index(['identity_key'], '{backup_codes:bare}_identity_idx');
                });

                /**
                 * A code sent to sign in with; a newer one supersedes it.
                 */
                $schema->create('{signin_codes}', static function (Blueprint $table): void {
                    $table->string('id', 32)->primary();
                    $table->string('identity_key', 64);
                    $table->string('identity_id', 191);
                    $table->string('identity_type', 64);
                    $table->string('marker_hash', 64);
                    $table->bigInteger('issued_at');
                    $table->bigInteger('expires_at');
                    $table->bigInteger('consumed_at')->nullable();
                    $table->bigInteger('superseded_at')->nullable();
                    $table->index(['identity_key'], '{signin_codes:bare}_identity_idx');
                });

                /**
                 * A passkey: the record phpdot/webauthn keeps, with the name its owner sees.
                 */
                $schema->create('{passkeys}', static function (Blueprint $table): void {
                    $table->string('id', 32)->primary();
                    $table->string('identity_key', 64);
                    $table->string('identity_id', 191);
                    $table->string('identity_type', 64);
                    $table->string('live_key', 64)->nullable();
                    $table->text('record');
                    $table->bigInteger('counter');
                    $table->string('name', 100);
                    $table->bigInteger('added_at');
                    $table->bigInteger('last_used_at')->nullable();
                    $table->bigInteger('deleted_at')->nullable();
                    $table->unique(['live_key'], '{passkeys:bare}_live_unique');
                    $table->index(['identity_key'], '{passkeys:bare}_identity_idx');
                });

                /**
                 * An outside provider's account linked to an identity, to sign in with.
                 */
                $schema->create('{signin_links}', static function (Blueprint $table): void {
                    $table->string('id', 32)->primary();
                    $table->string('identity_key', 64);
                    $table->string('identity_id', 191);
                    $table->string('identity_type', 64);
                    $table->string('provider', 64);
                    $table->string('subject', 255);
                    $table->string('live_key', 64)->nullable();
                    $table->string('email', 320)->nullable();
                    $table->string('name', 255);
                    $table->text('avatar')->nullable();
                    $table->bigInteger('added_at');
                    $table->bigInteger('last_used_at')->nullable();
                    $table->bigInteger('deleted_at')->nullable();
                    $table->unique(['live_key'], '{signin_links:bare}_live_unique');
                    $table->index(['identity_key'], '{signin_links:bare}_identity_idx');
                });
            }

            public function down(SchemaBuilder $schema): void
            {
                $schema->dropIfExists('{signin_links}');
                $schema->dropIfExists('{passkeys}');
                $schema->dropIfExists('{signin_codes}');
                $schema->dropIfExists('{backup_codes}');
                $schema->dropIfExists('{totp}');
                $schema->dropIfExists('{known_devices}');
                $schema->dropIfExists('{remember_tokens}');
                $schema->dropIfExists('{sessions}');
            }
        };

        PHP;

    /**
     * The migration's name for a known device's last use, after its date.
     */
    public const string KNOWN_DEVICES_USED = 'iam_known_devices_remember_their_last_use';

    /**
     * A known device keeps when it was last used, so one unused for long is asked again. The rows already there
     * start from when they were made.
     */
    private const string KNOWN_DEVICES_USED_SOURCE = <<<'PHP'
        <?php

        declare(strict_types=1);

        /**
         * phpdot/iam's known devices keep when each was last used, written by `php dot iam:migration`. The rows already
         * there start from when they were made. The file is the project's, as the first one is.
         */

        use PHPdot\Database\Migration\Migration;
        use PHPdot\Database\Schema\Blueprint;
        use PHPdot\Database\Schema\SchemaBuilder;

        return new class extends Migration {
            public function up(SchemaBuilder $schema): void
            {
                $schema->table('{known_devices}', static function (Blueprint $table): void {
                    $table->bigInteger('used_at')->nullable();
                });

                $schema->getConnection()->affectingStatement('UPDATE {known_devices} SET used_at = created_at WHERE used_at IS NULL');
            }

            public function down(SchemaBuilder $schema): void
            {
                if ($schema->hasTable('{known_devices}')) {
                    $schema->table('{known_devices}', static function (Blueprint $table): void {
                        $table->dropColumn('used_at');
                    });
                }
            }
        };

        PHP;

    /**
     * Every migration iam's tables need, in the order they run: name => the file's text. Their names sort in that
     * order too, since files written in the same second run by name.
     *
     * @return array<string, string>
     */
    public static function all(IamConfig $config): array
    {
        return [
            self::NAME => self::source($config),
            self::KNOWN_DEVICES_USED => self::named(self::KNOWN_DEVICES_USED_SOURCE, $config),
        ];
    }

    /**
     * The file's text, with the table names the configuration gives.
     */
    public static function source(IamConfig $config): string
    {
        return self::named(self::SOURCE, $config);
    }

    /**
     * A migration's text with the table names the configuration gives.
     */
    private static function named(string $source, IamConfig $config): string
    {
        $names = [];

        foreach (self::TABLES as $table) {
            $name = $config->tablePrefix . $table;
            $dot = strrpos($name, '.');
            $names['{' . $table . '}'] = $name;
            $names['{' . $table . ':bare}'] = $dot === false ? $name : substr($name, $dot + 1);
        }

        return strtr($source, $names);
    }
}
