<?php

declare(strict_types=1);

/**
 * SMTP reply codes per RFC 5321.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Mail\Gateway\DataType\Enum;

/**
 * RFC 5321 Section 4.2: Reply codes.
 */
enum ReplyCode: int
{
    case SYSTEM_STATUS = 211;
    case HELP_MESSAGE = 214;
    case SERVICE_READY = 220;
    case SERVICE_CLOSING = 221;
    case AUTH_SUCCESS = 235;
    case OK = 250;
    case USER_NOT_LOCAL = 251;

    case AUTH_CONTINUE = 334;
    case START_MAIL_INPUT = 354;

    case SERVICE_NOT_AVAILABLE = 421;
    case MAILBOX_BUSY = 450;
    case LOCAL_ERROR = 451;
    case INSUFFICIENT_STORAGE = 452;
    case TEMP_AUTH_FAILURE = 454;

    case SYNTAX_ERROR = 500;
    case SYNTAX_PARAM_ERROR = 501;
    case NOT_IMPLEMENTED = 502;
    case BAD_SEQUENCE = 503;
    case PARAM_NOT_IMPLEMENTED = 504;
    case AUTH_REQUIRED = 530;
    case AUTH_FAILED = 535;
    case MAILBOX_NOT_FOUND = 550;
    case USER_NOT_LOCAL_ERROR = 551;
    case EXCEEDED_STORAGE = 552;
    case MAILBOX_NAME_NOT_ALLOWED = 553;
    case TRANSACTION_FAILED = 554;

    public function isSuccess(): bool
    {
        return $this->value < 300;
    }

    public function isIntermediate(): bool
    {
        return $this->value >= 300 && $this->value < 400;
    }

    public function isTransientFailure(): bool
    {
        return $this->value >= 400 && $this->value < 500;
    }

    public function isPermanentFailure(): bool
    {
        return $this->value >= 500;
    }
}
