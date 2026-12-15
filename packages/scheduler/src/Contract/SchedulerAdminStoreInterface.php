<?php

declare(strict_types=1);

/**
 * The store the commands that change what runs are given: on its own
 * connection, so the worker's connection can run schedules without being
 * able to write them.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Scheduler\Contract;

interface SchedulerAdminStoreInterface extends SchedulerStoreInterface {}
