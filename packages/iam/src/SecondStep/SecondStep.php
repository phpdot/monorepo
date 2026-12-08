<?php

declare(strict_types=1);

/**
 * The second step of an identity: turning an authenticator app on and off, its passkeys, its
 * backup codes, and judging an answer. Wrong answers are counted for the identity itself, from anywhere:
 * past the mark no answer is read until the window runs out, the right one included.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SecondStep;

use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Crypt\CipherInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Security\Secret;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\DeviceScope;
use PHPdot\Iam\Devices\SignedInDevices;
use PHPdot\Iam\Passkeys\Contract\PasskeyStoreInterface;
use PHPdot\Iam\Passkeys\Passkeys;
use PHPdot\Iam\SecondStep\Contract\OtherWaysInInterface;
use PHPdot\Iam\SecondStep\Contract\SecondFactorStoreInterface;
use PHPdot\Iam\SecondStep\Event\SecondStepChanged;
use PHPdot\Iam\SecondStep\Event\SecondStepClosed;
use PHPdot\RateLimit\RateLimiter;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use SensitiveParameter;
use Throwable;

#[Scoped]
final readonly class SecondStep
{
    public const string APP = 'totp';

    public const string BACKUP = 'backup';

    public const string PASSKEY = 'passkey';

    /**
     * @param SecondFactorStoreInterface $store
     * @param PasskeyStoreInterface $passkeys Counted here; proven through Passkeys, asked from the container when a passkey is used
     * @param AuthenticatorApp $app
     * @param BackupCodes $backups
     * @param CipherInterface $cipher Seals an app's secret for its owner alone
     * @param RateLimiter $limiter Counts wrong answers for the identity
     * @param SignedInDevices $devices
     * @param DeviceScope $scope
     * @param ClockInterface $clock
     * @param IamConfig $config
     * @param ContainerInterface|null $container Asked for a tracer, an event dispatcher, Passkeys and OtherWaysInInterface when they are bound
     */
    public function __construct(
        private SecondFactorStoreInterface $store,
        private PasskeyStoreInterface $passkeys,
        private AuthenticatorApp $app,
        private BackupCodes $backups,
        private CipherInterface $cipher,
        private RateLimiter $limiter,
        private SignedInDevices $devices,
        private DeviceScope $scope,
        private ClockInterface $clock,
        private IamConfig $config,
        private ContainerInterface|null $container,
    ) {}

    public function state(string $identityId, string $identityType): SecondStepState
    {
        return $this->store->state($identityId, $identityType)->holding($this->passkeys->count($identityId, $identityType));
    }

    public function on(string $identityId, string $identityType): bool
    {
        return $this->state($identityId, $identityType)->on();
    }

    /**
     * Begins turning an app on: a fresh secret is kept sealed, waiting for its first code.
     * Beginning again makes a new secret.
     *
     * @return bool False when an app is already on
     */
    public function begin(string $identityId, string $identityType): bool
    {
        $began = $this->store->begin($identityId, $identityType, $this->cipher->encrypt($this->app->secret(), self::purpose($identityId)), $this->now());

        if (!$began) {
            $this->refused($identityId, 'app_already_on');
        }

        return $began;
    }

    /**
     * The secret of the app waiting for its first code, to show its owner.
     */
    public function waiting(string $identityId, string $identityType): Secret|null
    {
        $secret = $this->secret($identityId, $identityType, false);

        return $secret === null ? null : new Secret($secret);
    }

    /**
     * The address the waiting app is scanned from.
     *
     * @param string $account How the app labels the account
     */
    public function address(string $identityId, string $identityType, string $account): Secret|null
    {
        $secret = $this->secret($identityId, $identityType, false);
        $address = $secret === null ? '' : $this->app->address($secret, $account);

        return $address === '' ? null : new Secret($address);
    }

    /**
     * Turns the waiting app on with its first code. When that turns the second step on, every
     * other device is signed out and a fresh batch of backup codes is returned, to be shown once.
     *
     * @return list<Secret>|null The backup codes; null when the code is wrong or nothing waits
     */
    public function turnOn(string $identityId, string $identityType, #[SensitiveParameter] string $code): array|null
    {
        $now = $this->now();
        $secret = $this->secret($identityId, $identityType, false);
        $step = $secret === null ? null : $this->app->step($secret, $code, $now);
        $first = !$this->on($identityId, $identityType);

        if ($step === null || !$this->store->take($identityId, $identityType, $step, true, $now)) {
            $this->refused($identityId, $secret === null ? 'nothing_waiting' : 'wrong_first_code');

            return null;
        }

        $codes = $first ? $this->fresh($identityId, $identityType, $now) : [];

        if ($first) {
            $this->alone($identityId, $identityType, 'second_step_on');
        }

        $this->tracer()?->channel('auth')->info('second_step.app_on', ['identity_id' => $identityId]);
        $this->announce($identityId, $identityType, SecondStepChanged::ON);

        return $codes;
    }

    /**
     * Ends the backup codes and makes a fresh batch, to be shown once.
     *
     * @return list<Secret>|null Null when the second step is off
     */
    public function newCodes(string $identityId, string $identityType): array|null
    {
        if (!$this->on($identityId, $identityType)) {
            $this->refused($identityId, 'second_step_off');

            return null;
        }

        $codes = $this->fresh($identityId, $identityType, $this->now());

        $this->tracer()?->channel('auth')->info('second_step.new_codes', ['identity_id' => $identityId]);
        $this->announce($identityId, $identityType, SecondStepChanged::NEW_CODES);

        return $codes;
    }

    /**
     * Removes the app, on or waiting. When that turns the second step off, the backup codes
     * end and every other device is signed out.
     *
     * @return bool|null Whether the second step is now off; null when there was no app
     */
    public function removeApp(string $identityId, string $identityType): bool|null
    {
        $now = $this->now();
        $was = $this->on($identityId, $identityType);

        if (!$this->store->remove($identityId, $identityType, $now)) {
            $this->refused($identityId, 'no_app');

            return null;
        }

        $off = $was && !$this->on($identityId, $identityType);

        if ($off) {
            $this->store->revokeCodes($identityId, $identityType, $now);
            $this->alone($identityId, $identityType, 'second_step_off');
            $this->announce($identityId, $identityType, SecondStepChanged::OFF);
        }

        $this->tracer()?->channel('auth')->info('second_step.app_removed', ['identity_id' => $identityId]);

        return $off;
    }

    /**
     * Keeps the passkey a browser made from the last Passkeys::offer(). Backup codes come with
     * it when the identity has none. When it turns the second step on, every other device is
     * signed out.
     *
     * @param string $name What the person calls it
     *
     * @return array{id: string, codes: list<Secret>}|null The passkey's id and any fresh backup codes; null when the answer does not stand
     */
    public function addPasskey(string $identityId, string $identityType, #[SensitiveParameter] string $answer, string $name = ''): array|null
    {
        $first = !$this->on($identityId, $identityType);
        $id = $this->passkeyService()?->add($identityId, $identityType, $answer, $name);

        if ($id === null) {
            $this->refused($identityId, 'passkey_not_added');

            return null;
        }

        $codes = $this->store->state($identityId, $identityType)->codes === 0 ? $this->fresh($identityId, $identityType, $this->now()) : [];

        if ($first) {
            $this->alone($identityId, $identityType, 'second_step_on');
        }

        $this->announce($identityId, $identityType, SecondStepChanged::PASSKEY_ADDED);

        return ['id' => $id, 'codes' => $codes];
    }

    /**
     * Removes a passkey, unless it is the identity's last way in. When nothing is left for the
     * second step, the backup codes end and every other device is signed out.
     */
    public function removePasskey(string $identityId, string $identityType, string $passkeyId): PasskeyRemoval
    {
        $now = $this->now();
        $others = $this->container !== null && $this->container->has(OtherWaysInInterface::class) ? $this->container->get(OtherWaysInInterface::class) : null;
        $leaveOne = $others instanceof OtherWaysInInterface && !$others->has($identityId, $identityType);
        $removed = $this->passkeys->remove($identityId, $identityType, $passkeyId, $now, $leaveOne);

        if ($removed !== true) {
            $this->refused($identityId, $removed === null ? 'last_way_in' : 'no_such_passkey');

            return $removed === null ? PasskeyRemoval::LastWayIn : PasskeyRemoval::NoSuchPasskey;
        }

        $this->tracer()?->channel('auth')->info('second_step.passkey_removed', ['identity_id' => $identityId]);

        if ($this->on($identityId, $identityType)) {
            $this->announce($identityId, $identityType, SecondStepChanged::PASSKEY_REMOVED);

            return PasskeyRemoval::Removed;
        }

        $this->store->revokeCodes($identityId, $identityType, $now);
        $this->alone($identityId, $identityType, 'second_step_off');
        $this->announce($identityId, $identityType, SecondStepChanged::OFF);

        return PasskeyRemoval::TurnedOff;
    }

    /**
     * Judges one answer. It is counted before it is read and given back when it is right, so
     * answers racing each other cannot get past the mark.
     *
     * @param string $kind SecondStep::APP, SecondStep::BACKUP or SecondStep::PASSKEY
     * @param string $code The code, or for a passkey the browser's answer to the last Passkeys::ask() for the identity
     * @param bool $confirming Whether a signed-in identity is confirming an action, not signing in
     */
    public function answer(string $identityId, string $identityType, string $kind, #[SensitiveParameter] string $code, bool $confirming = false): SecondStepAnswer
    {
        $kind = in_array($kind, [self::BACKUP, self::PASSKEY], true) ? $kind : self::APP;
        $counter = self::counter($identityId, $identityType);

        if (!$this->limiter->spend($counter, $this->config->secondStepAttempts, $this->config->secondStepSeconds)) {
            $this->refused($identityId, 'closed');

            return SecondStepAnswer::closed($kind);
        }

        $now = $this->now();
        $right = match ($kind) {
            self::BACKUP => $this->spent($identityId, $identityType, $code, $now),
            self::PASSKEY => $this->proven($identityId, $identityType, $code),
            default => $this->stepped($identityId, $identityType, $code, $now),
        };

        if ($right) {
            $this->limiter->refund($counter);

            return SecondStepAnswer::right($kind, $this->left($identityId, $identityType));
        }

        $left = $this->left($identityId, $identityType);

        if ($left === 0) {
            $this->tracer()?->channel('auth')->warning('second_step.closed', ['identity_id' => $identityId, 'kind' => $kind, 'confirming' => $confirming]);
            $this->dispatch(new SecondStepClosed($identityId, $identityType, $kind, $confirming));
        }

        $this->refused($identityId, 'wrong_' . $kind);

        return SecondStepAnswer::wrong($kind, $left);
    }

    /**
     * @return int Wrong answers the identity may still give in the window
     */
    public function left(string $identityId, string $identityType): int
    {
        return max(0, $this->config->secondStepAttempts - $this->limiter->used(self::counter($identityId, $identityType)));
    }

    private function stepped(string $identityId, string $identityType, #[SensitiveParameter] string $code, int $now): bool
    {
        $secret = $this->secret($identityId, $identityType, true);
        $step = $secret === null ? null : $this->app->step($secret, $code, $now);

        return $step !== null && $this->store->take($identityId, $identityType, $step, false, $now);
    }

    private function proven(string $identityId, string $identityType, #[SensitiveParameter] string $answer): bool
    {
        $proven = $this->passkeyService()?->prove($identityId, $identityType, $answer);

        return $proven !== null && $proven['id'] === $identityId && $proven['type'] === $identityType;
    }

    private function passkeyService(): Passkeys|null
    {
        if ($this->container === null || !$this->container->has(Passkeys::class)) {
            return null;
        }

        try {
            $service = $this->container->get(Passkeys::class);
        } catch (ContainerExceptionInterface $unbuildable) {
            $this->tracer()?->channel('auth')->error('second_step.passkeys_unavailable', ['reason' => $unbuildable::class]);

            return null;
        }

        return $service instanceof Passkeys ? $service : null;
    }

    private function spent(string $identityId, string $identityType, #[SensitiveParameter] string $code, int $now): bool
    {
        $found = null;

        foreach ($this->store->liveCodes($identityId, $identityType) as $id => $kept) {
            if ($this->backups->matches($code, $kept)) {
                $found ??= $id;
            }
        }

        if ($found === null || !$this->store->spendCode($found, $now)) {
            return false;
        }

        $this->tracer()?->channel('auth')->notice('second_step.backup_code_used', ['identity_id' => $identityId]);
        $this->announce($identityId, $identityType, SecondStepChanged::CODE_USED);

        return true;
    }

    private function secret(string $identityId, string $identityType, bool $confirmed): string|null
    {
        $sealed = $this->store->sealed($identityId, $identityType, $confirmed);

        if ($sealed === null) {
            return null;
        }

        try {
            return $this->cipher->decrypt($sealed, self::purpose($identityId));
        } catch (Throwable $failure) {
            $this->tracer()?->channel('auth')->error('second_step.secret_unreadable', ['identity_id' => $identityId, 'reason' => $failure::class]);

            return null;
        }
    }

    /**
     * @return list<Secret>
     */
    private function fresh(string $identityId, string $identityType, int $now): array
    {
        $codes = $this->backups->fresh();
        $this->store->replaceCodes($identityId, $identityType, array_map($this->backups->hash(...), $codes), $now);

        return array_map(static fn(string $code): Secret => new Secret($code), $codes);
    }

    /**
     * Signs every other device out and has this one's session renewed.
     */
    private function alone(string $identityId, string $identityType, string $reason): void
    {
        $this->devices->signOutAll($identityId, $identityType, $this->scope->session(), $this->scope->token(), $reason);
        $this->scope->renew();
    }

    private function announce(string $identityId, string $identityType, string $what): void
    {
        $this->dispatch(new SecondStepChanged($identityId, $identityType, $what, $this->store->state($identityId, $identityType)->codes));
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
            $this->tracer()?->channel('auth')->error('second_step.event_failed', ['event' => $event::class, 'reason' => $failure::class]);
        }
    }

    private function refused(string $identityId, string $reason): void
    {
        $this->tracer()?->channel('auth')->notice('second_step.refused', ['identity_id' => $identityId, 'reason' => $reason]);
    }

    private function tracer(): TracerInterface|null
    {
        $tracer = $this->container !== null && $this->container->has(TracerInterface::class) ? $this->container->get(TracerInterface::class) : null;

        return $tracer instanceof TracerInterface ? $tracer : null;
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    private static function purpose(string $identityId): string
    {
        return 'totp:' . $identityId;
    }

    private static function counter(string $identityId, string $identityType): string
    {
        return 'second_step.wrong:' . hash('sha256', $identityType . "\0" . $identityId);
    }
}
