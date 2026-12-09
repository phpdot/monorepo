<?php

declare(strict_types=1);

/**
 * SMTP commands per RFC 5321.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Mail\Gateway\DataType\Enum;

/**
 * RFC 5321 Section 4.1: SMTP commands.
 */
enum SmtpCommand: string
{
    case EHLO = 'EHLO';
    case HELO = 'HELO';
    case MAIL_FROM = 'MAIL';
    case RCPT_TO = 'RCPT';
    case DATA = 'DATA';
    case RSET = 'RSET';
    case NOOP = 'NOOP';
    case QUIT = 'QUIT';
    case START_TLS = 'STARTTLS';
    case AUTH = 'AUTH';

    /**
     * Parse a command verb from a raw line.
     */
    public static function fromLine(string $line): self|null
    {
        $verb = strtoupper(trim(explode(' ', $line, 2)[0]));

        return self::tryFrom($verb);
    }
}
