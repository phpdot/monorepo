<?php

declare(strict_types=1);

/**
 * translatable:migration writes the migration into the project once, starting with the language asked for, else
 * config/i18n.php's default, else English; a second run leaves the project's file as it is.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Translatable\Tests\Integration\Console;

use PHPdot\Config\Configuration;
use PHPdot\Database\Migration\MigrationWriter;
use PHPdot\Translatable\Cli\MigrationCommand;
use PHPdot\Translatable\Config\TranslatableConfig;
use PHPdot\Translatable\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class MigrationCommandTest extends TestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        $this->project = new TemporaryProject();
        mkdir($this->project->config(), 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    #[Test]
    public function theLanguageAskedForComesFirstThenI18nsDefaultThenEnglish(): void
    {
        self::assertStringContainsString("'code' => 'en'", $this->written([], null));

        $this->project->remove();
        $this->setUp();
        self::assertStringContainsString("'code' => 'ar'", $this->written([], 'ar'));

        $this->project->remove();
        $this->setUp();
        self::assertStringContainsString("'code' => 'fr'", $this->written(['--language' => 'fr'], 'ar'));
    }

    #[Test]
    public function aSecondRunLeavesTheProjectsFileAsItIs(): void
    {
        $first = $this->written([], null);
        $file = $this->files()[0];
        file_put_contents($file, $first . "\n/** edited by the project */\n");

        $tester = $this->tester(null);
        $tester->execute(['--language' => 'ar']);

        self::assertStringContainsString('Already there', $tester->getDisplay());
        self::assertCount(1, $this->files());
        self::assertStringEndsWith("/** edited by the project */\n", (string) file_get_contents($file));
    }

    /**
     * @param array<string, string> $input
     */
    private function written(array $input, string|null $i18nDefault): string
    {
        $tester = $this->tester($i18nDefault);
        $tester->execute($input);

        self::assertStringContainsString('Written:', $tester->getDisplay());

        return (string) file_get_contents($this->files()[0]);
    }

    private function tester(string|null $i18nDefault): CommandTester
    {
        if ($i18nDefault !== null) {
            file_put_contents($this->project->config() . '/i18n.php', "<?php return ['default' => '{$i18nDefault}'];");
        }

        return new CommandTester(new MigrationCommand(new MigrationWriter($this->project), new TranslatableConfig(), new Configuration($this->project->config())));
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        $files = glob($this->project->get('database') . '/migrations/*/*/*_stored_content_is_translated.php');

        return $files === false ? [] : $files;
    }
}
