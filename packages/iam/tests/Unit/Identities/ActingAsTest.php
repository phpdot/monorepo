<?php

declare(strict_types=1);

/**
 * Work run as an actor sees that actor and nobody else's, whatever else the worker is running.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\Identities;

use PHPdot\Container\ContainerBuilder;
use PHPdot\Container\Context\ArrayContextProvider;
use PHPdot\Contracts\Container\ContextProviderInterface;
use PHPdot\Event\Envelope\EnvelopeFactory;
use PHPdot\Iam\Identities\Actor;
use PHPdot\Iam\Identities\ActorRunner;
use PHPdot\Iam\Identities\CurrentActor;
use PHPdot\Iam\Identities\IdentityContext;
use PHPdot\Iam\Identities\Types\CliIdentity;
use PHPdot\Iam\Identities\Types\UserIdentity;
use PHPdot\Iam\Tests\Support\CoroutineContexts;
use PHPdot\Iam\Tests\Support\FrozenClock;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;

final class ActingAsTest extends TestCase
{
    #[Test]
    #[RequiresPhpExtension('swoole')]
    public function twoListenersOverlappingInOneWorkerEachSeeOnlyTheirOwnActor(): void
    {
        $context = $this->context(new CoroutineContexts());
        $context->setCurrent(new CliIdentity());
        $runner = new ActorRunner($context);
        $seen = [];

        Coroutine\run(static function () use ($runner, $context, &$seen): void {
            $listener = static function (string $actor, float $pause) use ($runner, $context, &$seen): void {
                $runner->runAs($actor, static function () use ($actor, $pause, $context, &$seen): void {
                    $seen[$actor][] = Actor::key($context->identity());
                    Coroutine::sleep($pause);
                    $seen[$actor][] = Actor::key($context->identity());
                    Coroutine::sleep($pause);
                    $seen[$actor][] = Actor::key($context->identity());
                });
                $seen[$actor][] = Actor::key($context->identity());
            };

            Coroutine::create($listener, 'user:1', 0.04);
            Coroutine::create($listener, 'user:2', 0.01);
        });

        self::assertSame(['user:1', 'user:1', 'user:1', 'cli:cli'], $seen['user:1']);
        self::assertSame(['user:2', 'user:2', 'user:2', 'cli:cli'], $seen['user:2']);
        self::assertSame('cli:cli', Actor::key($context->identity()));
    }

    #[Test]
    #[RequiresPhpExtension('swoole')]
    public function aCoroutineStartedByTheWorkRunsAsTheSameActor(): void
    {
        $context = $this->context(new CoroutineContexts());
        $context->setCurrent(new CliIdentity());
        $seen = [];

        Coroutine\run(static function () use ($context, &$seen): void {
            new ActorRunner($context)->runAs('user:1', static function () use ($context, &$seen): void {
                Coroutine::create(static function () use ($context, &$seen): void {
                    $seen[] = Actor::key($context->identity());
                    Coroutine::sleep(0.02);
                    $seen[] = Actor::key($context->identity());
                });
            });
            $seen[] = Actor::key($context->identity());
        });

        self::assertSame(['user:1', 'cli:cli', 'user:1'], $seen);
    }

    #[Test]
    public function whatWasBuiltBeforeTheWorkStillAnswersAsTheActorDuringIt(): void
    {
        $context = $this->context(new ArrayContextProvider());
        $context->setCurrent(new CliIdentity());
        $envelopes = new EnvelopeFactory(new FrozenClock(1796810400), new CurrentActor($context));

        $during = new ActorRunner($context)->runAs('user:42', static fn(): string|null => $envelopes->seal()->actor_id);

        self::assertSame('user:42', $during);
        self::assertSame('cli:cli', $envelopes->seal()->actor_id);
    }

    #[Test]
    public function workRunAsAnActorInsideWorkRunAsAnotherPutsTheOuterActorBack(): void
    {
        $context = $this->context(new ArrayContextProvider());
        $context->setCurrent(new CliIdentity());
        $runner = new ActorRunner($context);

        $seen = $runner->runAs('user:1', static function () use ($runner, $context): array {
            $inner = $runner->runAs('user:2', static fn(): string => Actor::key($context->identity()));

            return [$inner, Actor::key($context->identity()), $context->authenticated()];
        });

        self::assertSame(['user:2', 'user:1', true], $seen);
    }

    #[Test]
    public function aContextBuiltByTheContainerKeepsTheActorInTheContainersOwnContext(): void
    {
        $contexts = new ArrayContextProvider();
        $container = new ContainerBuilder()->withContextProvider($contexts)->scanAttributesIn(dirname(__DIR__, 3) . '/src/Identities')->build();

        $context = $container->get(IdentityContext::class);
        self::assertInstanceOf(IdentityContext::class, $context);
        $context->setCurrent(new CliIdentity());

        $held = $context->actAs(new UserIdentity(42), static fn(): object|null => $contexts->getContext()->get(IdentityContext::ACTING));

        self::assertInstanceOf(UserIdentity::class, $held);
        self::assertFalse($contexts->getContext()->has(IdentityContext::ACTING));
    }

    private function context(ContextProviderInterface $contexts): IdentityContext
    {
        return new IdentityContext($contexts);
    }
}
