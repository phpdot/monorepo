<?php

declare(strict_types=1);

/**
 * The default sign-in throttle. Every attempt is counted as it is asked, before anyone is
 * looked for: against the account from this address, and against the address alone. A guesser
 * closes an account only to their own address, so its owner still signs in from elsewhere.
 * An attempt that names no account is counted against the address alone.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authentication;

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Iam\Authentication\Contract\LoginThrottleInterface;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Identities\IdentityContext;
use PHPdot\Iam\Identities\Request\WebRequestDetails;
use PHPdot\RateLimit\ClientKey;
use PHPdot\RateLimit\RateLimiter;
use Psr\Container\ContainerInterface;

final readonly class SignInThrottle implements LoginThrottleInterface
{
    /**
     * @param RateLimiter $limiter
     * @param IdentityContext $context
     * @param IamConfig $config
     * @param ContainerInterface|null $container Asked for a tracer when one is bound
     */
    public function __construct(
        private RateLimiter $limiter,
        private IdentityContext $context,
        private IamConfig $config,
        private ContainerInterface|null $container,
    ) {}

    /**
     * Both counters always run, also when one is already over its mark. A request that brings
     * no client address is counted with every other such request, and reported: it means the
     * trusted proxies or the client-address header are not configured.
     */
    public function allows(string $key): bool
    {
        if ($this->client() === ClientKey::UNKNOWN) {
            $tracer = $this->container !== null && $this->container->has(TracerInterface::class) ? $this->container->get(TracerInterface::class) : null;

            if ($tracer instanceof TracerInterface) {
                $tracer->channel('security')->warning('signin.no_client_address');
            }
        }

        $pair = $key === self::NO_ACCOUNT || $this->limiter->spend($this->pair($key), $this->config->throttleAccountAttempts, $this->config->throttleSeconds);
        $address = $this->limiter->spend($this->address(), $this->config->throttleAddressAttempts, $this->config->throttleSeconds);

        return $pair && $address;
    }

    /**
     * Nothing more: the attempt was counted when it was asked.
     */
    public function registerFailure(string $key): void {}

    /**
     * A right answer forgives the account for this address and takes its own attempt off the
     * address; the address's earlier failures stay counted.
     */
    public function clear(string $key): void
    {
        if ($key !== self::NO_ACCOUNT) {
            $this->limiter->clear($this->pair($key));
        }

        $this->limiter->refund($this->address());
    }

    private function pair(string $key): string
    {
        return 'signin.pair:' . hash('sha256', mb_strtolower($key) . '|' . $this->client());
    }

    private function address(): string
    {
        return 'signin.address:' . hash('sha256', $this->client());
    }

    private function client(): string
    {
        $request = $this->context->request();

        return ClientKey::of($request instanceof WebRequestDetails ? $request->ip() : '');
    }
}
