<?php

declare(strict_types=1);

/**
 * A cipher for tests: reversible, binary, and bound to its purpose. Not encryption.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Tests\Support;

use PHPdot\Contracts\Crypt\CipherInterface;
use RuntimeException;
use SensitiveParameter;

final class XorCipher implements CipherInterface
{
    public function encrypt(#[SensitiveParameter] string $plain, string $purpose): string
    {
        return "\xFF" . md5($purpose, true) . ($plain ^ str_repeat("\x5A", strlen($plain)));
    }

    public function decrypt(string $sealed, string $purpose): string
    {
        if (!str_starts_with($sealed, "\xFF" . md5($purpose, true))) {
            throw new RuntimeException('Sealed for another purpose.');
        }

        $body = substr($sealed, 17);

        return $body ^ str_repeat("\x5A", strlen($body));
    }
}
