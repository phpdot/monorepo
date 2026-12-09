<?php

declare(strict_types=1);

namespace PHPdot\Iam\Tests\Unit\Identities;

use PHPdot\Iam\Authentication\DefaultIdentityReconstructor;
use PHPdot\Iam\Exception\InvalidSystemNameException;
use PHPdot\Iam\Exception\NoIdentityException;
use PHPdot\Iam\Identities\IdentityContext;
use PHPdot\Iam\Identities\Request\CliRequestDetails;
use PHPdot\Iam\Identities\Request\WebRequestDetails;
use PHPdot\Iam\Identities\Types\ClientIdentity;
use PHPdot\Iam\Identities\Types\CliIdentity;
use PHPdot\Iam\Identities\Types\GuestIdentity;
use PHPdot\Iam\Identities\Types\SystemIdentity;
use PHPdot\Iam\Identities\Types\UserIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class IdentityTest extends TestCase
{
    #[Test]
    public function userIdentityCarriesIdAndType(): void
    {
        $identity = new UserIdentity(42);

        self::assertSame(42, $identity->id());
        self::assertSame('user', $identity->type());
    }

    #[Test]
    public function guestIdentityHasNoId(): void
    {
        $identity = new GuestIdentity();

        self::assertNull($identity->id());
        self::assertSame('guest', $identity->type());
    }

    #[Test]
    public function cliIdentityIsFixed(): void
    {
        $identity = new CliIdentity();

        self::assertSame('cli', $identity->id());
        self::assertSame('cli', $identity->type());
    }

    #[Test]
    public function webRequestDetailsExposesChannelAndAttributes(): void
    {
        $request = new WebRequestDetails(ip: '127.0.0.1', userAgent: 'Test/1.0', country: 'JO');

        self::assertSame('web', $request->channel());
        self::assertSame('127.0.0.1', $request->ip());
        self::assertSame('JO', $request->country());
    }

    #[Test]
    public function cliRequestDetailsExposesCommand(): void
    {
        $request = new CliRequestDetails(command: 'migrate');

        self::assertSame('cli', $request->channel());
        self::assertSame('migrate', $request->command());
    }

    #[Test]
    public function identityContextHoldsCurrentIdentityAndRequest(): void
    {
        $context = new IdentityContext();

        self::assertNull($context->current());
        self::assertNull($context->request());

        $identity = new UserIdentity('abc');
        $request = new WebRequestDetails(ip: '10.0.0.1');

        $context->setCurrent($identity);
        $context->setRequest($request);

        self::assertSame($identity, $context->current());
        self::assertSame($request, $context->request());
    }

    #[Test]
    public function aSystemIdentityIsNamedAfterTheProcessItRuns(): void
    {
        $identity = new SystemIdentity('cdc:drain');

        self::assertSame('cdc:drain', $identity->id());
        self::assertSame('system', $identity->type());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function namesNoProcessMayCarry(): array
    {
        return [
            'empty' => [''],
            'a space' => ['cdc drain'],
            'upper case' => ['Drain'],
            'starts with a colon' => [':drain'],
            'ends with a colon' => ['drain:'],
            'a slash' => ['cdc/drain'],
        ];
    }

    #[Test]
    #[DataProvider('namesNoProcessMayCarry')]
    public function aSystemIdentityWithoutAProperNameIsRefused(string $name): void
    {
        $this->expectException(InvalidSystemNameException::class);

        new SystemIdentity($name);
    }

    #[Test]
    public function aClientIdentityIsTheHolderOfAnApiKey(): void
    {
        $identity = new ClientIdentity('key-7');

        self::assertSame('key-7', $identity->id());
        self::assertSame('client', $identity->type());
    }

    #[Test]
    public function askingWhoIsRunningBeforeAnyoneWasSetIsABug(): void
    {
        $context = new IdentityContext();

        $this->expectException(NoIdentityException::class);
        $this->expectExceptionMessage('No identity is set: every entry point sets one before any application code runs.');

        $context->identity();
    }

    #[Test]
    public function theIdentityThatWasSetIsTheOneAnswered(): void
    {
        $context = new IdentityContext();
        $context->setCurrent($system = new SystemIdentity('scheduler'));

        self::assertSame($system, $context->identity());
    }

    #[Test]
    public function aGuestIsNeverAuthenticatedAndEveryoneElseIs(): void
    {
        $context = new IdentityContext();

        $context->setCurrent(new GuestIdentity());
        self::assertFalse($context->authenticated());

        foreach ([new UserIdentity('abc'), new ClientIdentity('key-7'), new SystemIdentity('scheduler'), new CliIdentity()] as $identity) {
            $context->setCurrent($identity);
            self::assertTrue($context->authenticated(), $identity->type());
        }
    }

    #[Test]
    public function whetherNobodyIsAuthenticatedCannotBeAskedBeforeAnIdentityIsSet(): void
    {
        $this->expectException(NoIdentityException::class);

        new IdentityContext()->authenticated();
    }

    #[Test]
    public function aStoredSessionNeverBecomesAProcessOrAnApiClient(): void
    {
        $reconstructor = new DefaultIdentityReconstructor();

        self::assertNull($reconstructor->reconstruct('cdc:drain', 'system'));
        self::assertNull($reconstructor->reconstruct('key-7', 'client'));
    }
}
