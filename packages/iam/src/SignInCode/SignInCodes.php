<?php

declare(strict_types=1);

/**
 * The code a person is sent to finish a sign-in, such as one from a browser not seen before.
 * A code belongs to the one waiting sign-in it was sent for, works once, and is never kept:
 * it is made from the id of its row with the application's key. Answers are counted for the
 * identity itself, from anywhere, in a window and in a day.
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
use PHPdot\Iam\SignInCode\Contract\CodeDeliveryInterface;
use PHPdot\Iam\SignInCode\Contract\SignInCodeStoreInterface;
use PHPdot\RateLimit\RateLimiter;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use SensitiveParameter;
use Throwable;

#[Scoped]
final readonly class SignInCodes
{
    public const string FACTOR = 'device';

    public const string PURPOSE = 'iam.signin-code';

    private const int DAY = 86400;

    /**
     * @param SignInCodeStoreInterface $store
     * @param CodeDeliveryInterface $delivery
     * @param SignerInterface $signer Makes a code from the id of its row
     * @param RateLimiter $limiter Counts answers for the identity
     * @param ClockInterface $clock
     * @param IamConfig $config
     * @param ContainerInterface|null $container Asked for a tracer when one is bound
     */
    public function __construct(
        private SignInCodeStoreInterface $store,
        private CodeDeliveryInterface $delivery,
        private SignerInterface $signer,
        private RateLimiter $limiter,
        private ClockInterface $clock,
        private IamConfig $config,
        private ContainerInterface|null $container,
    ) {}

    /**
     * Has a fresh code sent for the waiting sign-in; sending again is the same call. The delivery
     * is given the code's id, never the code. Once it takes it every earlier code of the identity
     * ends; one sent later meanwhile stays. When it does not, the fresh one is dropped and an earlier one stays good.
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
            $this->store->drop($code, $now);
            $this->tracer()?->channel('security')->notice('signin.code_held', ['identity_id' => $id]);

            return false;
        }

        $this->store->keepOnly($id, $type, $code, $now);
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
        $code = $id === '' ? null : $this->store->waiting($id, $type, $now);

        if ($code === null || !hash_equals($code['marker'], hash('sha256', self::marker($waiting)))) {
            $this->refused($id, 'no_code_for_this_sign_in');

            return null;
        }

        $window = self::counter('window', $id, $type);
        $day = self::counter('day', $id, $type);

        if (!$this->limiter->spend($day, $this->config->signInCodeDailyAttempts, self::DAY) || !$this->limiter->spend($window, $this->config->signInCodeAttempts, $this->config->signInCodeSeconds)) {
            $this->refused($id, 'closed');

            return null;
        }

        if (!hash_equals($this->code($code['id']), preg_replace('/[\s-]+/', '', $typed) ?? '')) {
            $this->refused($id, 'wrong_code');

            return false;
        }

        if (!$this->store->spend($id, $type, $code['id'], $now)) {
            $this->refused($id, 'code_spent');

            return null;
        }

        $this->limiter->refund($window);
        $this->limiter->refund($day);

        return true;
    }

    /**
     * @return int Answers the identity may still give in the window
     */
    public function left(string $identityId, string $identityType): int
    {
        return max(0, $this->config->signInCodeAttempts - $this->limiter->used(self::counter('window', $identityId, $identityType)));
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

    private static function id(PendingAuth $waiting): string
    {
        return (string) ($waiting->identity->id() ?? '');
    }

    /**
     * What names one waiting sign-in: who it is for and the moment it began.
     */
    private static function marker(PendingAuth $waiting): string
    {
        return $waiting->identity->type() . "\0" . self::id($waiting) . "\0" . sprintf('%.6F', $waiting->began);
    }

    private static function counter(string $span, string $identityId, string $identityType): string
    {
        return 'signin_code.' . $span . ':' . hash('sha256', $identityType . "\0" . $identityId);
    }
}
