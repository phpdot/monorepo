<?php

declare(strict_types=1);

/**
 * SessionScope contract: empty until set, then hands back the one session it was given.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Session\Tests\Unit;

use PHPdot\Container\Attribute\Scoped;
use PHPdot\Session\Exception\SessionException;
use PHPdot\Session\Handler\ArrayHandler;
use PHPdot\Session\Session;
use PHPdot\Session\SessionConfig;
use PHPdot\Session\SessionManager;
use PHPdot\Session\SessionScope;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

final class SessionScopeTest extends TestCase
{
    #[Test]
    public function sessionThrowsWhileTheScopeIsEmpty(): void
    {
        $scope = new SessionScope();

        $this->expectException(SessionException::class);
        $this->expectExceptionMessage(
            'No session in scope: SessionBridgeMiddleware must run after SessionMiddleware.',
        );

        $scope->session();
    }

    #[Test]
    public function theEmptyScopeFailureIsARuntimeException(): void
    {
        $scope = new SessionScope();

        $this->expectException(RuntimeException::class);

        $scope->session();
    }

    #[Test]
    public function currentIsNullWhileTheScopeIsEmpty(): void
    {
        self::assertNull(new SessionScope()->current());
    }

    #[Test]
    public function sessionAndCurrentReturnTheSessionThatWasSet(): void
    {
        $scope = new SessionScope();
        $session = $this->session();

        $scope->set($session);

        self::assertSame($session, $scope->session());
        self::assertSame($session, $scope->current());
    }

    #[Test]
    public function aLaterSetReplacesTheSession(): void
    {
        $scope = new SessionScope();
        $replacement = $this->session();

        $scope->set($this->session());
        $scope->set($replacement);

        self::assertSame($replacement, $scope->session());
    }

    #[Test]
    public function twoScopesDoNotShareASession(): void
    {
        $filled = new SessionScope();
        $empty = new SessionScope();

        $filled->set($this->session());

        self::assertNull($empty->current());
    }

    #[Test]
    public function theClassIsDeclaredScoped(): void
    {
        $attributes = new ReflectionClass(SessionScope::class)->getAttributes(Scoped::class);

        self::assertCount(1, $attributes);
    }

    #[Test]
    public function aChildExecutionUnitInheritsTheScope(): void
    {
        $attributes = new ReflectionClass(SessionScope::class)->getAttributes(Scoped::class);

        self::assertTrue(($attributes[0] ?? null)?->newInstance()->inherit);
    }

    private function session(): Session
    {
        $manager = new SessionManager(new ArrayHandler(), new SessionConfig(secure: false, gcProbability: 0));

        return $manager->start(null);
    }
}
