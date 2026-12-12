<?php

declare(strict_types=1);

namespace PHPdot\Iam\Tests\Unit\Authentication;

use PHPdot\Container\ContainerBuilder;

use function PHPdot\Container\scoped;
use function PHPdot\Container\singleton;

use PHPdot\Contracts\Session\SessionInterface;
use PHPdot\Iam\Authentication\Contract\IdentityReconstructorInterface;
use PHPdot\Iam\Authentication\Contract\IdentityRevalidatorInterface;
use PHPdot\Iam\Authentication\Contract\PendingAuthStoreInterface;
use PHPdot\Iam\Authentication\SessionAuthenticator;
use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;
use PHPdot\Iam\Identities\Types\UserIdentity;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The authenticator as a container builds it: the bound revalidator is asked, never the trusting default.
 */
final class ContainerRevalidatorTest extends TestCase
{
    #[Test]
    public function theBoundRevalidatorIsAsked(): void
    {
        $refusing = new class implements IdentityRevalidatorInterface {
            public function revalidate(IdentityInterface $identity): bool
            {
                return false;
            }
        };

        foreach ([singleton(), scoped()] as $way) {
            $authenticator = $this->authenticator($way, [
                IdentityRevalidatorInterface::class => singleton(static fn(): IdentityRevalidatorInterface => $refusing),
            ]);

            self::assertNull($authenticator->current(), 'the bound revalidator refuses everyone');
        }
    }

    #[Test]
    public function withoutOneBoundTheDefaultTrustsTheSession(): void
    {
        self::assertNotNull($this->authenticator(scoped(), [])->current());
    }

    #[Test]
    public function aRevalidatorThatCannotBeBuiltStopsTheSignInCheck(): void
    {
        $this->expectExceptionMessage('no registry');

        $this->authenticator(scoped(), [
            IdentityRevalidatorInterface::class => scoped(static fn(): IdentityRevalidatorInterface => throw new RuntimeException('no registry')),
        ]);
    }

    /**
     * @param array<string, mixed> $definitions
     */
    private function authenticator(mixed $way, array $definitions): SessionAuthenticator
    {
        $session = new ArraySession();
        $session->set('_auth.id', 'alice');
        $session->set('_auth.type', 'user');
        $reconstructor = self::createStub(IdentityReconstructorInterface::class);
        $reconstructor->method('reconstruct')->willReturn(new UserIdentity('alice'));
        $pending = self::createStub(PendingAuthStoreInterface::class);

        $authenticator = new ContainerBuilder()
            ->addDefinitions([
                SessionInterface::class => singleton(static fn(): SessionInterface => $session),
                IdentityReconstructorInterface::class => singleton(static fn(): IdentityReconstructorInterface => $reconstructor),
                PendingAuthStoreInterface::class => singleton(static fn(): PendingAuthStoreInterface => $pending),
                SessionAuthenticator::class => $way,
                ...$definitions,
            ])
            ->build()
            ->get(SessionAuthenticator::class);
        self::assertInstanceOf(SessionAuthenticator::class, $authenticator);

        return $authenticator;
    }
}
