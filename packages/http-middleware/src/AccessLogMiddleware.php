<?php

declare(strict_types=1);

/**
 * Access Log Middleware
 *
 * One line per request, Apache-style: whoever greps an access log for a
 * status code, an IP, or a path gets the same answer here — as a trace-
 * correlated line on the `http` channel, with the same fields stamped as
 * attributes on the root span so the span record itself is the machine-
 * readable access entry.
 *
 * Sits inside the middleware that opens the request's root span and outside
 * the error handler: it logs the response actually sent, including the 500s
 * an inner error handler synthesized. Anything that can produce a response
 * belongs inside it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware;

use Closure;
use PHPdot\Contracts\Logs\TracerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

final class AccessLogMiddleware implements MiddlewareInterface
{
    /**
     * Client statuses logged as notices — facts about the request, not
     * incidents — mirroring the error handler's mapping so access lines and
     * exception lines agree on severity.
     */
    private const ROUTINE_CLIENT_STATUSES = [404, 405, 410];

    /**
     * @param TracerInterface $tracer Carries the root span and the channel the line is written to
     * @param string $channel Channel of the access line
     * @param (Closure(): (string|null))|null $user Names the signed-in user of the request, or null when there is none
     * @param (Closure(ServerRequestInterface): (string|null))|null $clientIp Resolves the client address through
     *                                                                        the trusted proxies; without it the connected peer is logged
     * @param (Closure(): (string|null))|null $route Names the route the request matched (`app:module.action`), asked
     *                                               after the pipeline ran; the part before the colon is the app
     */
    public function __construct(
        private readonly TracerInterface $tracer,
        private readonly string $channel = 'http',
        private readonly Closure|null $user = null,
        private readonly Closure|null $clientIp = null,
        private readonly Closure|null $route = null,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $startedAt = hrtime(true);

        try {
            $response = $handler->handle($request);
        } catch (Throwable $error) {
            $this->record($request, 500, null, $startedAt);

            throw $error;
        }

        $this->record($request, $response->getStatusCode(), $response->getBody()->getSize(), $startedAt, Refused::codes($response));

        return Refused::strip($response);
    }

    /**
     * Stamp the Apache field set onto the active (root) span and emit the
     * access line. Called with the final status — 500 when the pipeline
     * itself blew up past the error handler, so every request that entered
     * gets exactly one line.
     *
     * @param int $startedAt Monotonic hrtime mark taken when the request entered.
     * @param list<string> $refused The error codes the door marked its answer with.
     */
    private function record(ServerRequestInterface $request, int $status, null|int $bytes, int $startedAt, array $refused = []): void
    {
        $path = $request->getUri()->getPath();
        $query = $request->getUri()->getQuery();
        $agent = $request->getHeaderLine('User-Agent');
        $referer = $request->getHeaderLine('Referer');
        $client = $this->clientAddress($request);
        $host = $request->getUri()->getHost();
        $user = $this->asked($this->user);
        $route = $this->asked($this->route);

        /**
         * One field set, stamped on the span and carried in the log context, so the two
         * views of a request cannot drift apart. Empty optionals are omitted rather than
         * written blank. The duration is namespaced because the span record already
         * carries its own `duration_ms` for a wider span of work.
         *
         * @var array<string, string|int|float|bool> $fields
         */
        $fields = [
            'http.method' => $request->getMethod(),
            'url.path' => $path === '' ? '/' : $path,
            'http.status_code' => $status,
            'http.server.duration_ms' => round((hrtime(true) - $startedAt) / 1e6, 3),
        ];

        if ($route !== '') {
            $fields['route'] = $route;
        }

        if (str_contains($route, ':') && !str_starts_with($route, ':')) {
            $fields['app'] = strstr($route, ':', true);
        }

        if ($host !== '') {
            $fields['url.host'] = $host;
        }

        if ($query !== '') {
            $fields['url.query'] = $query;
        }

        if ($user !== '') {
            $fields['user.id'] = $user;
        }

        if ($client !== '') {
            $fields['client.address'] = $client;
        }

        if ($agent !== '') {
            $fields['user.agent'] = $agent;
        }

        if ($referer !== '') {
            $fields['http.referer'] = $referer;
        }

        if ($bytes !== null) {
            $fields['http.response.bytes'] = $bytes;
        }

        $span = $this->tracer->current();

        foreach ($fields as $key => $value) {
            $span->setAttribute($key, $value);
        }

        if ($refused !== []) {
            $span->setAttribute('refused', implode(',', $refused));
            $fields['refused'] = $refused;
        }

        $message = sprintf('%s %s %d', $request->getMethod(), $request->getRequestTarget(), $status);
        $channel = $this->tracer->channel($this->channel);

        match ($this->level($status)) {
            'error' => $channel->error($message, $fields),
            'warning' => $channel->warning($message, $fields),
            'notice' => $channel->notice($message, $fields),
            default => $channel->info($message, $fields),
        };
    }

    /**
     * The tracer's own vocabulary — this package carries no PSR-3 dependency,
     * the same call the error handler makes.
     *
     * @return 'info'|'notice'|'warning'|'error'
     */
    private function level(int $status): string
    {
        return match (true) {
            $status >= 500 => 'error',
            in_array($status, self::ROUTINE_CLIENT_STATUSES, true) => 'notice',
            $status >= 400 => 'warning',
            default => 'info',
        };
    }

    /**
     * The client's address as the given resolver judged it; the connected peer's when there is
     * no resolver or it finds nothing. The peer alone is the proxy when the site sits behind one.
     */
    private function clientAddress(ServerRequestInterface $request): string
    {
        $resolved = $this->asked($this->clientIp, $request);

        if ($resolved !== '') {
            return $resolved;
        }

        $remote = $request->getServerParams()['REMOTE_ADDR'] ?? '';

        return is_string($remote) ? $remote : '';
    }

    /**
     * What a caller-supplied closure answers, or nothing: a closure that fails must not
     * cost the request its access line, nor replace the failure being logged.
     */
    private function asked(Closure|null $ask, ServerRequestInterface|null $request = null): string
    {
        if ($ask === null) {
            return '';
        }

        try {
            $answer = $request === null ? $ask() : $ask($request);
        } catch (Throwable) {
            return '';
        }

        return is_string($answer) ? $answer : '';
    }
}
