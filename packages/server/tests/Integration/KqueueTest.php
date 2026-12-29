<?php

declare(strict_types=1);

namespace PHPdot\Server\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;

/**
 * A worker that waits with `poll()` hands the kernel every connection it holds at every turn. Where kqueue is there and
 * takes nothing away, the server waits through it. That task workers, which need the pipes kqueue leaves out, are kept
 * from it is seen by TaskDispatchTest: its server answers nothing otherwise.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */
final class KqueueTest extends ServerTestCase
{
    protected function runnerScript(): string
    {
        return __DIR__ . '/Fixtures/server_base_runner.php';
    }

    #[Test]
    public function aBaseModeServerWaitsThroughKqueueWhereThereIsNoEpoll(): void
    {
        $response = $this->rawRequest("GET /kqueue HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");

        self::assertSame(in_array(PHP_OS_FAMILY, ['Darwin', 'BSD'], true) ? 'true' : 'null', $this->bodyOf($response));
    }
}
