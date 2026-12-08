<?php

declare(strict_types=1);

/**
 * Creates iam's own tables.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Cli;

use PHPdot\Console\Command;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Storage\IamSchema;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'iam:install',
    description: 'Create the tables iam keeps its own records in.',
)]
final class InstallCommand extends Command
{
    public function __construct(
        private readonly DatabaseConnection $connection,
        private readonly IamConfig $config,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        new IamSchema($this->connection, $this->config)->install();
        $this->success($output, 'iam tables installed.');

        return self::SUCCESS;
    }
}
