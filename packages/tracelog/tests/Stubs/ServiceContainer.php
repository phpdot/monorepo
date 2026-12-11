<?php

declare(strict_types=1);

namespace PHPdot\TraceLog\Tests\Stubs;

use PHPdot\Contracts\Logs\WriterInterface;
use PHPdot\TraceLog\TraceLogConfig;
use PHPdot\TraceLog\Writer\TraceLogWriter;
use Psr\Container\ContainerInterface;

final class ServiceContainer implements ContainerInterface
{
    /** @var array<string, mixed> */
    public array $services = [];

    public function __construct(TraceLogConfig $config)
    {
        $this->services[TraceLogConfig::class] = $config;
        $this->services[WriterInterface::class] = new TraceLogWriter($config);
    }

    public function get(string $id): mixed
    {
        return $this->services[$id]
            ?? throw new \RuntimeException("unknown service {$id}");
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->services);
    }
}
