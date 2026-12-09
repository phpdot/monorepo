<?php

declare(strict_types=1);

/**
 * A message handed to Mailer::queue(), as data: everything needed to build the message again
 * in a worker. The bodies and the attachments are marked sensitive — a mail often carries a link
 * that is a secret, an attachment a document — so they are encrypted while the message waits.
 * Addresses, subject and headers are not.
 *
 * An attachment given by path is kept as its path, so the file must still be there, at that
 * path, when the worker sends. An attachment given as data is carried whole.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Mail\Queue;

use PHPdot\Contracts\Event\AsyncEventInterface;
use PHPdot\Contracts\Event\Envelope;
use PHPdot\Contracts\Event\Sensitive;
use PHPdot\Mail\Message\Attachment;
use PHPdot\Mail\Message\Mailbox;
use PHPdot\Mail\Message\Message;

final readonly class MailQueued implements AsyncEventInterface
{
    /**
     * @param Envelope $envelope
     * @param array<mixed> $from The sender as [email, name], or empty for the configured default
     * @param array<mixed> $to Each recipient as [email, name]
     * @param array<mixed> $cc
     * @param array<mixed> $bcc
     * @param array<mixed> $replyTo
     * @param string $subject
     * @param string|null $html
     * @param string|null $text
     * @param string $attachments JSON list, each as [path, base64 body, name, content type]
     * @param int|null $priority
     * @param array<mixed> $headers Header name => value
     */
    public function __construct(
        public Envelope $envelope,
        public array $from,
        public array $to,
        public array $cc,
        public array $bcc,
        public array $replyTo,
        public string $subject,
        #[Sensitive]
        public string|null $html,
        #[Sensitive]
        public string|null $text,
        #[Sensitive]
        public string $attachments = '[]',
        public int|null $priority = null,
        public array $headers = [],
    ) {}

    /**
     * The message as an event.
     *
     * @param Message $message
     * @param Envelope $envelope
     *
     * @return self
     */
    public static function of(Message $message, Envelope $envelope): self
    {
        $sender = $message->sender();
        $pair = static fn(Mailbox $mailbox): array => [$mailbox->email, $mailbox->name];

        return new self(
            envelope: $envelope,
            from: $sender === null ? [] : $pair($sender),
            to: array_map($pair, $message->recipients()),
            cc: array_map($pair, $message->carbonCopies()),
            bcc: array_map($pair, $message->blindCarbonCopies()),
            replyTo: array_map($pair, $message->replyAddresses()),
            subject: $message->subjectLine(),
            html: $message->htmlBody(),
            text: $message->textBody(),
            attachments: json_encode(array_map(
                static fn(Attachment $one): array => [$one->path, $one->body === null ? null : base64_encode($one->body), $one->name, $one->contentType],
                $message->attachments(),
            ), JSON_THROW_ON_ERROR),
            priority: $message->priorityLevel(),
            headers: $message->customHeaders(),
        );
    }

    /**
     * The message, built again.
     *
     * @return Message
     */
    public function message(): Message
    {
        $message = new Message()->subject($this->subject);

        if (is_string($this->from[0] ?? null)) {
            $message = $message->from($this->from[0], self::text($this->from[1] ?? null));
        }

        foreach (self::pairs($this->to) as [$email, $name]) {
            $message = $message->to($email, $name);
        }

        foreach (self::pairs($this->cc) as [$email, $name]) {
            $message = $message->cc($email, $name);
        }

        foreach (self::pairs($this->bcc) as [$email, $name]) {
            $message = $message->bcc($email, $name);
        }

        foreach (self::pairs($this->replyTo) as [$email, $name]) {
            $message = $message->replyTo($email, $name);
        }

        if ($this->html !== null) {
            $message = $message->html($this->html);
        }

        if ($this->text !== null) {
            $message = $message->text($this->text);
        }

        if ($this->priority !== null) {
            $message = $message->priority($this->priority);
        }

        foreach ($this->headers as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $message = $message->header($name, $value);
            }
        }

        $attachments = json_decode($this->attachments, true);

        foreach (is_array($attachments) ? $attachments : [] as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }

            [$path, $body, $name, $contentType] = array_pad(array_values($attachment), 4, null);
            $contentType = is_string($contentType) ? $contentType : null;

            if (is_string($path)) {
                $message = $message->attach($path, is_string($name) ? $name : null);
            } elseif (is_string($body) && is_string($name)) {
                $message = $message->attachData((string) base64_decode($body, true), $name, $contentType);
            }
        }

        return $message;
    }

    /**
     * @param array<mixed> $mailboxes
     *
     * @return list<array{string, string}>
     */
    private static function pairs(array $mailboxes): array
    {
        $pairs = [];

        foreach ($mailboxes as $mailbox) {
            if (is_array($mailbox) && is_string($mailbox[0] ?? null)) {
                $pairs[] = [$mailbox[0], self::text($mailbox[1] ?? null)];
            }
        }

        return $pairs;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
