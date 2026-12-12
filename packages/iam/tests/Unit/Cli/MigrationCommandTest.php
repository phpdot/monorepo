<?php

declare(strict_types=1);

/**
 * iam:migration writes iam's migration into the project once, with the table names the configuration
 * gives, and never touches a database.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\Cli;

use PHPdot\Database\Migration\MigrationFiles;
use PHPdot\Database\Migration\MigrationWriter;
use PHPdot\Iam\Cli\MigrationCommand;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Storage\IamMigration;
use PHPdot\Iam\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class MigrationCommandTest extends TestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        $this->project = new TemporaryProject();
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    #[Test]
    public function itWritesTheMigrationOnceAndASecondRunWritesNothing(): void
    {
        $config = new IamConfig();

        [$code, $said] = $this->command($config);
        $files = new MigrationFiles()->under($this->project->get('database') . '/migrations');
        $file = (string) reset($files);

        self::assertSame(0, $code);
        self::assertStringContainsString('Written: ' . $file, $said);
        self::assertStringEndsWith('_' . IamMigration::NAME . '.php', $file);
        self::assertSame(IamMigration::source($config), file_get_contents($file));

        [$code, $said] = $this->command($config);

        self::assertSame(0, $code);
        self::assertStringContainsString('Already there: ' . $file, $said);
        self::assertCount(1, new MigrationFiles()->under($this->project->get('database') . '/migrations'));
    }

    #[Test]
    public function theTablesAreNamedByTheConfigurationAndNoSentenceIsKeptForADevice(): void
    {
        $plain = IamMigration::source(new IamConfig());
        $schemed = IamMigration::source(new IamConfig(tablePrefix: 'auth.iam_'));

        self::assertStringContainsString("\$schema->create('iam_sessions'", $plain);
        self::assertStringContainsString("'iam_sessions_token_unique'", $plain);
        self::assertStringContainsString("\$schema->create('auth.iam_sessions'", $schemed);
        self::assertStringContainsString("'iam_sessions_token_unique'", $schemed, 'an index is named without the schema');
        self::assertStringContainsString("\$schema->dropIfExists('auth.iam_signin_links')", $schemed);
        $schemaOnly = IamMigration::source(new IamConfig(tablePrefix: 'auth.'));

        self::assertStringContainsString("\$schema->create('auth.sessions'", $schemaOnly, 'a schema alone gives plain table names in it');
        self::assertStringContainsString("'sessions_token_unique'", $schemaOnly);
        self::assertStringContainsString("\$schema->dropIfExists('auth.signin_links')", $schemaOnly);
        self::assertStringNotContainsString('device_label', $plain);
        self::assertDoesNotMatchRegularExpression('/\{[a-z_]+(:bare)?\}/', $plain, 'every name is filled in');
        self::assertDoesNotMatchRegularExpression('~^\s*//|^\s*#|/\*(?!\*)~m', $plain, 'comments are /** */ blocks only');
    }

    /**
     * @return array{int, string}
     */
    private function command(IamConfig $config): array
    {
        $app = new Application('iam test', '0.1.0');
        $app->setAutoExit(false);
        $app->addCommands([new MigrationCommand(new MigrationWriter($this->project), $config)]);
        $output = new BufferedOutput();

        return [$app->run(new StringInput('iam:migration'), $output), $output->fetch()];
    }
}
