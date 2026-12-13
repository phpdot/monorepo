<?php

declare(strict_types=1);

/**
 * The one entry point a developer injects: compose a message and send it.
 * Stateless — every `send()` builds its own transport, so a single shared
 * instance is safe across coroutines under Swoole. Compose on the {@see Message}
 * returned by `message()`, or start the chain from one of the shortcuts.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Mail;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Contracts\Event\EnvelopeFactoryInterface;
use PHPdot\Mail\Contract\MailerInterface;
use PHPdot\Mail\Exception\MailException;
use PHPdot\Mail\Message\Message;
use PHPdot\Mail\Queue\MailQueued;
use PHPdot\Mail\Transport\Transport;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

#[Singleton]
#[Binds(MailerInterface::class)]
final class Mailer implements MailerInterface
{
    /**
     * Creates the mailer over its configuration and transport.
     *
     * @param MailConfig $config
     * @param Transport $transport
     * @param ContainerInterface|null $container Yields the event dispatcher queue() needs, when it is called; null when only send() is used. It has no default because a container leaves a defaulted parameter alone
     */
    public function __construct(
        private readonly MailConfig $config,
        private readonly Transport $transport,
        private readonly ContainerInterface|null $container,
    ) {}

    public function send(Message $message): Receipt
    {
        return $this->transport->send($message, $this->config);
    }

    public function queue(Message $message): void
    {
        $events = $this->container?->has(EventDispatcherInterface::class) === true
            ? $this->container->get(EventDispatcherInterface::class)
            : null;

        if (!$events instanceof EventDispatcherInterface) {
            throw new MailException('Mailer::queue() needs an event dispatcher in the container; without one, send the message with send().');
        }

        if ($message->recipients() === [] && $message->carbonCopies() === [] && $message->blindCarbonCopies() === []) {
            throw new MailException('A queued message needs at least one recipient.');
        }

        $envelopes = $this->container->has(EnvelopeFactoryInterface::class)
            ? $this->container->get(EnvelopeFactoryInterface::class)
            : null;

        if (!$envelopes instanceof EnvelopeFactoryInterface) {
            throw new MailException('Mailer::queue() needs an envelope factory in the container (phpdot/event binds one): a queued message always names when, who and which trace.');
        }

        $events->dispatch(MailQueued::of($message, $envelopes->seal()));
    }

    public function message(): Message
    {
        return new Message(fn(Message $message): Receipt => $this->transport->send($message, $this->config));
    }

    public function from(string $email, string $name = ''): Message
    {
        return $this->message()->from($email, $name);
    }

    public function to(string $email, string $name = ''): Message
    {
        return $this->message()->to($email, $name);
    }

    public function cc(string $email, string $name = ''): Message
    {
        return $this->message()->cc($email, $name);
    }

    public function bcc(string $email, string $name = ''): Message
    {
        return $this->message()->bcc($email, $name);
    }

    public function replyTo(string $email, string $name = ''): Message
    {
        return $this->message()->replyTo($email, $name);
    }

    public function subject(string $subject): Message
    {
        return $this->message()->subject($subject);
    }

    public function html(string $html): Message
    {
        return $this->message()->html($html);
    }

    public function text(string $text): Message
    {
        return $this->message()->text($text);
    }
}
