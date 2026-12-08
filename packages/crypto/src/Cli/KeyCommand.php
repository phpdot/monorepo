<?php

declare(strict_types=1);

/**
 * Prints a new key. It changes nothing: the key is put in the configuration by hand.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Crypto\Cli;

use PHPdot\Console\Command;
use PHPdot\Crypto\Key;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'crypto:key',
    description: 'Print a new key for crypto.key.',
)]
final class KeyCommand extends Command
{
    protected bool $coroutine = false;

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(Key::generate());

        return self::SUCCESS;
    }
}
