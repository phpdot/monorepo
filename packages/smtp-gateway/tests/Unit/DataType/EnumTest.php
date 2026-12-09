<?php

declare(strict_types=1);

namespace PHPdot\Mail\Gateway\Tests\Unit\DataType;

use PHPdot\Mail\Gateway\DataType\Enum\AuthMechanism;
use PHPdot\Mail\Gateway\DataType\Enum\QueueState;
use PHPdot\Mail\Gateway\DataType\Enum\ReplyCode;
use PHPdot\Mail\Gateway\DataType\Enum\SessionState;
use PHPdot\Mail\Gateway\DataType\Enum\SmtpCommand;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EnumTest extends TestCase
{
    // === AuthMechanism ===

    #[Test]
    public function authMechanismFromStringValid(): void
    {
        self::assertSame(AuthMechanism::PLAIN, AuthMechanism::fromString('PLAIN'));
        self::assertSame(AuthMechanism::LOGIN, AuthMechanism::fromString('LOGIN'));
        self::assertSame(AuthMechanism::XOAUTH2, AuthMechanism::fromString('XOAUTH2'));
    }

    #[Test]
    public function authMechanismFromStringCaseInsensitive(): void
    {
        self::assertSame(AuthMechanism::PLAIN, AuthMechanism::fromString('plain'));
        self::assertSame(AuthMechanism::LOGIN, AuthMechanism::fromString('login'));
    }

    #[Test]
    public function authMechanismFromStringReturnsNullForUnknown(): void
    {
        self::assertNull(AuthMechanism::fromString('DIGEST-MD5'));
        self::assertNull(AuthMechanism::fromString(''));
    }

    // === QueueState ===

    #[Test]
    public function queueStateValues(): void
    {
        self::assertSame('pending', QueueState::PENDING->value);
        self::assertSame('sending', QueueState::SENDING->value);
        self::assertSame('sent', QueueState::SENT->value);
        self::assertSame('failed', QueueState::FAILED->value);
    }

    #[Test]
    public function queueStateFromString(): void
    {
        self::assertSame(QueueState::PENDING, QueueState::from('pending'));
        self::assertSame(QueueState::SENT, QueueState::from('sent'));
    }

    // === SessionState ===

    #[Test]
    public function sessionStateValues(): void
    {
        self::assertSame('CONNECTED', SessionState::CONNECTED->value);
        self::assertSame('GREETED', SessionState::GREETED->value);
        self::assertSame('SECURED', SessionState::SECURED->value);
        self::assertSame('AUTHENTICATED', SessionState::AUTHENTICATED->value);
        self::assertSame('TRANSACTION', SessionState::TRANSACTION->value);
        self::assertSame('DATA', SessionState::DATA->value);
        self::assertSame('CLOSING', SessionState::CLOSING->value);
    }

    // === SmtpCommand ===

    #[Test]
    public function smtpCommandValues(): void
    {
        self::assertSame('EHLO', SmtpCommand::EHLO->value);
        self::assertSame('HELO', SmtpCommand::HELO->value);
        self::assertSame('MAIL', SmtpCommand::MAIL_FROM->value);
        self::assertSame('RCPT', SmtpCommand::RCPT_TO->value);
        self::assertSame('DATA', SmtpCommand::DATA->value);
        self::assertSame('RSET', SmtpCommand::RSET->value);
        self::assertSame('NOOP', SmtpCommand::NOOP->value);
        self::assertSame('QUIT', SmtpCommand::QUIT->value);
        self::assertSame('STARTTLS', SmtpCommand::START_TLS->value);
        self::assertSame('AUTH', SmtpCommand::AUTH->value);
    }

    #[Test]
    public function smtpCommandFromLineValid(): void
    {
        self::assertSame(SmtpCommand::EHLO, SmtpCommand::fromLine('EHLO example.com'));
        self::assertSame(SmtpCommand::MAIL_FROM, SmtpCommand::fromLine('MAIL FROM:<a@b.com>'));
        self::assertSame(SmtpCommand::QUIT, SmtpCommand::fromLine('QUIT'));
    }

    #[Test]
    public function smtpCommandFromLineCaseInsensitive(): void
    {
        self::assertSame(SmtpCommand::EHLO, SmtpCommand::fromLine('ehlo example.com'));
    }

    #[Test]
    public function smtpCommandFromLineReturnsNullForUnknown(): void
    {
        self::assertNull(SmtpCommand::fromLine('VRFY user@test.com'));
    }

    // === ReplyCode ===

    #[Test]
    public function replyCodeSuccessCodes(): void
    {
        self::assertTrue(ReplyCode::SERVICE_READY->isSuccess());
        self::assertTrue(ReplyCode::OK->isSuccess());
        self::assertTrue(ReplyCode::AUTH_SUCCESS->isSuccess());
    }

    #[Test]
    public function replyCodeIntermediateCodes(): void
    {
        self::assertTrue(ReplyCode::AUTH_CONTINUE->isIntermediate());
        self::assertTrue(ReplyCode::START_MAIL_INPUT->isIntermediate());
        self::assertFalse(ReplyCode::OK->isIntermediate());
    }

    #[Test]
    public function replyCodeTransientFailureCodes(): void
    {
        self::assertTrue(ReplyCode::SERVICE_NOT_AVAILABLE->isTransientFailure());
        self::assertTrue(ReplyCode::MAILBOX_BUSY->isTransientFailure());
        self::assertFalse(ReplyCode::OK->isTransientFailure());
    }

    #[Test]
    public function replyCodePermanentFailureCodes(): void
    {
        self::assertTrue(ReplyCode::SYNTAX_ERROR->isPermanentFailure());
        self::assertTrue(ReplyCode::AUTH_FAILED->isPermanentFailure());
        self::assertTrue(ReplyCode::TRANSACTION_FAILED->isPermanentFailure());
        self::assertFalse(ReplyCode::OK->isPermanentFailure());
    }

    #[Test]
    public function replyCodeNoDuplicateValues(): void
    {
        $values = [];
        foreach (ReplyCode::cases() as $case) {
            self::assertNotContains($case->value, $values, "Duplicate reply code: {$case->value}");
            $values[] = $case->value;
        }
    }
}
