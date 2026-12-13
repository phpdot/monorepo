# phpdot/mail

Coroutine-safe transactional email for the PHPdot ecosystem. Compose a message with a fluent, immutable
builder and send it through any transport — SMTP, sendmail, or any Symfony transport — from one injectable
service. Delivery is delegated to the battle-tested [`symfony/mailer`](https://symfony.com/doc/current/mailer.html)
+ `symfony/mime`, fenced entirely behind a single transport boundary; the rest of the package (the builder,
the value objects, the receipt) is plain PHPdot code. A fresh transport is built per send, so concurrent
coroutines never share a socket under Swoole.

## Table of Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Architecture](#architecture)
- [Testing](#testing)
- [License](#license)

## Requirements

| Requirement | Constraint |
|---|---|
| PHP | `>= 8.5` |
| `symfony/mailer` | `^8.0` |
| `symfony/mime` | `^8.0` |

`phpdot/container`, `phpdot/config`, and `phpdot/package` are optional suggestions — install them to
auto-wire the mailer and populate `MailConfig` from `config/mail.php`; the attributes are inert at runtime,
so standalone consumers need none of them.

## Installation

```bash
composer require phpdot/mail
```

## Usage

### Sending

Inject `Mailer`, compose fluently, and send. Each builder step returns a new `Message`, so chaining off the
shared mailer never mutates it:

```php
use PHPdot\Mail\Contract\MailerInterface;

final class Welcome
{
    public function __construct(private readonly MailerInterface $mail) {}

    public function greet(string $email): string
    {
        $receipt = $this->mail
            ->to($email, 'Alice')
            ->subject('Welcome aboard')
            ->html('<h1>Hi Alice</h1>')
            ->text('Hi Alice')
            ->send();

        return $receipt->messageId; // '<a1b2c3@mail.example.com>'
    }
}
```

Every message needs a sender: set `fromEmail` in `MailConfig` so chains can omit `->from()`, or call
`->from('you@example.com', 'You')` explicitly. `cc()`, `bcc()`, `replyTo()`, `attach()`/`attachData()`,
`priority()`, and `header()` round out the builder. Header names must be RFC 5322 field names —
printable ASCII without a colon — so `->header("X-Bad\r\nBcc: …", …)` throws
`InvalidHeaderNameException` where it is set instead of injecting lines onto the wire.

### Sending in the background

```php
$mailer->queue(new Message()->to($user->email)->subject('Your report')->html($html));
```

`queue()` records the message as a `Queue\MailQueued` event and returns; a worker delivers it
through `Queue\SendQueuedMail`. The message is recorded with whatever database transaction is
open, so it is not sent if that transaction rolls back, it waits if the mail server is down,
and a failed delivery is tried again.

It needs what `send()` does not: `phpdot/event` with a publication store
([`phpdot/event-outbox`](https://github.com/phpdot/event-outbox)) and the mailer built with the container.
`Queue\SendQueuedMail` is found from the manifest: the project lists no folder. Without an event dispatcher or
an envelope factory `queue()` throws `MailException`.

- Render the bodies first: the worker sends exactly what was queued.
- The HTML and text bodies and the attachments are encrypted while the message waits, so a
  cipher must be bound. Addresses, subject and headers are stored as they are.
- An attachment given by path is stored as its path — the file must still be there when the
  worker runs. An attachment given as data is stored whole.
- A message with no recipient is refused when queued.
- The event's envelope comes from the bound `EnvelopeFactoryInterface` (phpdot/event's, in any project): it
  names when, who queued the message (iam's identity, or `system`) and the trace it was queued in.

### Composing without sending

`$mail->message()` starts a bare `Message` you can build and pass around; its getters (`recipients()`,
`htmlBody()`, `attachments()`, …) expose the composed state, and a configured base message is a safe
reusable template because every step clones:

```php
$base = $mail->message()->from('no-reply@example.com', 'Acme')->replyTo('support@example.com');
$base->to('alice@example.com')->subject('Hi')->send();
$base->to('bob@example.com')->subject('Hi')->send();   // $base is untouched
```

### Outcomes

`send()` returns a `Receipt` (the message id plus the transport's debug transcript — the SMTP session
log when the wire talks SMTP) when the transport **accepts** the message, and throws
`TransportException` when it is rejected — every Symfony failure is translated into the package's own
`MailException` hierarchy, so no Symfony type leaks into your code. The exceptions are shaped for
trace logs: messages are single-line with offending values escaped, and context getters
(`getScheme()` on `TransportException`, `getHeaderName()` on `InvalidHeaderNameException`) expose the
facts a log line wants — never the DSN, which holds credentials. Accepted is not the same as delivered:
a `Receipt` means the transport took responsibility, not that the mailbox received it.

## Architecture

`Mailer` is the injected `#[Singleton]` façade; its builder methods start a fresh immutable `Message`.
`send()` hands the message to `Transport`, which maps it onto a `symfony/mime` `Email` via `EmailFactory`,
builds a one-shot transport from the `MailConfig` DSN, delivers, and returns a `Receipt`. Symfony lives
only inside `Transport/`; `Mailbox` and `Attachment` are the immutable value objects.

```mermaid
graph TD
    MAILER["Mailer<br/><br/>#[Singleton] — inject this"]
    MESSAGE["Message<br/><br/>immutable fluent builder"]
    TRANSPORT["Transport<br/><br/>per-send, one-shot socket"]
    FACTORY["EmailFactory<br/><br/>Message → symfony/mime Email"]
    CONFIG["MailConfig<br/><br/>#[Config('mail')] — DSN, fallback sender"]
    SYMFONY["symfony/mailer + symfony/mime"]
    RECEIPT["Receipt<br/><br/>message id + debug (accepted)"]

    MAILER --> MESSAGE
    MAILER --> TRANSPORT
    MESSAGE --> TRANSPORT
    CONFIG --> TRANSPORT
    CONFIG --> FACTORY
    TRANSPORT --> FACTORY
    FACTORY --> SYMFONY
    TRANSPORT --> SYMFONY
    TRANSPORT --> RECEIPT
```

## Testing

```bash
composer install
composer test        # PHPUnit
composer analyse     # PHPStan, level max + strict rules
composer cs-check    # PHP-CS-Fixer
composer check       # All three
```

## License

MIT — see [LICENSE](LICENSE).

This repository is a **read-only mirror**. The canonical source lives in
[phpdot/monorepo](https://github.com/phpdot/monorepo); pull requests and issues are handled there:
[pulls](https://github.com/phpdot/monorepo/pulls) · [issues](https://github.com/phpdot/monorepo/issues).
