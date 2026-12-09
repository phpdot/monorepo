<?php

declare(strict_types=1);

/**
 * A process nobody is behind: a daemon, a scheduled job, a queue worker. It is named after
 * what it runs, so a log line or an audit row says which one acted: `system:<name>`.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Identities\Types;

use PHPdot\Iam\Exception\InvalidSystemNameException;
use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;

final readonly class SystemIdentity implements IdentityInterface
{
    public const string TYPE = 'system';

    /**
     * @param string $name What the process runs, such as `cdc:drain`
     *
     * @throws InvalidSystemNameException When the name is not lower-case words joined by ".", "-", "_" or ":"
     */
    public function __construct(
        private string $name,
    ) {
        if (preg_match('/^[a-z0-9]+([._:-][a-z0-9]+)*$/D', $name) !== 1) {
            throw InvalidSystemNameException::for($name);
        }
    }

    public function id(): string
    {
        return $this->name;
    }

    public function type(): string
    {
        return self::TYPE;
    }
}
