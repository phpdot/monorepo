<?php

declare(strict_types=1);

/**
 * A person's passkeys: offered, added, asked for and proven. An answer stands only for what
 * this browser was asked last, and the person a passkey proves is the one who holds it in the
 * store — never the one an answer names.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Passkeys;

use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Iam\Passkeys\Contract\PasskeyStoreInterface;
use PHPdot\Iam\Passkeys\Event\PasskeyCounterWentBack;
use PHPdot\WebAuthn\Exception\CounterRegressedException;
use PHPdot\WebAuthn\Exception\DuplicateCredentialException;
use PHPdot\WebAuthn\Exception\WebauthnException;
use PHPdot\WebAuthn\WebauthnService;
use PHPdot\WebAuthn\WebauthnUser;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use SensitiveParameter;
use Throwable;

#[Scoped]
final readonly class Passkeys
{
    public const int NAME_LENGTH = 100;

    /**
     * @param PasskeyStoreInterface $store
     * @param WebauthnService $webauthn
     * @param PasskeyRecords $records The same one the WebAuthn service keeps its records in
     * @param PasskeyChallenges $challenges
     * @param ContainerInterface|null $container Asked for a tracer and an event dispatcher when they are bound
     */
    public function __construct(
        private PasskeyStoreInterface $store,
        private WebauthnService $webauthn,
        private PasskeyRecords $records,
        private PasskeyChallenges $challenges,
        private ContainerInterface|null $container,
    ) {}

    /**
     * @return list<HeldPasskey>
     */
    public function held(string $identityId, string $identityType): array
    {
        return $this->store->held($identityId, $identityType);
    }

    /**
     * What a browser needs to make a passkey for the identity.
     *
     * @param string $account The name the authenticator shows for the account
     * @param string $display The person's name, when there is one
     *
     * @return string|null The options, as JSON; null when the identity cannot hold a passkey
     */
    public function offer(string $identityId, string $identityType, string $account, string $display = ''): string|null
    {
        $handle = PasskeyRecords::handle($identityId, $identityType);

        if ($handle === null) {
            return $this->refused($identityId, 'identity_does_not_fit');
        }

        $options = $this->webauthn->beginRegistration(new WebauthnUser($handle, $account, $display));
        $this->challenges->keep(PasskeyChallenges::ADD, $identityId, $identityType, $options);

        return $options;
    }

    /**
     * Keeps the passkey a browser made from the last offer.
     *
     * @param string $name What the person calls it; a plain name when empty
     *
     * @return string|null The passkey's id; null when the answer does not stand
     */
    public function add(string $identityId, string $identityType, #[SensitiveParameter] string $answer, string $name = ''): string|null
    {
        $asked = $this->challenges->take(PasskeyChallenges::ADD);
        $handle = PasskeyRecords::handle($identityId, $identityType);

        if ($asked === null || $handle === null || $asked['id'] !== $identityId || $asked['type'] !== $identityType || !hash_equals($asked['challenge'], PasskeyChallenges::answered($answer))) {
            return $this->refused($identityId, $asked === null ? 'nothing_asked' : 'not_what_was_asked');
        }

        $this->records->adding($handle);

        try {
            $this->webauthn->finishRegistration(new WebauthnUser($handle, $identityId), $answer);
        } catch (DuplicateCredentialException) {
            return $this->refused($identityId, 'already_held');
        } catch (WebauthnException) {
            return $this->refused($identityId, 'answer_does_not_stand');
        } finally {
            $this->records->adding(null);
        }

        $kept = $this->store->found(self::credential($answer));

        if ($kept === null || $kept['identityId'] !== $identityId || $kept['identityType'] !== $identityType) {
            return $this->refused($identityId, 'not_kept');
        }

        $name = mb_substr(trim($name), 0, self::NAME_LENGTH);

        if ($name !== '') {
            $this->store->rename($identityId, $identityType, $kept['id'], $name);
        }

        $this->tracer()?->channel('auth')->info('passkey.added', ['identity_id' => $identityId]);

        return $kept['id'];
    }

    /**
     * What a browser needs to prove a passkey: any passkey when nobody is named, to sign in;
     * one of the named identity's, as the second step of its waiting sign-in.
     *
     * @return string The options, as JSON
     */
    public function ask(string|null $identityId = null, string|null $identityType = null): string
    {
        $handle = $identityId === null || $identityType === null ? null : PasskeyRecords::handle($identityId, $identityType);
        $named = $handle !== null;
        $options = $this->webauthn->beginAuthentication($handle);
        $this->challenges->keep($named ? PasskeyChallenges::SECOND : PasskeyChallenges::SIGN_IN, $named ? $identityId : null, $named ? $identityType : null, $options);

        return $options;
    }

    /**
     * Judges an answer to the last ask.
     *
     * @param string|null $identityId Whose passkey it must be; null when the ask named nobody
     *
     * @return array{id: string, type: string}|null Who the passkey proves; null when the answer does not stand
     */
    public function prove(string|null $identityId, string|null $identityType, #[SensitiveParameter] string $answer): array|null
    {
        $named = $identityId !== null && $identityType !== null;
        $asked = $this->challenges->take($named ? PasskeyChallenges::SECOND : PasskeyChallenges::SIGN_IN);
        $held = $this->store->found(self::credential($answer));
        $about = $held['identityId'] ?? $identityId;

        if ($asked === null || $asked['id'] !== ($named ? $identityId : null) || $asked['type'] !== ($named ? $identityType : null) || !hash_equals($asked['challenge'], PasskeyChallenges::answered($answer))) {
            return $this->refused($about, $asked === null ? 'nothing_asked' : 'not_what_was_asked');
        }

        if ($held === null || ($named && ($held['identityId'] !== $identityId || $held['identityType'] !== $identityType))) {
            return $this->refused($about, 'unknown_passkey');
        }

        try {
            $this->webauthn->finishAuthentication($answer);
        } catch (CounterRegressedException) {
            $this->dispatch(new PasskeyCounterWentBack($held['identityId'], $held['identityType'], $held['id']));

            return $this->refused($about, 'counter_went_back');
        } catch (WebauthnException) {
            return $this->refused($about, 'answer_does_not_stand');
        }

        $still = $this->store->found(self::credential($answer));

        if ($still === null || $still['id'] !== $held['id']) {
            return $this->refused($about, 'removed_meanwhile');
        }

        return ['id' => $held['identityId'], 'type' => $held['identityType']];
    }

    /**
     * @return bool False when the name is empty or too long, or the identity holds no such passkey
     */
    public function rename(string $identityId, string $identityType, string $passkeyId, string $name): bool
    {
        $name = trim($name);

        return $name !== '' && mb_strlen($name) <= self::NAME_LENGTH && $this->store->rename($identityId, $identityType, $passkeyId, $name);
    }

    private function refused(string|null $identityId, string $reason): null
    {
        $this->tracer()?->channel('auth')->notice('passkey.refused', ['identity_id' => $identityId, 'reason' => $reason]);

        return null;
    }

    private function dispatch(object $event): void
    {
        $events = $this->container !== null && $this->container->has(EventDispatcherInterface::class) ? $this->container->get(EventDispatcherInterface::class) : null;

        if (!$events instanceof EventDispatcherInterface) {
            return;
        }

        try {
            $events->dispatch($event);
        } catch (Throwable $failure) {
            $this->tracer()?->channel('auth')->error('passkey.event_failed', ['event' => $event::class, 'reason' => $failure::class]);
        }
    }

    private function tracer(): TracerInterface|null
    {
        $tracer = $this->container !== null && $this->container->has(TracerInterface::class) ? $this->container->get(TracerInterface::class) : null;

        return $tracer instanceof TracerInterface ? $tracer : null;
    }

    /**
     * The credential an answer is signed by. An answer that names another one names none.
     */
    private static function credential(#[SensitiveParameter] string $answer): string
    {
        $credential = json_decode($answer, true);
        $raw = is_array($credential) && is_string($credential['rawId'] ?? null) ? rtrim($credential['rawId'], '=') : '';
        $named = is_array($credential) && is_string($credential['id'] ?? null) ? rtrim($credential['id'], '=') : '';

        return $raw !== '' && hash_equals($raw, $named) ? $raw : '';
    }
}
