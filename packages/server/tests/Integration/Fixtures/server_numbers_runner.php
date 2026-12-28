<?php

declare(strict_types=1);

/**
 * Two workers that keep their numbers in the Redis on port NUMBERS_REDIS_PORT, a round every 300 ms. `/bad` answers
 * 500, `/throws` throws, `/busy` computes for 300 ms without yielding. argv[1] = port.
 */

use PHPdot\Contracts\Server\WebSocketHandlerInterface;
use PHPdot\Contracts\Server\WorkerNumbersInterface;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Redis\Config\RedisConnectionsConfig;
use PHPdot\Server\Config\HttpServerConfig;
use PHPdot\Server\Config\ServerConfig;
use PHPdot\Server\Event\WorkerExiting;
use PHPdot\Server\Event\WorkerStarted;
use PHPdot\Server\Http\HttpServer;
use PHPdot\Server\Listener\ListenerBridge;
use PHPdot\Server\Numbers\NumbersHalt;
use PHPdot\Server\Numbers\NumbersRound;
use PHPdot\Server\Numbers\WorkerNumbers;
use PHPdot\Server\Server;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

$autoload = __DIR__;
while (!is_file($autoload . '/vendor/autoload.php') && dirname($autoload) !== $autoload) {
    $autoload = dirname($autoload);
}
require $autoload . '/vendor/autoload.php';

$port = (int) ($argv[1] ?? 0);
$factory = new ResponseFactory();
$master = new ServerConfig(workerNum: 2, numbers: true);
$http = new HttpServerConfig(host: '127.0.0.1', port: $port);

$handler = new class ($factory) implements RequestHandlerInterface, WebSocketHandlerInterface {
    public function __construct(private readonly ResponseFactory $factory) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();

        if ($path === '/throws') {
            throw new RuntimeException('thrown on purpose');
        }

        if ($path === '/busy') {
            $spent = static function (): float {
                $used = getrusage();

                return is_array($used) && is_int($used['ru_utime.tv_sec']) && is_int($used['ru_utime.tv_usec']) ? $used['ru_utime.tv_sec'] + $used['ru_utime.tv_usec'] / 1e6 : throw new RuntimeException('no usage');
            };

            for ($until = $spent() + 0.3; $spent() < $until;) {
                hash('sha256', 'busy');
            }
        }

        return $this->factory->createResponse($path === '/bad' ? 500 : 200);
    }

    public function handleWsOpen(int $fd, ServerRequestInterface $request, Closure $send, Closure $sendBinary, Closure $close): bool
    {
        return true;
    }

    public function handleWsMessage(int $fd, string $data, int $opcode): void {}

    public function handleWsClose(int $fd, int $code, string $reason): void {}
};

$redis = new RedisConnectionsConfig(connections: ['default' => ['host' => '127.0.0.1', 'port' => (int) getenv('NUMBERS_REDIS_PORT')]]);
$numbers = new WorkerNumbers();
$services = new PHPdot\Server\Tests\Support\Services([
    PHPdot\Contracts\Logs\TracerInterface::class => new PHPdot\Server\Tests\Support\RecordingTracer(),
    RedisConnectionsConfig::class => $redis,
    WorkerNumbersInterface::class => $numbers,
]);
$rounds = new NumbersRound($services, $numbers, $master, $http, 300);
$listeners = new class ($rounds) implements ContainerInterface {
    public function __construct(private readonly NumbersRound $rounds) {}

    public function get(string $id): object
    {
        return $id === NumbersRound::class ? $this->rounds : new NumbersHalt($this->rounds);
    }

    public function has(string $id): bool
    {
        return true;
    }
};

$server = new Server($services, $master);
$server->attach(new HttpServer($services, $factory, $http));
$server->events()->subscribe(new ListenerBridge($listeners, [WorkerStarted::class => [NumbersRound::class], WorkerExiting::class => [NumbersHalt::class]]));
$server->serve($handler);
