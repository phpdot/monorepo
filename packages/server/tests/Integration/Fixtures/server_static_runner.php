<?php

declare(strict_types=1);

/**
 * Serves Fixtures/public with Swoole's static handler on, a document root, and NO static_handler_locations list;
 * every request that is not a file there answers "PHP:<path>" from the handler. Launched by StaticFilesTest.
 */

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Server\Config\HttpServerConfig;
use PHPdot\Server\Config\ServerConfig;
use PHPdot\Server\Contract\OnStartInterface;
use PHPdot\Server\Http\HttpServer;
use PHPdot\Server\Server;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

$autoload = __DIR__;
while (!is_file($autoload . '/vendor/autoload.php') && dirname($autoload) !== $autoload) {
    $autoload = dirname($autoload);
}
require $autoload . '/vendor/autoload.php';

$port = (int) ($argv[1] ?? 0);
if ($port <= 0) {
    fwrite(STDERR, "usage: server_static_runner.php <port>\n");
    exit(1);
}

$factory = new ResponseFactory();

$handler = new class ($factory) implements RequestHandlerInterface {
    public function __construct(
        private readonly ResponseFactory $factory,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->factory->createResponse(200)
            ->withHeader('Content-Type', 'text/plain')
            ->withBody($this->factory->createStream('PHP:' . $request->getUri()->getPath()));
    }
};

$server = new Server(\PHPdot\Server\Tests\Support\Services::untraced(), new ServerConfig(workerNum: 1, hookFlags: 0));

$server->events()->subscribe(new class implements OnStartInterface {
    public function onStart(Server $server): void
    {
        echo "READY\n";
    }
});

$server->attach(new HttpServer(\PHPdot\Server\Tests\Support\Services::untraced(), $factory, new HttpServerConfig(
    host: '127.0.0.1',
    port: $port,
    staticHandler: true,
    documentRoot: __DIR__ . '/public',
)));
$server->serve($handler);
