<?php

declare(strict_types=1);

/**
 * The breach lookup's source, by config/password.php's breachUrl: empty, nothing leaves the server; set, ranges are
 * asked of that service through a client of its own whose every call ends within two seconds, so a slow service never
 * holds a sign-up.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password;

use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\HttpClient\HttpClient;
use PHPdot\HttpClient\HttpClientConfig;
use PHPdot\Password\Breach\HttpRangeSource;
use PHPdot\Password\Breach\NoRangeSource;
use PHPdot\Password\Config\PasswordConfig;
use PHPdot\Password\Contract\RangeSourceInterface;
use PHPdot\Password\Exception\PasswordException;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

#[Definitions]
final class PasswordDefinitions implements DefinitionsProviderInterface
{
    /**
     * The longest a breach lookup may take, connecting and answering.
     */
    public const float BREACH_SECONDS = 2.0;

    /**
     * @throws PasswordException When breachUrl is set and phpdot/http-client is not installed
     */
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $password = $config->dto('password', PasswordConfig::class);

        if ($password->breachUrl === '') {
            return [RangeSourceInterface::class => singleton(static fn(): RangeSourceInterface => new NoRangeSource())];
        }

        if (!class_exists(HttpClient::class)) {
            throw new PasswordException('config/password.php names a breachUrl, which is asked through phpdot/http-client; install it or leave breachUrl empty.');
        }

        return [
            RangeSourceInterface::class => singleton(static function (ContainerInterface $c) use ($password): RangeSourceInterface {
                $requests = $c->get(RequestFactoryInterface::class);
                $responses = $c->get(ResponseFactoryInterface::class);
                $streams = $c->get(StreamFactoryInterface::class);

                if (!$requests instanceof RequestFactoryInterface || !$responses instanceof ResponseFactoryInterface || !$streams instanceof StreamFactoryInterface) {
                    throw new PasswordException('The container did not yield the PSR-17 factories the breach lookup asks with.');
                }

                $seconds = self::BREACH_SECONDS;

                return new HttpRangeSource(new HttpClient(new HttpClientConfig($seconds, $seconds, $seconds), $responses, $streams), $requests, $password);
            }),
        ];
    }
}
