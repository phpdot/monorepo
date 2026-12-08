<?php

declare(strict_types=1);

/**
 * An application's own errors for the password problems it reports.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Tests\Support;

use PHPdot\Error\ErrorCodeInterface;
use PHPdot\Error\ErrorCodeTrait;
use PHPdot\Error\ErrorType;
use PHPdot\Error\HttpStatus;

enum PasswordErrors: string implements ErrorCodeInterface
{
    use ErrorCodeTrait;

    case TOO_SHORT = 'A0001001';
    case TOO_LONG = 'A0001002';
    case WEAK = 'A0001003';
    case COMMON = 'A0001004';
    case PERSONAL = 'A0001005';
    case BREACHED = 'A0001006';

    /**
     * @return array{message: string, description: string, type: ErrorType, httpStatus: int}
     */
    public function getDetails(): array
    {
        return [
            'message' => 'The password is not accepted.',
            'description' => 'password.errors.' . strtolower($this->name),
            'type' => ErrorType::VALIDATION,
            'httpStatus' => HttpStatus::UNPROCESSABLE_ENTITY->value,
        ];
    }
}
