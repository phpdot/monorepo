<?php

declare(strict_types=1);

/**
 * What a browser was last asked to prove with a passkey: for what, and for whom. One is kept
 * per session, a later ask replaces it, and it is given out once — so an answer stands only
 * for the question this browser was asked last, about the person it was asked about.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Passkeys;

use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Session\SessionInterface;
use PHPdot\WebAuthn\WebauthnConfig;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Symfony\Component\Clock\NativeClock;

#[Scoped]
final readonly class PasskeyChallenges
{
    public const string ADD = 'add';

    public const string SIGN_IN = 'signin';

    public const string SECOND = 'second';

    private const string KEY = '_iam.passkey.asked';

    public function __construct(
        private SessionInterface $session,
        private WebauthnConfig $config,
        private ClockInterface $clock = new NativeClock(),
    ) {}

    /**
     * @param string $options The options the browser is given, as phpdot/webauthn made them
     */
    public function keep(string $purpose, string|null $identityId, string|null $identityType, string $options): void
    {
        $asked = json_decode($options, true);

        $this->session->set(self::KEY, [
            'purpose' => $purpose,
            'id' => $identityId,
            'type' => $identityType,
            'challenge' => is_array($asked) && is_string($asked['challenge'] ?? null) ? rtrim($asked['challenge'], '=') : '',
            'expires' => $this->clock->now()->getTimestamp() + $this->config->ceremonyTtl,
        ]);
    }

    /**
     * @return array{id: string|null, type: string|null, challenge: string}|null What was asked for this purpose; whatever was kept is gone either way
     */
    public function take(string $purpose): array|null
    {
        $kept = $this->session->get(self::KEY);
        $this->session->remove(self::KEY);

        if (!is_array($kept) || ($kept['purpose'] ?? null) !== $purpose) {
            return null;
        }

        $challenge = $kept['challenge'] ?? null;
        $expires = $kept['expires'] ?? null;
        $id = $kept['id'] ?? null;
        $type = $kept['type'] ?? null;

        if (!is_string($challenge) || $challenge === '' || !is_int($expires) || $expires < $this->clock->now()->getTimestamp()) {
            return null;
        }

        return ['id' => is_string($id) ? $id : null, 'type' => is_string($type) ? $type : null, 'challenge' => $challenge];
    }

    /**
     * @return string The challenge an answer says it answers; empty when it says none
     */
    public static function answered(#[SensitiveParameter] string $answer): string
    {
        $credential = json_decode($answer, true);
        $response = is_array($credential) ? ($credential['response'] ?? null) : null;
        $data = is_array($response) && is_string($response['clientDataJSON'] ?? null) ? base64_decode(strtr($response['clientDataJSON'], '-_', '+/'), true) : false;
        $client = is_string($data) ? json_decode($data, true) : null;

        return is_array($client) && is_string($client['challenge'] ?? null) ? rtrim($client['challenge'], '=') : '';
    }
}
