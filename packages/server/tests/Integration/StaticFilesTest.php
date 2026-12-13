<?php

declare(strict_types=1);

namespace PHPdot\Server\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;

/**
 * Swoole's static handler serves every file under the document root with no locations list, and hands everything
 * else to the application: the project lists nothing when it adds a file to public/.
 */
final class StaticFilesTest extends ServerTestCase
{
    protected function runnerScript(): string
    {
        return __DIR__ . '/Fixtures/server_static_runner.php';
    }

    #[Test]
    public function aFileAnywhereUnderTheDocumentRootIsServedWithoutBeingListed(): void
    {
        self::assertSame('body{color:red}', $this->get('/app.css'));
        self::assertSame('console.log(1)', $this->get('/build/app.js'));
    }

    #[Test]
    public function whatIsNotAFileReachesTheApplication(): void
    {
        self::assertSame('PHP:/', $this->get('/'));
        self::assertSame('PHP:/build', $this->get('/build'));
        self::assertSame('PHP:/missing.css', $this->get('/missing.css'));
        self::assertSame('PHP:/sign-in', $this->get('/sign-in'));
    }

    #[Test]
    public function aPathClimbingOutOfTheDocumentRootIsNeverServedFromDisk(): void
    {
        self::assertStringNotContainsString('<?php', $this->get('/../server_static_runner.php'));
        self::assertStringNotContainsString('<?php', $this->get('/%2e%2e/server_static_runner.php'));
    }

    private function get(string $path): string
    {
        return $this->bodyOf($this->rawRequest("GET {$path} HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n"));
    }
}
