<?php

declare(strict_types=1);

/**
 * Creates the connections table.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Cli;

use PHPdot\Console\Command;
use PHPdot\Database\DatabaseConnection;
use PHPdot\OAuth2\Client\Config\OAuth2ClientConfig;
use PHPdot\OAuth2\Client\Store\ConnectionSchema;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'oauth:install',
    description: 'Create the table that keeps the connections to providers.',
)]
final class InstallCommand extends Command
{
    public function __construct(
        private readonly DatabaseConnection $connection,
        private readonly OAuth2ClientConfig $config,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        new ConnectionSchema($this->connection, $this->config)->install();
        $this->success($output, 'Connections table installed.');

        return self::SUCCESS;
    }
}
