<?php

declare(strict_types=1);

/**
 * Manages SMTP session state transitions per RFC 5321.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Mail\Gateway\Protocol;

use PHPdot\Mail\Gateway\DataType\Enum\SessionState;
use PHPdot\Mail\Gateway\DataType\Enum\SmtpCommand;
use PHPdot\Mail\Gateway\Exception\StateException;

/**
 * SMTP session state machine.
 *
 * Enforces valid command ordering per RFC 5321 Section 4.1.4.
 */
final class StateMachine
{
    private SessionState $state;
    private bool $tlsRequired;
    private bool $authRequired;

    public function __construct(
        SessionState $initialState = SessionState::CONNECTED,
        bool $tlsRequired = true,
        bool $authRequired = true,
    ) {
        $this->state = $initialState;
        $this->tlsRequired = $tlsRequired;
        $this->authRequired = $authRequired;
    }

    public function state(): SessionState
    {
        return $this->state;
    }

    /**
     * Check if a command is allowed in the current state.
     */
    public function isAllowed(SmtpCommand $command): bool
    {
        return match ($command) {

            SmtpCommand::EHLO, SmtpCommand::HELO => $this->state !== SessionState::DATA,

            SmtpCommand::START_TLS => $this->state === SessionState::GREETED,

            SmtpCommand::AUTH => $this->canAuth(),

            SmtpCommand::MAIL_FROM => $this->canStartTransaction(),

            SmtpCommand::RCPT_TO => $this->state === SessionState::TRANSACTION,

            SmtpCommand::DATA => $this->state === SessionState::TRANSACTION,

            SmtpCommand::RSET, SmtpCommand::NOOP, SmtpCommand::QUIT => true,
        };
    }

    /**
     * @throws StateException
     */
    public function assertAllowed(SmtpCommand $command): void
    {
        if (!$this->isAllowed($command)) {
            throw new StateException(sprintf(
                'Command %s not allowed in %s state',
                $command->value,
                $this->state->value,
            ));
        }
    }

    public function greeted(): void
    {
        $this->state = SessionState::GREETED;
    }

    public function secured(): void
    {
        $this->state = SessionState::SECURED;
    }

    public function authenticated(): void
    {
        $this->state = SessionState::AUTHENTICATED;
    }

    public function transaction(): void
    {
        $this->state = SessionState::TRANSACTION;
    }

    public function data(): void
    {
        $this->state = SessionState::DATA;
    }

    public function dataComplete(): void
    {

        $this->state = SessionState::AUTHENTICATED;
    }

    public function reset(): void
    {

        if ($this->state === SessionState::TRANSACTION || $this->state === SessionState::DATA) {
            $this->state = SessionState::AUTHENTICATED;
        }
    }

    public function closing(): void
    {
        $this->state = SessionState::CLOSING;
    }

    /**
     * After re-EHLO (post-STARTTLS), reset session but preserve TLS state.
     *
     * Per RFC 5321 Section 4.1.4, EHLO resets all tables and buffers,
     * but the TLS layer remains active.
     */
    public function regreeted(): void
    {

        $this->state = SessionState::SECURED;
    }

    public function isAuthenticated(): bool
    {
        return $this->state === SessionState::AUTHENTICATED
            || $this->state === SessionState::TRANSACTION
            || $this->state === SessionState::DATA;
    }

    public function isSecured(): bool
    {
        return $this->state === SessionState::SECURED
            || ($this->isAuthenticated() && $this->tlsRequired);
    }

    public function isTlsRequired(): bool
    {
        return $this->tlsRequired;
    }

    public function isInData(): bool
    {
        return $this->state === SessionState::DATA;
    }

    private function canAuth(): bool
    {
        if ($this->isAuthenticated()) {
            return false;
        }

        if ($this->tlsRequired) {
            return $this->state === SessionState::SECURED;
        }

        return $this->state === SessionState::GREETED || $this->state === SessionState::SECURED;
    }

    private function canStartTransaction(): bool
    {
        if ($this->authRequired) {
            return $this->state === SessionState::AUTHENTICATED;
        }

        return $this->state === SessionState::GREETED
            || $this->state === SessionState::SECURED
            || $this->state === SessionState::AUTHENTICATED;
    }
}
