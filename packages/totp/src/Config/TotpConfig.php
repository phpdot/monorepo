<?php

declare(strict_types=1);

/**
 * The name an authenticator app shows beside the account, from config/totp.php. Digits, period and algorithm keep
 * RFC 6238's defaults, which every authenticator app expects: changing them breaks the apps, so they are not config.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Totp\Config;

use PHPdot\Container\Attribute\Config;
use PHPdot\Totp\Exception\InvalidParameterException;

#[Config('totp')]
final readonly class TotpConfig
{
    /**
     * @param string $issuer The site's name as an authenticator app shows it; empty, no provisioning address is made
     */
    public function __construct(
        public string $issuer = '',
    ) {
        if (mb_strlen($issuer) > 64 || str_contains($issuer, ':') || preg_match('/[\x00-\x1F\x7F]/', $issuer) === 1) {
            throw new InvalidParameterException('config/totp.php: the issuer is plain text of at most 64 characters, without a colon.');
        }
    }
}
