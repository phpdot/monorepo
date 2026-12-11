<?php

declare(strict_types=1);

/**
 * The serializer stores an event as JSON and rebuilds only that event, through its constructor.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Tests\Unit;

use DateTimeImmutable;
use PHPdot\Contracts\Crypt\CipherInterface;
use PHPdot\Contracts\Event\Envelope;
use PHPdot\EventOutbox\EventSerializer;
use PHPdot\EventOutbox\Exception\UnstorableEventException;
use PHPdot\EventOutbox\Tests\Support\AccountChanged;
use PHPdot\EventOutbox\Tests\Support\CarriesAnObject;
use PHPdot\EventOutbox\Tests\Support\CarriesAUnion;
use PHPdot\EventOutbox\Tests\Support\Everything;
use PHPdot\EventOutbox\Tests\Support\ExternalAccountConnected;
use PHPdot\EventOutbox\Tests\Support\HidesItsData;
use PHPdot\EventOutbox\Tests\Support\NotAnEvent;
use PHPdot\EventOutbox\Tests\Support\PasswordResetRequested;
use PHPdot\EventOutbox\Tests\Support\Provider;
use PHPdot\EventOutbox\Tests\Support\SensitiveNumber;
use PHPdot\EventOutbox\Tests\Support\Services;
use PHPdot\EventOutbox\Tests\Support\XorCipher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

final class EventSerializerTest extends TestCase
{
    private const array ENVELOPE = ['event_id' => 'event-1', 'occurred_at' => '2026-11-19 00:00:00+00', 'workspace_id' => null, 'actor_id' => 'user-1', 'traceparent' => '00-trace'];

    #[Test]
    public function anEventOfTodaysShapeOpensAsItWasStored(): void
    {
        $serializer = new EventSerializer(null);
        $sent = new ExternalAccountConnected(self::envelope(), 'user-1', 'google', 'g-1');

        self::assertEquals($sent, $serializer->deserialize(ExternalAccountConnected::class, $serializer->serialize($sent)));
    }

    #[Test]
    public function everyAllowedTypeSurvivesTheRoundTrip(): void
    {
        $serializer = new EventSerializer(null);
        $sent = new Everything(
            self::envelope(),
            'نص "quoted" / slash',
            7,
            2.0,
            true,
            ['a', 1, 1.5, null, ['nested' => false]],
            Provider::Github,
            new DateTimeImmutable('2026-12-08T10:00:00.123456+03:00'),
        );

        $payload = $serializer->serialize($sent);
        $opened = $serializer->deserialize(Everything::class, $payload);

        self::assertEquals($sent, $opened);
        self::assertInstanceOf(Everything::class, $opened);
        self::assertSame(2.0, $opened->ratio);
        self::assertNull($opened->note);
        self::assertJson($payload);
        self::assertStringNotContainsString('O:', $payload, 'stored as JSON, never as a serialized object');
    }

    #[Test]
    public function aFieldAddedSinceTheEventWasStoredTakesItsDefault(): void
    {
        $older = self::stored(['envelope' => self::ENVELOPE, 'user_id' => 'user-1', 'provider' => 'google']);
        $opened = new EventSerializer(null)->deserialize(ExternalAccountConnected::class, $older);

        self::assertInstanceOf(ExternalAccountConnected::class, $opened);
        self::assertSame(['user-1', 'google', ''], [$opened->user_id, $opened->provider, $opened->subject]);
        self::assertSame('event-1', $opened->envelope->event_id);
    }

    #[Test]
    public function aFieldTheEventNoLongerHasIsLeftBehind(): void
    {
        $older = self::stored(['envelope' => self::ENVELOPE, 'user_id' => 'user-1', 'provider' => 'google', 'account' => 'ada@example.test']);
        $opened = new EventSerializer(null)->deserialize(ExternalAccountConnected::class, $older);

        self::assertInstanceOf(ExternalAccountConnected::class, $opened);
        self::assertSame('google', $opened->provider);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedPayloads(): array
    {
        return [
            'a required field missing' => [self::stored(['envelope' => self::ENVELOPE, 'provider' => 'google'])],
            'another event' => [self::stored(['envelope' => self::ENVELOPE, 'user_id' => 'user-1'])],
            'something else where the envelope goes' => [self::stored(['envelope' => ['x' => '/etc/passwd'], 'user_id' => 'user-1', 'provider' => 'google'])],
            'text where the envelope goes' => [self::stored(['envelope' => 'O:13:"SplFileObject":0:{}', 'user_id' => 'user-1', 'provider' => 'google'])],
            'a number where text goes' => [self::stored(['envelope' => self::ENVELOPE, 'user_id' => 42, 'provider' => 'google'])],
            'a list where text goes' => [self::stored(['envelope' => self::ENVELOPE, 'user_id' => ['user-1'], 'provider' => 'google'])],
            'null where text goes' => [self::stored(['envelope' => self::ENVELOPE, 'user_id' => null, 'provider' => 'google'])],
            'no object at all' => ['"user-1"'],
            'a serialized object' => [serialize(new stdClass())],
            'not a body' => ['not json'],
            'nothing' => [''],
        ];
    }

    #[Test]
    #[DataProvider('refusedPayloads')]
    public function aPayloadThatIsNotTheNamedEventIsRefusedAndBuildsNothing(string $payload): void
    {
        $this->expectException(UnstorableEventException::class);

        new EventSerializer(null)->deserialize(ExternalAccountConnected::class, $payload);
    }

    #[Test]
    public function aClassThatIsNotABackgroundEventIsNeverBuilt(): void
    {
        $serializer = new EventSerializer(null);

        foreach ([NotAnEvent::class, stdClass::class, 'SplFileObject', 'No\\Such\\Class', Envelope::class] as $class) {
            try {
                $serializer->deserialize($class, '{"user_id":"user-1"}');
                self::fail("{$class} was built");
            } catch (UnstorableEventException $refused) {
                self::assertStringContainsString('not a background event', $refused->getMessage());
            }
        }
    }

    #[Test]
    public function wrongEnumValuesAndDatesAreRefused(): void
    {
        $serializer = new EventSerializer(null);
        $good = ['envelope' => self::ENVELOPE, 'text' => 't', 'count' => 1, 'ratio' => 1, 'flag' => false, 'tags' => [], 'provider' => 'google', 'at' => '2026-12-08T10:00:00+00:00'];

        self::assertInstanceOf(Everything::class, $serializer->deserialize(Everything::class, self::stored($good)));

        foreach ([['provider' => 'facebook'], ['provider' => 7], ['provider' => []], ['at' => 'not a date'], ['at' => 5], ['count' => '1'], ['flag' => 1], ['tags' => 'a'], ['ratio' => '1.5']] as $wrong) {
            try {
                $serializer->deserialize(Everything::class, self::stored($wrong + $good));
                self::fail(json_encode($wrong) . ' was accepted');
            } catch (UnstorableEventException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function aSensitiveParameterIsEncryptedAtRestAndComesBackWhole(): void
    {
        $serializer = new EventSerializer(new Services([CipherInterface::class => new XorCipher()]));
        $sent = new PasswordResetRequested(self::envelope(), 'ada@example.test', 'reset-token-9f3a');

        $payload = $serializer->serialize($sent);

        self::assertStringNotContainsString('reset-token-9f3a', $payload);
        self::assertStringContainsString('ada@example.test', $payload);
        self::assertJson($payload);
        self::assertEquals($sent, $serializer->deserialize(PasswordResetRequested::class, $payload));
    }

    #[Test]
    public function withoutACipherASensitiveEventIsRefusedNotStoredInTheClear(): void
    {
        $serializer = new EventSerializer(null);

        foreach ([
            static fn() => $serializer->validate(PasswordResetRequested::class),
            static fn() => $serializer->serialize(new PasswordResetRequested(self::envelope(), 'ada@example.test', 'reset-token-9f3a')),
            static fn() => $serializer->deserialize(PasswordResetRequested::class, self::stored(['envelope' => self::ENVELOPE, 'email' => 'a@b.c', 'token' => 'reset-token-9f3a'])),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('A sensitive event went through without a cipher.');
            } catch (UnstorableEventException $refused) {
                self::assertStringContainsString('no cipher is bound', $refused->getMessage());
            }
        }
    }

    #[Test]
    public function aSensitiveValueThatWasTamperedWithOrStoredInTheClearIsRefused(): void
    {
        $serializer = new EventSerializer(new Services([CipherInterface::class => new XorCipher()]));

        foreach (['reset-token-9f3a', base64_encode('garbage'), 42, ''] as $token) {
            try {
                $serializer->deserialize(PasswordResetRequested::class, self::stored(['envelope' => self::ENVELOPE, 'email' => 'a@b.c', 'token' => $token]));
                self::fail('A token that was never sealed was accepted.');
            } catch (UnstorableEventException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unstorableClasses(): array
    {
        return [
            'an object parameter' => [CarriesAnObject::class, "its parameter 'user' must be"],
            'a union parameter' => [CarriesAUnion::class, "its parameter 'id' must be"],
            'a parameter that is not a public property' => [HidesItsData::class, "its parameter 'secret' is not a public property"],
            'a sensitive parameter that is not text' => [SensitiveNumber::class, 'must be a string'],
            'a class that is not a background event' => [NotAnEvent::class, 'not a class that implements AsyncEventInterface'],
            'no class at all' => ['No\\Such\\Class', 'not a class that implements AsyncEventInterface'],
        ];
    }

    #[Test]
    #[DataProvider('unstorableClasses')]
    public function aClassThatCannotBeStoredIsRefusedWithTheReason(string $class, string $reason): void
    {
        $this->expectException(UnstorableEventException::class);
        $this->expectExceptionMessage($reason);

        new EventSerializer(new Services([CipherInterface::class => new XorCipher()]))->validate($class);
    }

    #[Test]
    public function storableClassesPassValidation(): void
    {
        $serializer = new EventSerializer(new Services([CipherInterface::class => new XorCipher()]));

        foreach ([ExternalAccountConnected::class, AccountChanged::class, Everything::class, PasswordResetRequested::class] as $class) {
            $serializer->validate($class);
        }

        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function anArrayHoldingAnObjectIsRefusedWhenStored(): void
    {
        $event = new Everything(self::envelope(), 't', 1, 1.0, true, ['user' => new stdClass()], Provider::Google, new DateTimeImmutable());

        $this->expectException(UnstorableEventException::class);
        $this->expectExceptionMessage("its 'tags' holds something other than");

        new EventSerializer(null)->serialize($event);
    }

    private static function envelope(): Envelope
    {
        return new Envelope('event-1', '2026-11-19 00:00:00+00', null, 'user-1', '00-trace');
    }

    /**
     * @param array<string, mixed> $fields
     */
    private static function stored(array $fields): string
    {
        return (string) json_encode($fields);
    }
}
