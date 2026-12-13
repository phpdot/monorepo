<?php

declare(strict_types=1);

/**
 * The authenticator app's side of the second step: a fresh secret, the address an app scans,
 * and which time step a code belongs to. The step of the moment and the one just before are
 * looked at; one ahead never is.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SecondStep;

use PHPdot\Container\Attribute\Singleton;
use PHPdot\Totp\Config\TotpConfig;
use PHPdot\Totp\Exception\OtpException;
use PHPdot\Totp\Otp\Totp;
use PHPdot\Totp\OtpFactory;
use PHPdot\Totp\Secret\Secret;
use SensitiveParameter;

#[Singleton]
final readonly class AuthenticatorApp
{
    public const int PERIOD = 30;

    /**
     * @param TotpConfig|null $config The issuer an app shows; without phpdot/totp's config no address is made
     * @param OtpFactory|null $otp Makes and checks the codes; phpdot/totp's own when none is given
     */
    public function __construct(
        private null|TotpConfig $config = null,
        private null|OtpFactory $otp = null,
    ) {}

    /**
     * @return string Twenty random bytes, in base32
     */
    public function secret(): string
    {
        return $this->otp()->generateSecret(20)->toBase32();
    }

    /**
     * The otpauth address an app scans. Empty when there is no issuer, no account or no usable secret.
     */
    public function address(#[SensitiveParameter] string $secret, string $account): string
    {
        $totp = $account === '' || $this->issuer() === '' ? null : $this->totp($secret);

        return $totp === null ? '' : $totp->provisioningUri($account, $this->issuer());
    }

    /**
     * @return int|null The time step the code belongs to; null when it is not the code of this step or the one before
     */
    public function step(#[SensitiveParameter] string $secret, #[SensitiveParameter] string $code, int $now): int|null
    {
        $code = preg_replace('/\D+/', '', $code) ?? '';
        $totp = strlen($code) === 6 ? $this->totp($secret) : null;

        if ($totp === null) {
            return null;
        }

        foreach ([$now, $now - self::PERIOD] as $at) {
            $found = $totp->verifyAt($code, $at, null, 0);

            if ($found->passed && $found->timestep !== null) {
                return $found->timestep;
            }
        }

        return null;
    }

    private function totp(#[SensitiveParameter] string $secret): Totp|null
    {
        try {
            return $secret === '' ? null : $this->otp()->totp(Secret::fromBase32($secret), period: self::PERIOD);
        } catch (OtpException) {
            return null;
        }
    }

    /**
     * phpdot/totp is needed only once an authenticator app is used, so iam builds without it.
     */
    private function otp(): OtpFactory
    {
        return $this->otp ?? new OtpFactory();
    }

    private function issuer(): string
    {
        return $this->config === null ? '' : $this->config->issuer;
    }
}
