<?php

declare(strict_types=1);

/**
 * Looks a password up by k-anonymity: only the first five characters of its SHA-1 leave the
 * server, and the match is made here against the rows that come back.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Breach;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Password\Contract\BreachLookupInterface;
use PHPdot\Password\Contract\RangeSourceInterface;
use SensitiveParameter;

#[Singleton]
#[Binds(BreachLookupInterface::class)]
final readonly class RangeBreachLookup implements BreachLookupInterface
{
    public function __construct(
        private RangeSourceInterface $source,
    ) {}

    public function breached(#[SensitiveParameter] string $password): bool|null
    {
        $hash = strtoupper(sha1($password));
        $range = $this->source->range(substr($hash, 0, 5));

        return $range === null ? null : self::listed($range, substr($hash, 5));
    }

    /**
     * Whether the suffix is among the rows with a count above zero. A row with a count of zero
     * is padding the service adds so the size of an answer says nothing.
     */
    public static function listed(string $range, string $suffix): bool
    {
        foreach (explode("\n", $range) as $line) {
            [$listed, $count] = [...explode(':', trim($line), 2), '0'];

            if (strcasecmp($listed, $suffix) === 0) {
                return (int) $count > 0;
            }
        }

        return false;
    }
}
