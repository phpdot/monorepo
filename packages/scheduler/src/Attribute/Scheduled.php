<?php

declare(strict_types=1);

/**
 * Marks a console command as schedulable. It opts the command into the
 * scheduler's catalog under an explicit name, and may carry a default timing:
 * scheduler:sync makes the schedule from it when none is stored, and never
 * changes one that is, so when it runs stays the user's decision.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Scheduler\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Scheduled
{
    /**
     * @param string $name The catalog and schedule id this command is offered under
     * @param string|null $description Note override, null for the command's own
     * @param string|null $pattern The default timing, a cron expression ('17 3 * * *', '@daily'); null for none
     * @param string|null $args What the default schedule passes after the command's name ('--days=30')
     */
    public function __construct(
        public string $name,
        public string|null $description = null,
        public string|null $pattern = null,
        public string|null $args = null,
    ) {}
}
