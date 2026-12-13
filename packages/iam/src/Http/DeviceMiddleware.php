<?php

declare(strict_types=1);

/**
 * Gives every browser a signed device cookie and puts the request's device — its id, address,
 * user agent and place — on the device scope.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Http;

use PHPdot\Contracts\Crypt\SignerInterface;
use PHPdot\Http\Config\HttpConfig;
use PHPdot\Http\Message\Request;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\Device;
use PHPdot\Iam\Devices\DeviceCookie;
use PHPdot\Iam\Devices\DeviceScope;
use PHPdot\Iam\Identities\IdentityContext;
use PHPdot\Iam\Identities\Request\WebRequestDetails;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class DeviceMiddleware implements MiddlewareInterface
{
    public function __construct(
        private DeviceScope $scope,
        private IdentityContext $context,
        private SignerInterface $signer,
        private IamConfig $config,
        private HttpConfig|null $http = null,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $name = $this->config->deviceCookie;
        $kept = $request->getCookieParams()[$name] ?? null;
        $known = is_string($kept) ? DeviceCookie::read($this->signer, $kept) : null;
        $device = $this->device($request, $known ?? DeviceScope::uuid());

        $this->scope->set($device);
        $this->context->setRequest(new WebRequestDetails(ip: $device->ip, userAgent: $device->agent));

        $response = $handler->handle($request);

        if ($this->scope->freshened()) {
            return SetCookies::with($response, DeviceCookie::header($this->signer, $this->config, $this->scope->current()->id ?? $device->id));
        }

        if ($known !== null || SetCookies::sets($response, $name)) {
            return $response;
        }

        return SetCookies::with($response, DeviceCookie::header($this->signer, $this->config, $device->id));
    }

    /**
     * The address and the place are believed only as far as phpdot/http's trusted proxies vouch for them; without its
     * configuration, the peer that connected and no place.
     */
    private function device(ServerRequestInterface $request, string $id): Device
    {
        $through = $this->http === null ? null : new Request($request, $this->http);
        $ip = $through?->ip() ?? $request->getServerParams()['REMOTE_ADDR'] ?? null;

        return new Device(
            id: $id,
            ip: is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '',
            agent: mb_substr(mb_scrub($request->getHeaderLine('User-Agent')), 0, 500),
            city: $through?->city(),
            country: $through?->country(),
        );
    }
}
