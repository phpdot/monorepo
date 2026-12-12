<?php

declare(strict_types=1);

/**
 * The package's di.php: the session contract is the request's session.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Session\Tests\Unit;

use PHPdot\Container\ContainerBuilder;

use function PHPdot\Container\scoped;

use PHPdot\Container\ScopedContainer;
use PHPdot\Contracts\Session\SessionInterface;
use PHPdot\Session\Exception\SessionException;
use PHPdot\Session\SessionScope;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DefinitionsTest extends TestCase
{
    #[Test]
    public function theContractIsTheRequestsSession(): void
    {
        $container = $this->container();
        $session = self::createStub(SessionInterface::class);
        $scope = $container->get(SessionScope::class);
        self::assertInstanceOf(SessionScope::class, $scope);

        $scope->set($session);

        self::assertSame($session, $container->get(SessionInterface::class));
    }

    #[Test]
    public function withoutASessionItThrows(): void
    {
        $this->expectException(SessionException::class);

        $this->container()->get(SessionInterface::class);
    }

    private function container(): ScopedContainer
    {
        return new ContainerBuilder()
            ->addDefinitions([SessionScope::class => scoped()])
            ->addDefinitionsFromFile(dirname(__DIR__, 2) . '/di.php')
            ->build();
    }
}
