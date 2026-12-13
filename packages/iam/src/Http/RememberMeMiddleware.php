<?php

declare(strict_types=1);

/**
 * Signs a remembered browser back in when its session has ended, and replaces its cookie with a fresh one. A cookie that comes back long after it was spent is a copy: its device is signed out. Runs after the device is known and before the identity is read.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Http;

use DateTimeInterface;
use PHPdot\Contracts\Crypt\SignerInterface;
use PHPdot\Contracts\Database\TransactionInterface;
use PHPdot\Contracts\Event\Envelope;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\Device;
use PHPdot\Iam\Devices\DeviceCookie;
use PHPdot\Iam\Devices\DeviceScope;
use PHPdot\Iam\Devices\SignedInDevices;
use PHPdot\Iam\Identities\Actor;
use PHPdot\Iam\Identities\Types\GuestIdentity;
use PHPdot\Iam\Remember\Contract\RememberedSignInInterface;
use PHPdot\Iam\Remember\Event\RememberTokenReused;
use PHPdot\Iam\Remember\Redemption;
use PHPdot\Iam\Remember\RememberMe;
use PHPdot\Routing\Router;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Clock\NativeClock;

final readonly class RememberMeMiddleware implements MiddlewareInterface
{
    /**
     * @param RememberedSignInInterface $signIn
     * @param RememberMe $remember
     * @param SignedInDevices $devices
     * @param DeviceScope $scope
     * @param SignerInterface $signer
     * @param ResponseFactoryInterface $responses
     * @param IamConfig $config
     * @param ContainerInterface $container Asked for the router when a sign-out is answered, and for a tracer, an event dispatcher and a transaction when they are bound
     * @param ClockInterface $clock
     */
    public function __construct(
        private RememberedSignInInterface $signIn,
        private RememberMe $remember,
        private SignedInDevices $devices,
        private DeviceScope $scope,
        private SignerInterface $signer,
        private ResponseFactoryInterface $responses,
        private IamConfig $config,
        private ContainerInterface $container,
        private ClockInterface $clock = new NativeClock(),
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $name = $this->config->rememberCookie;
        $cookie = $request->getCookieParams()[$name] ?? null;
        $cookie = is_string($cookie) ? $cookie : '';
        $session = $this->signIn->current();

        $this->scope->acting($session, null);

        if ($cookie === '' || $session !== null) {
            $held = $cookie === '' ? null : $this->remember->proved($cookie);

            return $this->signedIn($cookie, $held, $handler->handle($request));
        }

        if ($this->signingOut($request)) {
            $this->remember->end($cookie);
            $this->tracer()?->channel('security')->info('signout.remembered_device_ended');

            return SetCookies::with($this->responses->createResponse(303)->withHeader('Location', $this->router()->url($this->config->signInRoute)), $this->remember->clearing());
        }

        $remembered = $this->redeemed($cookie);

        $here = $this->scope->current();

        if ($remembered !== null && !$remembered->copied && $here !== null) {
            $this->scope->set(new Device($remembered->deviceId, $here->ip, $here->agent, $here->city, $here->country));
        }

        $entered = $remembered === null || $remembered->copied ? null : $this->signIn->reenter($remembered);

        if ($remembered !== null && $entered === null) {
            $this->remember->end($cookie);
        }

        if ($entered !== null) {
            $this->scope->acting($entered, null);
        }

        if ($entered === null) {
            $this->tracer()?->channel('security')->notice('remember.refused', [
                'reason' => match (true) {
                    $remembered === null => 'cookie_not_alive',
                    $remembered->copied => 'cookie_copied',
                    default => 'person_not_admitted',
                },
                'identity_id' => $remembered?->identityId,
            ]);
        }

        $response = $handler->handle($request);

        if (SetCookies::sets($response, $name)) {
            return $response;
        }

        if ($entered === null) {
            return SetCookies::with($response, $this->remember->clearing());
        }

        if ($remembered->repeat) {
            return $response;
        }

        $next = $this->remember->issue($remembered->identityId, $remembered->identityType, $remembered->deviceId, $entered);

        if ($next === null) {
            return SetCookies::with($response, $this->remember->clearing());
        }

        return SetCookies::with(
            SetCookies::with($response, $this->remember->header($next)),
            DeviceCookie::header($this->signer, $this->config, $remembered->deviceId),
        );
    }

    /**
     * A signed-in browser keeps its cookie as it is, unless the request asked for it to be
     * replaced — after the tokens of the person's other devices were revoked. What the cookie
     * proves is read before the request runs, as the request may revoke it with the rest.
     */
    private function signedIn(string $cookie, Redemption|null $held, ResponseInterface $response): ResponseInterface
    {
        if (!$this->scope->renewing() || $cookie === '' || SetCookies::sets($response, $this->config->rememberCookie)) {
            return $response;
        }

        $renewed = $held === null ? null : $this->remember->replace($held, $this->scope->session());

        return SetCookies::with($response, $renewed === null ? $this->remember->clearing() : $this->remember->header($renewed));
    }

    /**
     * A sign-out posted by the site's own page, from a browser whose session has already
     * ended: it must not be signed back in only to be signed out.
     */
    private function signingOut(ServerRequestInterface $request): bool
    {
        return $this->config->signOutRoute !== ''
            && $request->getMethod() === 'POST'
            && in_array($request->getHeaderLine('Sec-Fetch-Site'), ['', 'same-origin'], true)
            && $request->getUri()->getPath() === (string) parse_url($this->router()->url($this->config->signOutRoute), PHP_URL_PATH);
    }

    /**
     * Spends the cookie and, when it is a copy, signs its device out and raises the alarm —
     * together: no application service stands above a middleware to wrap them, so when a
     * transaction is bound they are one unit here, and an alarm that cannot be recorded leaves
     * the device, and the cookie, as they were.
     */
    private function redeemed(#[SensitiveParameter] string $cookie): Redemption|null
    {
        $unit = $this->container->has(TransactionInterface::class) ? $this->container->get(TransactionInterface::class) : null;

        $work = function () use ($cookie): Redemption|null {
            $remembered = $this->remember->redeem($cookie);

            if ($remembered !== null && $remembered->copied) {
                $this->copied($remembered);
            }

            return $remembered;
        };

        return $unit instanceof TransactionInterface ? $unit->transaction($work) : $work();
    }

    private function copied(Redemption $remembered): void
    {
        $this->devices->signOut($remembered->identityId, $remembered->identityType, $remembered->deviceId, 'remember_token_reused');

        $this->tracer()?->channel('security')->warning('remember.token_reused', ['identity_id' => $remembered->identityId]);

        $events = $this->container->has(EventDispatcherInterface::class) ? $this->container->get(EventDispatcherInterface::class) : null;

        if ($events instanceof EventDispatcherInterface) {
            $events->dispatch(new RememberTokenReused($this->envelope(), $remembered->identityId, $remembered->identityType, $remembered->deviceId));
        }
    }

    /**
     * Sealed here and not by the bound factory: this runs before anything said who is asking, and
     * whoever brings a copied cookie is the guest.
     */
    private function envelope(): Envelope
    {
        return Envelope::seal(
            $this->clock->now()->format(DateTimeInterface::ATOM),
            null,
            Actor::key(new GuestIdentity()),
            $this->tracer()?->context()->toTraceparent() ?? '',
        );
    }

    private function router(): Router
    {
        $router = $this->container->get(Router::class);

        if (!$router instanceof Router) {
            throw new RuntimeException('The container did not yield the router.');
        }

        return $router;
    }

    private function tracer(): TracerInterface|null
    {
        $tracer = $this->container->has(TracerInterface::class) ? $this->container->get(TracerInterface::class) : null;

        return $tracer instanceof TracerInterface ? $tracer : null;
    }
}
