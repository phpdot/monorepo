<?php

declare(strict_types=1);

namespace PHPdot\Bun\Tests\Unit\Command;

use PHPdot\Bun\Command\TestCommand;
use PHPdot\Bun\Process\ProcessResult;
use PHPdot\Bun\Resources\AssetPipeline;
use PHPdot\Bun\Tests\Support\FakeProcessRunner;
use PHPdot\Bun\Tests\Support\TestBun;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * bun:test runs bun test from the caller's directory, through the same home tsconfig the asset build uses.
 */
final class TestCommandTest extends TestCase
{
    private null|TestBun $fake = null;

    protected function tearDown(): void
    {
        $this->fake?->cleanup();
    }

    public function testItRunsBunTestThroughTheBuildsTsconfigFromTheCallersDirectory(): void
    {
        $fake = $this->fake = new TestBun();
        $pipeline = new AssetPipeline($fake->bun, $fake->config);

        $tester = new CommandTester(new TestCommand($fake->bun, $pipeline));
        $tester->execute(['args' => ['resources/plugins', '--filter', 'sort']]);

        $tester->assertCommandIsSuccessful();
        self::assertSame(
            ['test', '--tsconfig-override=' . $pipeline->tsconfig(), 'resources/plugins', '--filter', 'sort'],
            $fake->lastArgs(),
        );
        self::assertSame($fake->home . '/tsconfig.json', $pipeline->tsconfig());
        self::assertSame(getcwd(), $fake->runner->passthroughCalls[0]['cwd']);
    }

    public function testOnAFreshProjectItWritesTheTsconfigTheBuildWould(): void
    {
        $fake = $this->fake = new TestBun();
        $tsconfig = $fake->home . '/tsconfig.json';
        self::assertFileDoesNotExist($tsconfig);

        new CommandTester(new TestCommand($fake->bun, new AssetPipeline($fake->bun, $fake->config)))->execute([]);

        self::assertFileExists($tsconfig);
        $written = json_decode((string) file_get_contents($tsconfig), true);
        self::assertIsArray($written);
        self::assertIsArray($written['compilerOptions']);
        self::assertSame(['*' => ['./node_modules/*'], '@build/*' => ['./build/*']], $written['compilerOptions']['paths']);
        self::assertSame(['test', '--tsconfig-override=' . $tsconfig], $fake->lastArgs());
    }

    public function testAFailingRunGivesBunTestsExitCode(): void
    {
        $fake = $this->fake = new TestBun(new FakeProcessRunner(default: new ProcessResult(0, "1.4.0\n", ''), passthroughExit: 1));

        $tester = new CommandTester(new TestCommand($fake->bun, new AssetPipeline($fake->bun, $fake->config)));

        self::assertSame(1, $tester->execute(['args' => ['resources/plugins']]));
    }
}
