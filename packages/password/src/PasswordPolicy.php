<?php

declare(strict_types=1);

/**
 * Says what is wrong with a password, or nothing. The rules run cheapest first and stop at the
 * first problem; the breach lookup, the only one that leaves the server, runs last and only
 * for a password that passed every other rule.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password;

use PHPdot\Container\Attribute\Singleton;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Password\Config\PasswordConfig;
use PHPdot\Password\Contract\BreachLookupInterface;
use PHPdot\Password\Exception\PasswordException;
use PHPdot\Password\Policy\CommonPasswords;
use PHPdot\Password\Policy\PersonalWords;
use PHPdot\Password\Policy\WeakPattern;
use Psr\Container\ContainerInterface;
use SensitiveParameter;

#[Singleton]
final readonly class PasswordPolicy
{
    /**
     * @param PasswordConfig $config
     * @param BreachLookupInterface $breaches
     * @param ContainerInterface|null $container Asked for a tracer, to say when the lookup could not answer
     */
    public function __construct(
        private PasswordConfig $config,
        private BreachLookupInterface $breaches,
        private ContainerInterface|null $container,
    ) {}

    /**
     * The first problem with the password, or null when it is accepted.
     *
     * @param string $password
     * @param list<string> $about What is known about the person: email, name, username. Leave out what the person never chose, such as a generated username
     *
     * @throws PasswordException When the list of common passwords cannot be read
     */
    public function check(#[SensitiveParameter] string $password, array $about = []): PasswordProblem|null
    {
        if (mb_strlen($password) < $this->config->minLength) {
            return PasswordProblem::TOO_SHORT;
        }

        if (strlen($password) > $this->config->maxBytes) {
            return PasswordProblem::TOO_LONG;
        }

        if (WeakPattern::matches($password)) {
            return PasswordProblem::WEAK;
        }

        if (CommonPasswords::has($password, $this->config->minLength)) {
            return PasswordProblem::COMMON;
        }

        if (PersonalWords::in($password, PersonalWords::of($this->config->siteWords, $about))) {
            return PasswordProblem::PERSONAL;
        }

        $breached = $this->breaches->breached($password);

        if ($breached === null) {
            $this->tracer()?->channel('security')->notice('password.breach_lookup_unanswered');
        }

        return $breached === true ? PasswordProblem::BREACHED : null;
    }

    private function tracer(): TracerInterface|null
    {
        if ($this->container === null || !$this->container->has(TracerInterface::class)) {
            return null;
        }

        $tracer = $this->container->get(TracerInterface::class);

        return $tracer instanceof TracerInterface ? $tracer : null;
    }
}
