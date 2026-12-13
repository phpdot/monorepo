<?php

declare(strict_types=1);

namespace PHPdot\Cdc\Tests\Unit;

use LogicException;
use PHPdot\Cdc\ChangeListeners;
use PHPdot\Cdc\Cli\DrainCommand;
use PHPdot\Cdc\Config\CdcConfig;
use PHPdot\Cdc\Drain;
use PHPdot\Cdc\Tests\Support\Services;
use PHPdot\Contracts\Cdc\ChangeSourceInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class DrainCommandTest extends TestCase
{
    #[Test]
    public function withNoFolderNamedItRefusesBeforeTakingAnyChange(): void
    {
        $source = new class implements ChangeSourceInterface {
            public function consume(callable $handler): void
            {
                throw new LogicException('a change was taken');
            }
        };
        $config = new CdcConfig();
        $drain = new Drain(new ChangeListeners($config), new Services(), self::createStub(TracerInterface::class));

        $tester = new CommandTester(new DrainCommand($source, $drain, $config));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('cdc.paths names no folder', $tester->getDisplay());
    }
}
