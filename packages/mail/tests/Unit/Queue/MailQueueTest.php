<?php

declare(strict_types=1);

/**
 * Mailer::queue() records a message as a background event; the worker builds the same message
 * again and sends it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Mail\Tests\Unit\Queue;

use Closure;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Contracts\Crypt\CipherInterface;
use PHPdot\Contracts\Event\AsyncEventInterface;
use PHPdot\Contracts\Event\Envelope;
use PHPdot\Contracts\Event\EnvelopeFactoryInterface;
use PHPdot\Event\Attribute\Listener;
use PHPdot\Event\Discovery\AttributeListenerDiscovery;
use PHPdot\Event\Envelope\EnvelopeFactory;
use PHPdot\EventOutbox\EventSerializer;
use PHPdot\EventOutbox\Exception\UnstorableEventException;
use PHPdot\Mail\Contract\MailerInterface;
use PHPdot\Mail\Exception\MailException;
use PHPdot\Mail\MailConfig;
use PHPdot\Mail\Mailer;
use PHPdot\Mail\Message\Message;
use PHPdot\Mail\Queue\MailQueued;
use PHPdot\Mail\Queue\SendQueuedMail;
use PHPdot\Mail\Receipt;
use PHPdot\Mail\Transport\EmailFactory;
use PHPdot\Mail\Transport\Transport;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionClass;
use RuntimeException;
use SensitiveParameter;

final class MailQueueTest extends TestCase
{
    #[Test]
    public function queueingDispatchesTheMessageAsABackgroundEventAndSendsNothing(): void
    {
        $dispatched = [];
        $mailer = $this->mailer($dispatched);

        $mailer->queue($this->message());

        self::assertCount(1, $dispatched);
        self::assertInstanceOf(MailQueued::class, $dispatched[0]);
        self::assertInstanceOf(AsyncEventInterface::class, $dispatched[0]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $dispatched[0]->envelope->event_id);
        self::assertSame('Your report', $dispatched[0]->subject);
    }

    #[Test]
    public function withoutAnEnvelopeFactoryAMessageIsNeverQueuedAnonymous(): void
    {
        $dispatched = [];

        $this->expectException(MailException::class);
        $this->expectExceptionMessage('needs an envelope factory');

        $this->mailer($dispatched, null)->queue($this->message());
    }

    #[Test]
    public function aQueuedMessageCarriesTheEnvelopeOfTheRunThatQueuedIt(): void
    {
        $dispatched = [];
        $sealed = Envelope::seal('2026-12-09T10:00:00+00:00', null, 'user:42', '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01');
        $envelopes = new class ($sealed) implements EnvelopeFactoryInterface {
            public function __construct(private readonly Envelope $sealed) {}

            public function seal(): Envelope
            {
                return $this->sealed;
            }
        };

        $this->mailer($dispatched, $envelopes)->queue($this->message());

        self::assertInstanceOf(MailQueued::class, $dispatched[0]);
        self::assertSame($sealed, $dispatched[0]->envelope);
    }

    #[Test]
    public function withNobodyToAnswerAQueuedMessageNamesTheSystemAndNoTrace(): void
    {
        $dispatched = [];

        $this->mailer($dispatched)->queue($this->message());

        self::assertInstanceOf(MailQueued::class, $dispatched[0]);
        self::assertSame('system', $dispatched[0]->envelope->actor_id);
        self::assertSame('', $dispatched[0]->envelope->traceparent);
    }

    #[Test]
    public function eachQueuedMessageIsItsOwnEvent(): void
    {
        $dispatched = [];
        $mailer = $this->mailer($dispatched);

        $mailer->queue($this->message());
        $mailer->queue($this->message());

        self::assertInstanceOf(MailQueued::class, $dispatched[0]);
        self::assertInstanceOf(MailQueued::class, $dispatched[1]);
        self::assertNotSame($dispatched[0]->envelope->event_id, $dispatched[1]->envelope->event_id);
    }

    #[Test]
    public function withoutAnEventDispatcherQueueingIsRefusedAndSendingStillWorks(): void
    {
        $mailer = new Mailer(new MailConfig(dsn: 'null://null'), new Transport(new EmailFactory()), null);

        self::assertInstanceOf(Receipt::class, $mailer->send($this->message()));

        $this->expectException(MailException::class);
        $this->expectExceptionMessage('needs an event dispatcher');

        $mailer->queue($this->message());
    }

    #[Test]
    public function aMessageWithNoRecipientIsRefusedWhenQueuedNotLaterInAWorker(): void
    {
        $dispatched = [];

        try {
            $this->mailer($dispatched)->queue(new Message()->from('a@example.com')->subject('Hi')->text('x'));
            self::fail('A message nobody would receive was queued.');
        } catch (MailException $refused) {
            self::assertSame([], $dispatched);
            self::assertStringContainsString('at least one recipient', $refused->getMessage());
        }
    }

    #[Test]
    public function theWorkerBuildsTheSameMessageAgain(): void
    {
        $message = $this->message();

        self::assertEquals($message, MailQueued::of($message, $this->envelope())->message());
    }

    #[Test]
    public function theEventSurvivesBeingStoredWithItsAttachmentsAndItsBodiesEncrypted(): void
    {
        $serializer = new EventSerializer($this->ciphers());
        $message = $this->message();

        $serializer->validate(MailQueued::class);
        $payload = $serializer->serialize(MailQueued::of($message, $this->envelope()));
        $opened = $serializer->deserialize(MailQueued::class, $payload);

        self::assertInstanceOf(MailQueued::class, $opened);
        self::assertEquals($message, $opened->message());
        self::assertStringNotContainsString('reset-token-9f3a', $payload, 'the bodies are encrypted at rest');
        self::assertStringContainsString('alice@example.com', $payload);
    }

    #[Test]
    public function aMessageWithOnlyOneBodySurvivesBeingStored(): void
    {
        $serializer = new EventSerializer($this->ciphers());

        foreach ([new Message()->to('a@example.com')->subject('s')->text('only text'), new Message()->to('a@example.com')->subject('s')->html('<p>only html</p>')] as $message) {
            $opened = $serializer->deserialize(MailQueued::class, $serializer->serialize(MailQueued::of($message, $this->envelope())));

            self::assertInstanceOf(MailQueued::class, $opened);
            self::assertEquals($message, $opened->message());
        }
    }

    #[Test]
    public function anAttachmentIsEncryptedWhileTheMessageWaits(): void
    {
        $message = new Message()->to('a@example.com')->subject('s')->text('x')
            ->attach('/var/reports/payroll.pdf')
            ->attachData('salary of everyone', 'salaries.csv');

        $payload = new EventSerializer($this->ciphers())->serialize(MailQueued::of($message, $this->envelope()));

        self::assertStringNotContainsString(base64_encode('salary of everyone'), $payload);
        self::assertStringNotContainsString('salaries.csv', $payload);
        self::assertStringNotContainsString('payroll.pdf', $payload);
    }

    #[Test]
    public function aMailerBuiltByTheContainerReachesTheBoundDispatcher(): void
    {
        $dispatched = [];
        $events = $this->dispatcher($dispatched);

        $container = new ContainerBuilder()
            ->scanAttributesIn(dirname(__DIR__, 3) . '/src')
            ->addDefinitions([
                MailConfig::class => new MailConfig(dsn: 'null://null'),
                EventDispatcherInterface::class => $events,
                EnvelopeFactoryInterface::class => new EnvelopeFactory(),
            ])
            ->build();

        $mailer = $container->get(Mailer::class);
        self::assertInstanceOf(Mailer::class, $mailer);

        $mailer->queue($this->message());

        self::assertCount(1, $dispatched);
        self::assertInstanceOf(MailQueued::class, $dispatched[0]);
    }

    #[Test]
    public function withoutACipherAQueuedMessageIsRefusedNotStoredInTheClear(): void
    {
        $this->expectException(UnstorableEventException::class);
        $this->expectExceptionMessage('no cipher is bound');

        new EventSerializer(null)->serialize(MailQueued::of($this->message(), $this->envelope()));
    }

    #[Test]
    public function theListenerSendsTheQueuedMessageThroughTheMailer(): void
    {
        $sent = [];
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send')->willReturnCallback(static function (Message $message) use (&$sent): Receipt {
            $sent[] = $message;

            return new Receipt('id@example.com', '');
        });

        new SendQueuedMail($mailer)(MailQueued::of($this->message(), $this->envelope()));

        self::assertEquals([$this->message()], $sent);
    }

    #[Test]
    public function aTransportFailureReachesTheWorkerSoItIsRetried(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send')->willThrowException(new RuntimeException('smtp down'));

        $this->expectExceptionMessage('smtp down');

        new SendQueuedMail($mailer)(MailQueued::of($this->message(), $this->envelope()));
    }

    #[Test]
    public function discoveryFindsTheListenerAsAnAsyncListenerOfTheEvent(): void
    {
        $entries = new AttributeListenerDiscovery([dirname(__DIR__, 3) . '/src/Queue'])->discover();

        self::assertCount(1, $entries);
        self::assertSame([MailQueued::class, SendQueuedMail::class, true], [$entries[0]->eventClass, $entries[0]->handlerClass, $entries[0]->async]);
        self::assertCount(1, new ReflectionClass(SendQueuedMail::class)->getAttributes(Listener::class));
    }

    private function message(): Message
    {
        return new Message()
            ->from('no-reply@example.com', 'App')
            ->to('alice@example.com', 'Alice')
            ->to('bob@example.com')
            ->cc('cc@example.com')
            ->bcc('audit@example.com', 'Audit')
            ->replyTo('reply@example.com')
            ->subject('Your report')
            ->html('<p>https://example.com/reset#reset-token-9f3a</p>')
            ->text('https://example.com/reset#reset-token-9f3a')
            ->priority(2)
            ->header('X-Campaign', 'report')
            ->attach('/var/reports/q4.pdf', 'Q4.pdf')
            ->attachData("\x00\xFFbinary\x80", 'raw.bin', 'application/octet-stream');
    }

    private function envelope(): Envelope
    {
        return new Envelope('event-1', '2026-12-08T10:00:00+00:00', null, null, '');
    }

    /**
     * @param list<object> $dispatched
     */
    private function mailer(array &$dispatched, EnvelopeFactoryInterface|null $envelopes = new EnvelopeFactory()): Mailer
    {
        $events = $this->dispatcher($dispatched);

        $container = new class ($events, $envelopes) implements ContainerInterface {
            public function __construct(
                private readonly EventDispatcherInterface $events,
                private readonly EnvelopeFactoryInterface|null $envelopes,
            ) {}

            public function get(string $id): mixed
            {
                return $id === EnvelopeFactoryInterface::class ? $this->envelopes : $this->events;
            }

            public function has(string $id): bool
            {
                return $id === EventDispatcherInterface::class || ($id === EnvelopeFactoryInterface::class && $this->envelopes !== null);
            }
        };

        return new Mailer(new MailConfig(dsn: 'null://null'), new Transport(new EmailFactory()), $container);
    }

    /**
     * @param list<object> $dispatched
     */
    private function dispatcher(array &$dispatched): EventDispatcherInterface
    {
        $record = static function (object $event) use (&$dispatched): void {
            $dispatched[] = $event;
        };

        return new class ($record) implements EventDispatcherInterface {
            /**
             * @param \Closure(object): void $record
             */
            public function __construct(private readonly Closure $record) {}

            public function dispatch(object $event): object
            {
                ($this->record)($event);

                return $event;
            }
        };
    }

    private function ciphers(): ContainerInterface
    {
        return new class ($this->cipher()) implements ContainerInterface {
            public function __construct(private readonly CipherInterface $cipher) {}

            public function get(string $id): mixed
            {
                return $this->cipher;
            }

            public function has(string $id): bool
            {
                return $id === CipherInterface::class;
            }
        };
    }

    private function cipher(): CipherInterface
    {
        return new class implements CipherInterface {
            public function encrypt(#[SensitiveParameter] string $plain, string $purpose): string
            {
                return strrev($plain) ^ str_repeat("\x5A", strlen($plain));
            }

            public function decrypt(string $sealed, string $purpose): string
            {
                return strrev($sealed ^ str_repeat("\x5A", strlen($sealed)));
            }
        };
    }
}
