<?php

declare(strict_types=1);

/**
 * An object put in the session is kept as data, without its secrets, the same under every serializer.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Session\Tests\Unit;

use ArrayObject;
use DateTimeImmutable;
use DateTimeZone;
use PHPdot\Contracts\Session\SerializerInterface;
use PHPdot\Session\Exception\SessionException;
use PHPdot\Session\Handler\ArrayHandler;
use PHPdot\Session\Serializer\JsonSerializer;
use PHPdot\Session\Serializer\PhpSerializer;
use PHPdot\Session\Session;
use PHPdot\Session\SessionConfig;
use PHPdot\Session\SessionId;
use PHPdot\Session\SessionManager;
use PHPdot\Session\Tests\Stubs\CredentialsForMe;
use PHPdot\Session\Tests\Stubs\Holder;
use PHPdot\Session\Tests\Stubs\Refusal;
use PHPdot\Session\Tests\Stubs\RefusedSignIn;
use PHPdot\Session\Tests\Stubs\Tone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

final class ObjectsAsDataTest extends TestCase
{
    private const array KEPT = [
        'input' => [
            'email' => 'ada@example.test',
            'remember' => true,
            'tone' => 'error',
            'refusals' => [['code' => 'password_wrong', 'context' => 'password']],
        ],
        'errors' => [['code' => 'password_wrong', 'context' => 'password']],
    ];

    #[Test]
    public function aFlashedObjectIsItsPublicPropertiesWithoutItsSecrets(): void
    {
        $session = self::session();

        $session->flash('refused', self::refused());

        self::assertSame(self::KEPT, $session->getFlash('refused'));
        self::assertStringNotContainsString('hunter2', (string) json_encode($session->toArray()));
    }

    #[Test]
    public function setKeepsObjectsAsDataToo(): void
    {
        $session = self::session();

        $session->set('tone', Tone::ERROR);
        $session->set('plain', ['a' => 1, 'b' => [true, null, 'x']]);

        self::assertSame(['error', ['a' => 1, 'b' => [true, null, 'x']]], [$session->get('tone'), $session->get('plain')]);
    }

    #[Test]
    public function aSecretMarkedByTheConstructorOfAParentClassIsDroppedToo(): void
    {
        $session = self::session();
        $session->set('me', new CredentialsForMe('ada@example.test', 'hunter2', true));

        self::assertSame(['mine' => true, 'email' => 'ada@example.test'], $session->get('me'));
    }

    #[Test]
    public function datesValuesThatSayHowToBeWrittenAndPropertiesAddedAtRunTimeAreKept(): void
    {
        $added = new stdClass();
        $added->name = 'Ada';
        $added->at = new DateTimeImmutable('2026-12-13 10:17:43.25', new DateTimeZone('+03:00'));

        $session = self::session();
        $session->set('added', $added);
        $session->set('written', new ArrayObject(['a' => 1]));
        $session->set('holder', new Holder());

        self::assertSame(
            [['name' => 'Ada', 'at' => '2026-12-13T10:17:43.250000+03:00'], [], ['inside' => null]],
            [$session->get('added'), $session->get('written'), $session->get('holder')],
        );
    }

    #[Test]
    public function aValueThatHoldsItselfIsRefused(): void
    {
        $holder = new Holder();
        $holder->inside = $holder;

        $this->expectException(SessionException::class);

        self::session()->set('holder', $holder);
    }

    /**
     * @return iterable<string, array{SerializerInterface}>
     */
    public static function serializers(): iterable
    {
        yield 'json' => [new JsonSerializer()];
        yield 'php' => [new PhpSerializer()];
    }

    #[Test]
    #[DataProvider('serializers')]
    public function theNextRequestReadsTheSameDataWhateverTheSerializer(SerializerInterface $serializer): void
    {
        $handler = new ArrayHandler();
        $manager = new SessionManager($handler, new SessionConfig(gcProbability: 0), $serializer);

        $first = $manager->start(null);
        $first->flash('refused', self::refused());
        $manager->save($first);

        $next = $manager->start($first->id());

        self::assertSame(self::KEPT, $next->getFlash('refused'));
        self::assertStringNotContainsString('hunter2', $handler->read($first->id()));
    }

    /**
     * @return array{input: RefusedSignIn, errors: list<Refusal>}
     */
    private static function refused(): array
    {
        $refusal = new Refusal('password_wrong', 'password', 'hunter2');

        return ['input' => new RefusedSignIn('ada@example.test', 'hunter2', true, Tone::ERROR, [$refusal]), 'errors' => [$refusal]];
    }

    private static function session(): Session
    {
        $session = new Session(SessionId::generate(), time(), time());
        $session->load([]);

        return $session;
    }
}
