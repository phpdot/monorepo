<?php

declare(strict_types=1);

/**
 * What a username may look like, which ones nobody may take, and the random one every new account is born with.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Identities;

use PHPdot\Container\Attribute\Singleton;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Identities\Contract\ReservedUsernamesInterface;
use Psr\Container\ContainerInterface;

#[Singleton]
final readonly class Usernames
{
    private const string ALPHABET = 'abcdefghijkmnpqrstuvwxyz23456789';

    /**
     * @param IamConfig $config
     * @param ContainerInterface|null $container Asked for a ReservedUsernamesInterface, when the application keeps more reserved names
     */
    public function __construct(
        private IamConfig $config,
        private ContainerInterface|null $container,
    ) {}

    /**
     * Whether the name has the shape of a username: lower-case letters, digits and hyphens,
     * of an allowed length, starting and ending with a letter or a digit.
     */
    public function shaped(string $name): bool
    {
        $middle = '{' . ($this->config->usernameShortest - 2) . ',' . ($this->config->usernameLongest - 2) . '}';

        return preg_match('/^[a-z0-9](?:[a-z0-9-]' . $middle . '[a-z0-9])$/D', $name) === 1;
    }

    /**
     * Whether nobody may choose the name: it looks like a generated one, it is a reserved word
     * (hyphens aside), or the application's own list holds it.
     */
    public function reserved(string $name): bool
    {
        if ($this->generated($name)) {
            return true;
        }

        $bare = str_replace('-', '', $name);

        foreach ($this->config->reservedUsernames as $word) {
            if (str_replace('-', '', $word) === $bare) {
                return true;
            }
        }

        $more = $this->container?->has(ReservedUsernamesInterface::class) === true ? $this->container->get(ReservedUsernamesInterface::class) : null;

        return $more instanceof ReservedUsernamesInterface && $more->reserved($name);
    }

    /**
     * Whether the name is one an account was born with rather than one a person chose.
     */
    public function generated(string $name): bool
    {
        return str_starts_with($name, $this->config->usernamePrefix);
    }

    /**
     * A random username: the prefix and characters nobody misreads (no l, 1, 0, o).
     */
    public function random(): string
    {
        $name = $this->config->usernamePrefix;

        for ($place = 0; $place < $this->config->usernameRandomLength; $place++) {
            $name .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $name;
    }
}
