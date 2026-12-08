<?php

declare(strict_types=1);

/**
 * Sends a queued message, in a worker. A transport failure is retried like any other
 * background listener's failure.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Mail\Queue;

use PHPdot\Event\Attribute\Listener;
use PHPdot\Mail\Contract\MailerInterface;

#[Listener(MailQueued::class, async: true)]
final readonly class SendQueuedMail
{
    public function __construct(
        private MailerInterface $mailer,
    ) {}

    public function __invoke(MailQueued $event): void
    {
        $this->mailer->send($event->message());
    }
}
