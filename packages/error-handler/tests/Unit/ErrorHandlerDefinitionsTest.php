<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\ErrorHandler\Tests\Unit;

use InvalidArgumentException;
use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;
use PHPdot\ErrorHandler\ErrorHandlerDefinitions;
use PHPdot\ErrorHandler\ExceptionHandler;
use PHPdot\ErrorHandler\Renderer\JsonRenderer;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Package\PackageManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ErrorHandlerDefinitionsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdot_error_handler_definitions_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[Test]
    public function productionShowsThePackagesOwnPageByDefault(): void
    {
        $page = $this->handler('production', [])->handle(new RuntimeException('the secret detail'), new ServerRequest('GET', '/', ['Accept' => 'text/html']));

        self::assertStringNotContainsString('the secret detail', $page);
        self::assertStringContainsString('<title>500 &middot; ', $page);
    }

    #[Test]
    public function developmentShowsTheDetailByTheEnvironment(): void
    {
        $page = $this->handler('development', [])->handle(new RuntimeException('the detail a developer reads'), new ServerRequest('GET', '/', ['Accept' => 'text/html']));

        self::assertStringContainsString('the detail a developer reads', $page);
    }

    #[Test]
    public function aPageTheConfigDoesNotKnowStopsTheBoot(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("config/error-handler.php: the page 'fancy' is none of plain, template.");

        $this->handler('production', ['page' => 'fancy']);
    }

    #[Test]
    public function aStatusNoExceptionCarriesReadsAsAnExceptionsDoes(): void
    {
        $body = json_decode(JsonRenderer::forStatus(404, 'abc'), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame([
            'type' => 'about:blank',
            'title' => 'Not Found',
            'status' => 404,
            'detail' => 'The requested resource was not found.',
            'errors' => [['code' => 'not_found', 'description' => 'The requested resource was not found.']],
            'trace_id' => 'abc',
        ], $body);
    }

    /**
     * @param array<string, mixed> $errorHandler
     */
    private function handler(string $environment, array $errorHandler): ExceptionHandler
    {
        file_put_contents($this->dir . '/error-handler.php', '<?php return ' . var_export($errorHandler, true) . ';');
        $config = new Configuration($this->dir, environment: $environment);

        $handler = new ContainerBuilder()
            ->addDefinitions(ErrorHandlerDefinitions::definitions($config, new PackageManager($this->dir)->loadedManifest()))
            ->build()
            ->get(ExceptionHandler::class);

        self::assertInstanceOf(ExceptionHandler::class, $handler);

        return $handler;
    }
}
