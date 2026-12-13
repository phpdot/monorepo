<?php

declare(strict_types=1);

/**
 * The code a person is sent to finish a sign-in, such as one from a browser not seen before.
 * A code belongs to the one waiting sign-in it was sent for, works once, and is never kept:
 * it is made from the id of its row with the application's key. Answers and sends are counted
 * for the identity on each device, answers in a window and in a day: whoever spends them from
 * their own device never holds back the owner's.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SignInCode;

use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Crypt\SignerInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Security\Secret;
use PHPdot\Iam\Authentication\PendingAuth;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\DeviceScope;
use PHPdot\Iam\SignInCode\Contract\CodeDeliveryInterface;
use PHPdot\Iam\SignInCode\Contract\SignInCodeStoreInterface;
use PHPdot\RateLimit\RateLimiter;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use SensitiveParameter;
use Symfony\Component\Clock\NativeClock;
use Throwable;

#[Scoped]
final readonly class SignInCodes
{
    public const string FACTOR = 'device';

    public const string PURPOSE = 'iam.signin-code';

    /**
     * The attribute that names the device a sign-in began on: give the request's device id to the engine with the
     * password, `[SignInCodes::DEVICE => $deviceScope->current()->id]`. A sign-in without one is sent no code.
     */
    public const string DEVICE = 'device_id';

    private const int DAY = 86400;

    /**
     * @param SignInCodeStoreInterface $store
     * @param CodeDeliveryInterface $delivery
     * @param SignerInterface $signer Makes a code from the id of its row
     * @param RateLimiter $limiter Counts answers for the identity
     * @param IamConfig $config
     * @param DeviceScope $device The device the sends are counted on
     * @param ContainerInterface|null $container Asked for a tracer when one is bound
     * @param ClockInterface $clock
     */
    public function __construct(
        private SignInCodeStoreInterface $store,
        private CodeDeliveryInterface $delivery,
        private SignerInterface $signer,
        private RateLimiter $limiter,
        private IamConfig $config,
        private DeviceScope $device,
        private ContainerInterface|null $container,
        private ClockInterface $clock = new NativeClock(),
    ) {}

    /**
     * Has a fresh code sent for the waiting sign-in; sending again is the same call. The delivery
     * is given the code's id, never the code. Once it takes it every earlier code of this sign-in
     * ends; one sent later meanwhile stays, and the codes of the identity's other sign-ins are left alone. When it does not, the fresh one is dropped and an earlier one stays good.
     * A send too soon after the last on this device, or past the day's on it, is held: wait() says for how long.
     *
     * @return bool Whether the delivery took the code
     */
    public function send(PendingAuth $waiting): bool
    {
        $id = self::id($waiting);

        if ($id === '') {
            return false;
        }

        $type = $waiting->identity->type();
        $device = $this->device($waiting);

        if ($device === null) {
            $this->refused($id, $this->device->current() === null ? 'no_device' : 'other_device');

            return false;
        }

        $gap = $this->sends('gap', $id, $type, $device);
        $day = $this->sends('day', $id, $type, $device);

        if (!$this->spendSend($gap, $day)) {
            $this->refused($id, 'send_held');

            return false;
        }

        $moment = $this->clock->now();
        $now = $moment->getTimestamp();
        $code = $this->store->issue($id, $type, self::marker($waiting), $now + $this->config->signInCodeSeconds, (int) $moment->format('Uu'));

        try {
            $delivered = $this->delivery->deliver($id, $type, $code, $this->config->signInCodeSeconds);
        } catch (Throwable $failure) {
            $this->tracer()?->channel('security')->error('signin.code_delivery_failed', ['identity_id' => $id, 'reason' => $failure::class]);
            $delivered = false;
        }

        if (!$delivered) {
            $this->limiter->refund($gap);
            $this->limiter->refund($day);
            $this->store->drop($code, $now);
            $this->tracer()?->channel('security')->notice('signin.code_held', ['identity_id' => $id]);

            return false;
        }

        $this->store->keepOnly($id, $type, self::marker($waiting), $code, $now);
        $this->tracer()?->channel('security')->info('signin.code_sent', ['identity_id' => $id]);

        return true;
    }

    /**
     * The code itself, as the person will type it, for whatever writes the message to them.
     *
     * @return Secret|null Null when the code is not the identity's, or can no longer be used: nothing is to be sent
     */
    public function reveal(string $identityId, string $identityType, string $codeId): Secret|null
    {
        return $this->store->lives($identityId, $identityType, $codeId, $this->clock->now()->getTimestamp())
            ? new Secret($this->code($codeId))
            : null;
    }

    /**
     * Judges an answer for the waiting sign-in. It is counted before it is read, and given
     * back when it is right.
     *
     * @return bool|null True when it is right; false when it is wrong; null when it was not read: no code waits
     *                   for this sign-in, a later sign-in took its place, or too many answers came before it
     */
    public function answer(PendingAuth $waiting, #[SensitiveParameter] string $typed): bool|null
    {
        $id = self::id($waiting);
        $type = $waiting->identity->type();
        $now = $this->clock->now()->getTimestamp();

        $device = $this->device($waiting);

        if ($device === null) {
            $this->refused($id, 'other_device');

            return null;
        }

        $code = $id === '' ? null : $this->store->waiting($id, $type, self::marker($waiting), $now);

        if ($code === null) {
            $this->refused($id, 'no_code_for_this_sign_in');

            return null;
        }

        $window = self::counter('window', $id, $type, $device);
        $day = self::counter('day', $id, $type, $device);

        if (!$this->limiter->spend($day, $this->config->signInCodeDailyAttempts, self::DAY) || !$this->limiter->spend($window, $this->config->signInCodeAttempts, $this->config->signInCodeSeconds)) {
            $this->refused($id, 'closed');

            return null;
        }

        if (!hash_equals($this->code($code), preg_replace('/[\s-]+/', '', $typed) ?? '')) {
            $this->refused($id, 'wrong_code');

            return false;
        }

        if (!$this->store->spend($id, $type, $code, $now)) {
            $this->refused($id, 'code_spent');

            return null;
        }

        $this->limiter->refund($window);
        $this->limiter->refund($day);

        return true;
    }

    /**
     * Whether this request comes from the device the waiting sign-in began on. When it does not, nothing is sent or
     * read for it here: the browser signs in again.
     */
    public function isOnItsDevice(PendingAuth $waiting): bool
    {
        return $this->device($waiting) !== null;
    }

    /**
     * How long until another code may be sent to the identity on this device.
     *
     * @return int Seconds; 0 when one may be sent now
     */
    public function wait(string $identityId, string $identityType): int
    {
        $device = $this->device->current()->id ?? '';
        $gap = $this->sends('gap', $identityId, $identityType, $device);
        $day = $this->sends('day', $identityId, $identityType, $device);

        return max(
            $this->limiter->used($gap) >= 1 ? $this->limiter->left($gap) : 0,
            $this->limiter->used($day) >= $this->config->signInCodeDailySends ? $this->limiter->left($day) : 0,
        );
    }

    /**
     * @return int Answers the identity may still give in the window on this device
     */
    public function left(string $identityId, string $identityType): int
    {
        return max(0, $this->config->signInCodeAttempts - $this->limiter->used(self::counter('window', $identityId, $identityType, $this->device->current()->id ?? '')));
    }

    /**
     * Six digits made from the row's id; nothing a stolen table gives back.
     */
    private function code(string $codeId): string
    {
        $mac = $this->signer->mac('signin-code:' . $codeId, self::PURPOSE);
        $number = (ord($mac[0] ?? "\0") << 24 | ord($mac[1] ?? "\0") << 16 | ord($mac[2] ?? "\0") << 8 | ord($mac[3] ?? "\0")) & 0x7FFFFFFF;

        return str_pad((string) ($number % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    private function refused(string $identityId, string $reason): void
    {
        $this->tracer()?->channel('security')->notice('signin.code_refused', ['identity_id' => $identityId, 'reason' => $reason]);
    }

    private function tracer(): TracerInterface|null
    {
        $tracer = $this->container !== null && $this->container->has(TracerInterface::class) ? $this->container->get(TracerInterface::class) : null;

        return $tracer instanceof TracerInterface ? $tracer : null;
    }

    /**
     * Both turns or none. The limiter counts a refused spend too, so a held send gives back what it took: holding
     * a send never makes the wait longer.
     */
    private function spendSend(string $gap, string $day): bool
    {
        $spaced = $this->config->signInCodeResendSeconds > 0;

        if ($spaced && !$this->limiter->spend($gap, 1, $this->config->signInCodeResendSeconds)) {
            $this->limiter->refund($gap);

            return false;
        }

        if (!$this->limiter->spend($day, $this->config->signInCodeDailySends, self::DAY)) {
            $this->limiter->refund($day);

            if ($spaced) {
                $this->limiter->refund($gap);
            }

            return false;
        }

        return true;
    }

    /**
     * The counter of sends to one identity on one device.
     */
    private function sends(string $span, string $identityId, string $identityType, string $device): string
    {
        return 'signin_code.send_' . $span . ':' . hash('sha256', $identityType . "\0" . $identityId . "\0" . $device);
    }

    /**
     * The device the waiting sign-in began on, when this request comes from it; null otherwise. A sign-in is sent
     * codes and answers them only on its own device, so a browser that drops its device cookie is not a new device
     * with sends of its own: it must prove the password again.
     */
    private function device(PendingAuth $waiting): string|null
    {
        $began = $waiting->attributes[self::DEVICE] ?? null;

        return is_string($began) && $began !== '' && $began === ($this->device->current()->id ?? null) ? $began : null;
    }

    private static function id(PendingAuth $waiting): string
    {
        return (string) ($waiting->identity->id() ?? '');
    }

    /**
     * What names one waiting sign-in: who it is for, the moment it began and the device it began on.
     */
    private static function marker(PendingAuth $waiting): string
    {
        $device = $waiting->attributes[self::DEVICE] ?? null;

        return $waiting->identity->type() . "\0" . self::id($waiting) . "\0" . sprintf('%.6F', $waiting->began) . "\0" . (is_string($device) ? $device : '');
    }

    /**
     * The counter of answers for one identity on one device: wrong answers from a stranger's device never close
     * the owner's.
     */
    private static function counter(string $span, string $identityId, string $identityType, string $device): string
    {
        return 'signin_code.' . $span . ':' . hash('sha256', $identityType . "\0" . $identityId . "\0" . $device);
    }
}
