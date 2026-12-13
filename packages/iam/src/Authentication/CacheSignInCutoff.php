<?php

declare(strict_types=1);

/**
 * The cut-off kept in a PSR-16 cache. A mark lives for `cutoffSeconds`, which must be longer
 * than any sign-in may wait; a mark that cannot be read voids everything, never nothing.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authentication;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Iam\Authentication\Contract\SignInCutoffInterface;
use PHPdot\Iam\Config\IamConfig;
use Psr\Clock\ClockInterface;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Clock\NativeClock;

#[Singleton]
#[Binds(SignInCutoffInterface::class)]
final readonly class CacheSignInCutoff implements SignInCutoffInterface
{
    public function __construct(
        private CacheInterface $cache,
        private IamConfig $config,
        private ClockInterface $clock = new NativeClock(),
    ) {}

    public function mark(string $identityId, string $identityType): void
    {
        $this->cache->set(self::key($identityId, $identityType), $this->clock->now()->format('U.u'), $this->config->cutoffSeconds);
    }

    public function before(string $identityId, string $identityType, float $began): bool
    {
        $marked = $this->cache->get(self::key($identityId, $identityType));

        if ($marked === null) {
            return false;
        }

        return !is_string($marked) || !is_numeric($marked) || $began <= (float) $marked;
    }

    private static function key(string $identityId, string $identityType): string
    {
        return 'iam.signin.cutoff.' . hash('sha256', $identityType . "\0" . $identityId);
    }
}
