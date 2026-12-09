<?php

declare(strict_types=1);

/**
 * An envelope sealed from who is running and the trace they run in, and the actor read back from it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\Identities;

use PHPdot\Container\Context\ArrayContextProvider;
use PHPdot\Contracts\Event\EnvelopeFactoryInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Security\ActorRunnerInterface;
use PHPdot\Iam\Exception\NoIdentityException;
use PHPdot\Iam\Exception\UnknownActorException;
use PHPdot\Iam\Identities\Actor;
use PHPdot\Iam\Identities\ActorRunner;
use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;
use PHPdot\Iam\Identities\CurrentEnvelopes;
use PHPdot\Iam\Identities\IdentityContext;
use PHPdot\Iam\Identities\Types\ClientIdentity;
use PHPdot\Iam\Identities\Types\CliIdentity;
use PHPdot\Iam\Identities\Types\GuestIdentity;
use PHPdot\Iam\Identities\Types\UserIdentity;
use PHPdot\Iam\Tests\Support\ArrayContainer;
use PHPdot\Iam\Tests\Support\FrozenClock;
use PHPdot\Logs\CoreTracer;
use PHPdot\Logs\NullWriter;
use PHPdot\Logs\ScopeManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EnvelopesTest extends TestCase
{
    #[Test]
    public function anEnvelopeCarriesWhoIsRunningWhenAndTheTrace(): void
    {
        $tracer = new CoreTracer(new ScopeManager(new ArrayContextProvider()), new NullWriter());
        $envelopes = $this->envelopes(new UserIdentity(42), new ArrayContainer([TracerInterface::class => $tracer]));

        self::assertInstanceOf(EnvelopeFactoryInterface::class, $envelopes);

        $envelope = $envelopes->seal();

        self::assertSame('user:42', $envelope->actor_id);
        self::assertSame('2026-12-09T10:00:00+00:00', $envelope->occurred_at);
        self::assertSame($tracer->context()->toTraceparent(), $envelope->traceparent);
        self::assertNull($envelope->workspace_id);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $envelope->event_id);
        self::assertNotSame($envelope->event_id, $envelopes->seal()->event_id);
    }

    #[Test]
    public function withoutATracerTheEnvelopeBelongsToNoTrace(): void
    {
        self::assertSame('', $this->envelopes(new UserIdentity(42), null)->seal()->traceparent);
        self::assertSame('', $this->envelopes(new UserIdentity(42), new ArrayContainer([]))->seal()->traceparent);
    }

    #[Test]
    public function anEnvelopeSealedBeforeAnyIdentityWasSetIsABug(): void
    {
        $this->expectException(NoIdentityException::class);

        $this->envelopes(null, null)->seal();
    }

    /**
     * @return array<string, array{IdentityInterface, string}>
     */
    public static function actors(): array
    {
        return [
            'a person' => [new UserIdentity(42), 'user:42'],
            'a person with a text id' => [new UserIdentity('0198-a:b'), 'user:0198-a:b'],
            'an API client' => [new ClientIdentity('key-7'), 'client:key-7'],
            'the console' => [new CliIdentity(), 'cli:cli'],
            'the guest' => [new GuestIdentity(), 'guest'],
        ];
    }

    #[Test]
    #[DataProvider('actors')]
    public function anActorIsWrittenAsItsKindAndIdAndReadBackTheSame(IdentityInterface $identity, string $key): void
    {
        self::assertSame($key, Actor::key($identity));

        $back = Actor::identity($key);

        self::assertNotNull($back);
        self::assertSame($identity::class, $back::class);
        self::assertSame($key, Actor::key($back));
    }

    #[Test]
    public function whatIsNotAnActorReadsAsNobody(): void
    {
        foreach (['', 'user', 'user:', 'client:', 'alien:9', 'guest:7', ':42'] as $garbage) {
            self::assertNull(Actor::identity($garbage), $garbage);
        }
    }

    #[Test]
    public function workRunsAsTheActorNamedAndAfterwardsAsWhoeverRanBefore(): void
    {
        $context = new IdentityContext();
        $context->setCurrent($console = new CliIdentity());
        $runner = new ActorRunner($context);

        self::assertInstanceOf(ActorRunnerInterface::class, $runner);

        $during = $runner->runAs('user:42', static fn(): string => Actor::key($context->identity()));

        self::assertSame('user:42', $during);
        self::assertSame($console, $context->identity());
    }

    #[Test]
    public function whoeverRanBeforeIsBackEvenWhenTheWorkThrows(): void
    {
        $context = new IdentityContext();
        $context->setCurrent($console = new CliIdentity());

        try {
            new ActorRunner($context)->runAs('client:key-7', static fn(): never => throw new RuntimeException('it broke'));
            self::fail('the failure was swallowed');
        } catch (RuntimeException $failure) {
            self::assertSame('it broke', $failure->getMessage());
        }

        self::assertSame($console, $context->identity());
    }

    #[Test]
    public function workIsNotRunForAnActorThatNamesNobody(): void
    {
        $context = new IdentityContext();
        $context->setCurrent(new CliIdentity());
        $ran = false;

        try {
            new ActorRunner($context)->runAs('alien:9', static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('the work ran as nobody');
        } catch (UnknownActorException $unknown) {
            self::assertStringContainsString('Actor [alien:9] names nobody', $unknown->getMessage());
        }

        self::assertFalse($ran);
    }

    private function envelopes(IdentityInterface|null $identity, ArrayContainer|null $container): CurrentEnvelopes
    {
        $context = new IdentityContext();
        $context->setCurrent($identity);

        return new CurrentEnvelopes($context, new FrozenClock(1796810400), $container);
    }
}
