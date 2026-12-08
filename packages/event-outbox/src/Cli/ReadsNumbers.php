<?php

declare(strict_types=1);

/**
 * Reads a whole-number option, refusing anything else with a message.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Cli;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

trait ReadsNumbers
{
    /**
     * The option as a whole number of at least the floor, or null — having said why — when it is not one.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @param string $name
     * @param int $floor
     *
     * @return int|null
     */
    private function number(InputInterface $input, OutputInterface $output, string $name, int $floor = 1): int|null
    {
        $given = $input->getOption($name);
        $text = is_string($given) ? trim($given) : '';

        if (preg_match('/^\d+$/D', $text) !== 1 || (int) $text < $floor) {
            $this->error($output, sprintf('Option "--%s" needs a whole number of at least %d, not "%s".', $name, $floor, $text));

            return null;
        }

        return (int) $text;
    }
}
