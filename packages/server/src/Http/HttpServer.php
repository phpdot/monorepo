<?php

declare(strict_types=1);

/**
 * HttpServer — the HTTP transport (attachable, always primary). One socket
 * carrying plain HTTP, WebSocket upgrades, and SSE responses — all three ride
 * HTTP, so they are handlers branched in here, not separate transports.
 *
 * Branching by handler capability + request shape:
 * - WebSocketHandlerInterface → the runner builds a Swoole\WebSocket\Server
 * (the upgrade handshake is Swoole's); open/message/close are wired here.
 * - SseHandlerInterface + `Accept: text/event-stream` → streams via handleSse().
 * - otherwise → the PSR-15 request pipeline.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server\Http;

use Closure;
use PHPdot\Contracts\Server\SseHandlerInterface;
use PHPdot\Contracts\Server\WebSocketHandlerInterface;
use PHPdot\Contracts\Server\WorkerNumbersInterface;
use PHPdot\Server\Config\HttpServerConfig;
use PHPdot\Server\Contract\OnWorkerExitInterface;
use PHPdot\Server\Contract\OnWorkerStartInterface;
use PHPdot\Server\Contract\Transport;
use PHPdot\Server\Converter\RequestConverter;
use PHPdot\Server\Converter\ResponseConverter;
use PHPdot\Server\Exception\ServerException;
use PHPdot\Server\Numbers\WorkerNumbers;
use PHPdot\Server\Server;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Swoole\Coroutine;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Server as SwooleServer;
use Swoole\WebSocket\Frame as SwooleFrame;
use Swoole\WebSocket\Server as WebSocketServer;
use Throwable;

final class HttpServer implements Transport, OnWorkerStartInterface, OnWorkerExitInterface
{
    private readonly RequestConverter $requestConverter;

    private readonly ResponseConverter $responseConverter;

    /**
     * In-flight SSE coroutine IDs (per worker). Tracked so onWorkerExit can
     * cancel each stream before the reactor drain / force-kill — otherwise a
     * long-lived SSE Co::sleep loop pins the worker on recycle (ERRNO 9101).
     *
     * @var array<int, true>
     */
    private array $sseCoroutineIds = [];

    /**
     * Fds whose WS open the handler accepted (per worker; open/close for a fd
     * share a worker under fd-fixed dispatch). Swoole fires `close` for EVERY
     * connection on the port — plain HTTP requests that never upgraded included —
     * so handleWsClose only fires for fds recorded here. Status can't stand in
     * for this map: a server-initiated disconnect() ends at websocket_status 0
     * (websocket.cc — the CLOSING→0 reset), indistinguishable from an HTTP fd.
     *
     * @var array<int, true>
     */
    private array $wsAcceptedFds = [];

    /**
     * Fds with an HTTP request currently being handled (per worker). onWorkerExit
     * closes every OTHER connection — the idle keep-alive sockets that would
     * otherwise pin an exiting BASE worker until the max_wait_time force-kill
     * (ERRNO 9101), turning every reload into a multi-second stall.
     *
     * @var array<int, true>
     */
    private array $activeHttpFds = [];

    /**
     * Every open connection fd (per worker), maintained via the connect/close
     * events. The exit sweep needs its own ledger: in BASE mode the
     * Server::$connections iterator is PER-WORKER (each worker's connections
     * live on its own heap, not in shared memory) and its behavior during the
     * exit phase is unreliable, so the only list of a worker's sockets this
     * sweep can trust is the one the worker keeps itself.
     *
     * @var array<int, true>
     */
    private array $openFds = [];

    /**
     * Where the worker's numbers are gathered, asked from the container as the worker starts; null when it binds none.
     */
    private WorkerNumbersInterface|null $numbers = null;

    /**
     * Create the HTTP server over its config, handler, and PSR-17 factory.
     *
     * @param ContainerInterface $container Asked for the worker's numbers as it starts, and for a tracer when a
     *                                      throwable escapes the handler, never before
     * @param ServerRequestFactoryInterface&UriFactoryInterface&StreamFactoryInterface&UploadedFileFactoryInterface $factory
     * @param HttpServerConfig $config Bind address + HTTP-specific settings.
     */
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly ServerRequestFactoryInterface&UriFactoryInterface&StreamFactoryInterface&UploadedFileFactoryInterface $factory,
        private readonly HttpServerConfig $config = new HttpServerConfig(),
    ) {
        $this->requestConverter = new RequestConverter($factory, $factory, $factory, $factory);
        $this->responseConverter = new ResponseConverter(
            serverSoftware: $config->serverSoftware,
            keepAlive: $config->keepAlive,
        );
    }

    public function host(): string
    {
        return $this->config->host;
    }

    public function port(): int
    {
        return $this->config->port;
    }

    public function sockType(): int
    {
        return $this->config->sockType;
    }

    /**
     * Transport settings contributed to the master set() (HTTP toggles).
     *
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        return $this->config->toArray();
    }

    public function register(SwooleServer $master, bool $primary, object|null $handler): void
    {
        if (!$primary) {
            throw new ServerException('HttpServer cannot be an added port — HTTP must be the primary transport.');
        }

        if (!$handler instanceof RequestHandlerInterface) {
            throw new ServerException('HttpServer requires a PSR-15 RequestHandlerInterface (pass it to Server::serve()).');
        }

        $requestConverter = $this->requestConverter;
        $isSse = $handler instanceof SseHandlerInterface;

        /**
         * @var (\Closure(SwooleServer, int): void)|null $wsCloseHandler
         */
        $wsCloseHandler = null;

        if ($handler instanceof WebSocketHandlerInterface) {
            if (!$master instanceof WebSocketServer) {
                throw new ServerException('WebSocket handling requires a Swoole\WebSocket\Server master.');
            }

            $wsHandler = $handler;
            $ws = $master;

            $ws->on('open', function (WebSocketServer $server, SwooleRequest $req) use ($wsHandler, $requestConverter): void {
                $fd = $req->fd;
                $accepted = false;
                $code = WEBSOCKET_CLOSE_SERVER_ERROR;

                $this->guarded(static function () use ($server, $req, $fd, $wsHandler, $requestConverter, &$accepted, &$code): void {
                    $accepted = $wsHandler->handleWsOpen(
                        $fd,
                        $requestConverter->toServerRequest($req),
                        static fn(string $data): bool => $server->push($fd, $data),
                        static fn(string $data): bool => $server->push($fd, $data, WEBSOCKET_OPCODE_BINARY),
                        static fn(int $code, string $reason): bool => $server->disconnect($fd, $code, $reason),
                    );
                    $code = WEBSOCKET_CLOSE_NORMAL;
                });

                if (!$accepted) {
                    /**
                     * A handler that refused may have closed it already, with a code of its own.
                     */
                    if ($server->isEstablished($fd)) {
                        $server->disconnect($fd, $code);
                    }

                    return;
                }

                $this->wsAcceptedFds[$fd] = true;
            });

            $ws->on('message', function (WebSocketServer $server, SwooleFrame $frame) use ($wsHandler): void {
                $fd = $frame->fd;
                $data = $frame->data;
                $opcode = $frame->opcode;

                if (!is_int($fd) || !is_string($data) || !is_int($opcode)) {
                    return;
                }

                $this->guarded(static fn() => $wsHandler->handleWsMessage($fd, $data, $opcode));
            });

            $wsCloseHandler = function (SwooleServer $server, int $fd) use ($wsHandler): void {
                $established = isset($this->wsAcceptedFds[$fd]);
                unset($this->wsAcceptedFds[$fd]);

                if (!$established) {
                    $info = $server->getClientInfo($fd);
                    $established = is_array($info)
                        && ($info['websocket_status'] ?? 0) === WEBSOCKET_STATUS_ACTIVE;
                }

                if ($established) {
                    $this->guarded(static fn() => $wsHandler->handleWsClose($fd, 1000, ''));
                }
            };
        }

        $master->on('connect', function (SwooleServer $server, int $fd): void {
            $this->openFds[$fd] = true;
        });

        $master->on('close', function (SwooleServer $server, int $fd) use ($wsCloseHandler): void {
            unset($this->openFds[$fd]);

            if ($wsCloseHandler !== null) {
                $wsCloseHandler($server, $fd);
            }
        });

        $keepAlive = $this->config->keepAlive;

        $master->on('request', function (SwooleRequest $req, SwooleResponse $resp) use ($handler, $isSse, $master, $keepAlive): void {
            $started = false;
            $activeFd = $req->fd;
            $this->activeHttpFds[$activeFd] = true;
            $began = hrtime(true);
            $status = 500;

            try {
                $psr = $this->requestConverter->toServerRequest($req);

                if ($isSse && str_contains($psr->getHeaderLine('accept'), 'text/event-stream')) {
                    $sseCid = Coroutine::getCid();
                    $this->sseCoroutineIds[$sseCid] = true;

                    try {
                        $headersSet = false;
                        $handled = $handler->handleSse(
                            $psr,
                            static function (string $data) use ($resp, &$headersSet, &$started): bool {
                                $started = true;

                                if (!$headersSet) {
                                    $resp->header('Content-Type', 'text/event-stream');
                                    $resp->header('Cache-Control', 'no-cache, no-transform');
                                    $resp->header('Connection', 'keep-alive');
                                    $resp->header('X-Accel-Buffering', 'no');
                                    $headersSet = true;
                                }

                                if (Coroutine::isCanceled()) {
                                    return false;
                                }

                                return $resp->write($data);
                            },
                            static function () use ($resp): void {
                                $resp->end();
                            },
                        );
                    } finally {
                        unset($this->sseCoroutineIds[$sseCid]);
                    }

                    if ($handled) {
                        $began = null;

                        if (!$resp->isWritable()) {
                            return;
                        }
                        $resp->end();

                        return;
                    }

                    if ($started) {
                        $began = null;

                        if ($resp->isWritable()) {
                            $resp->close();
                        }

                        return;
                    }
                }

                $psrResponse = $handler->handle($psr);
                $status = $psrResponse->getStatusCode();
                $this->responseConverter->toSwoole($psrResponse, $resp, $psr->getMethod() === 'HEAD', $started);

                if (!$keepAlive && $activeFd > 0) {
                    $master->close($activeFd);
                }
            } catch (Throwable $e) {
                $status = 500;
                new LastResort($this->container)->record($e);

                if ($started) {
                    if ($resp->isWritable()) {
                        $resp->close();
                    }
                } else {
                    $resp->status(500);
                    $resp->header('Content-Type', 'text/plain; charset=UTF-8');
                    $resp->header('Cache-Control', 'no-store');
                    $resp->header('X-Content-Type-Options', 'nosniff');
                    $resp->end('Server Error');

                    if (!$keepAlive && $activeFd > 0) {
                        $master->close($activeFd);
                    }
                }
            } finally {
                unset($this->activeHttpFds[$activeFd]);

                if ($began !== null) {
                    $this->numbers?->handled(WorkerNumbers::REQUEST, self::named($req), (hrtime(true) - $began) / 1e9, $status >= 500);
                }
            }
        });

    }

    /**
     * Work of one socket. What escapes it is recorded and ends there: Swoole ends the whole worker for an exception
     * nobody caught, and every other page it holds with it.
     *
     * @param Closure(): void $work
     */
    private function guarded(Closure $work): void
    {
        try {
            $work();
        } catch (Throwable $failure) {
            new LastResort($this->container)->record($failure);
        }
    }

    /**
     * The request by the shape of its path, for the slowest of a round. A path may carry what lets its holder in (the
     * link of a new password), and the numbers are kept: only a segment that reads as a route's own word is said,
     * anything else is `{}`, which also names one route's requests alike.
     */
    private static function named(SwooleRequest $request): string
    {
        $server = is_array($request->server) ? $request->server : [];
        $method = $server['request_method'] ?? '';
        $path = $server['request_uri'] ?? '';

        $segments = explode('/', is_string($path) ? $path : '');
        $shape = array_map(static fn(string $segment): string => $segment === '' || preg_match('/^[a-z][a-z_.-]{0,23}$/D', $segment) === 1 ? $segment : '{}', $segments);

        return (is_string($method) ? $method : '') . ' ' . implode('/', $shape);
    }

    /**
     * Name the open sockets among the worker's numbers, when the application gathers any.
     */
    public function onWorkerStart(Server $server, int $workerId): void
    {
        $numbers = $this->container->has(WorkerNumbersInterface::class) ? $this->container->get(WorkerNumbersInterface::class) : null;

        if ($numbers instanceof WorkerNumbersInterface) {
            $this->numbers = $numbers;
            $numbers->source('sockets', fn(): array => ['open' => count($this->wsAcceptedFds), 'connections' => count($this->openFds)]);
        }
    }

    /**
     * Unpin the exiting worker so it drains promptly instead of hitting the
     * max_wait_time force-kill (ERRNO 9101): cancel in-flight SSE streams so
     * each unwinds, then — BASE mode, where workers own their sockets — close
     * every idle keep-alive connection (browsers hold several open; each pins
     * the reactor). Connections with an active request, accepted WS upgrades,
     * and live websocket_status fds are left untouched. Wired through the
     * lifecycle registry's workerExit multiplexer (Server subscribes its
     * transports) — NOT a raw $master->on('workerExit'), which the registry's
     * own registration would silently replace.
     */
    public function onWorkerExit(Server $server, int $workerId): void
    {
        if ($this->sseCoroutineIds !== []) {
            $cids = array_keys($this->sseCoroutineIds);

            Coroutine::create(static function () use ($cids): void {
                foreach ($cids as $cid) {
                    Coroutine::cancel($cid);
                }
            });
        }

        if ($server->config()->mode !== SWOOLE_BASE) {
            return;
        }

        $master = $server->getMaster();

        foreach (array_keys($this->openFds) as $fd) {
            if (isset($this->activeHttpFds[$fd]) || isset($this->wsAcceptedFds[$fd])) {
                continue;
            }

            $info = $master->getClientInfo($fd);

            if (is_array($info) && ($info['websocket_status'] ?? 0) > 0) {
                continue;
            }

            $master->close($fd);
            unset($this->openFds[$fd]);
        }

        /*
         * Close the WebSocket channels NOW, in the drain, while the reactor
         * still answers. Left to teardown, their close handlers fire after
         * I/O is gone — and a handler that does socket or Redis work on
         * unsubscribe parks its coroutine for good, holding the exit past
         * every deadline. A channel has no in-flight request to wait out;
         * its teardown IS the in-flight work the drain exists for.
         */
        if ($this->wsAcceptedFds !== [] && $master instanceof WebSocketServer) {
            foreach (array_keys($this->wsAcceptedFds) as $fd) {
                $master->disconnect($fd, 1001, 'server stopping');

                unset($this->wsAcceptedFds[$fd], $this->openFds[$fd]);
            }
        }
    }
}
