<?php

declare(strict_types=1);

namespace PHPdot\Server\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;

/**
 * End-to-end WebSocket test against a real Server process (Fixtures/server_ws_runner.php).
 * Speaks RFC 6455 over a raw socket (WebSocketClientTrait): HTTP upgrade handshake,
 * masked client frames out, and the server's unmasked frames back. Covers the WS
 * transport that STAYS in server (the Hub is a separate concern in phpdot/realtime).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */
final class WebSocketTest extends ServerTestCase
{
    use WebSocketClientTrait;

    protected function runnerScript(): string
    {
        return __DIR__ . '/Fixtures/server_ws_runner.php';
    }

    #[Test]
    public function handshakeUpgradesAndEchoesMessage(): void
    {
        $socket = $this->openWebSocket($this->port);

        fwrite($socket, $this->encodeMaskedTextFrame('ping'));
        self::assertSame('echo:ping', $this->readTextFrame($socket));

        fclose($socket);
    }

    #[Test]
    public function echoesMultipleSequentialTextFrames(): void
    {
        $socket = $this->openWebSocket($this->port);

        fwrite($socket, $this->encodeMaskedTextFrame('a'));
        self::assertSame('echo:a', $this->readTextFrame($socket));

        fwrite($socket, $this->encodeMaskedTextFrame('bb'));
        self::assertSame('echo:bb', $this->readTextFrame($socket));

        fwrite($socket, $this->encodeMaskedTextFrame('ccc'));
        self::assertSame('echo:ccc', $this->readTextFrame($socket));

        fclose($socket);
    }

    #[Test]
    public function echoesBinaryFrameAsBinary(): void
    {
        $socket = $this->openWebSocket($this->port);

        fwrite($socket, $this->encodeMaskedBinaryFrame('xy'));
        [$opcode, $payload] = $this->readFrame($socket);

        self::assertSame(0x82, $opcode, 'expected an unmasked FIN+binary frame back');
        self::assertSame('xy', $payload);

        fclose($socket);
    }

    /**
     * An exception nobody caught would end the worker, and with it every socket it holds: another page's stands here
     * through one of each.
     */
    #[Test]
    public function aSocketThatFailsTakesNobodyElseWithIt(): void
    {
        $other = $this->openWebSocket($this->port);
        $opened = $this->openWebSocket($this->port, '/ws?fail=open');
        [$opcode, $payload] = $this->readFrame($opened);

        self::assertSame(0x88, $opcode, 'the one that failed to open is closed');
        self::assertSame(1011, unpack('n', $payload)[1] ?? null, 'as a failure, which a page may try again');
        fclose($opened);

        $asked = $this->openWebSocket($this->port, '/ws?fail=close');
        fwrite($asked, $this->encodeMaskedTextFrame('fail'));
        fwrite($asked, $this->encodeMaskedTextFrame('again'));
        self::assertSame('echo:again', $this->readTextFrame($asked), 'a message that failed leaves its socket');
        fclose($asked);

        self::assertTrue($this->waitForLog('CLOSE-FAILS'), 'the close that fails never ran');
        fwrite($other, $this->encodeMaskedTextFrame('still here'));
        self::assertSame('echo:still here', $this->readTextFrame($other));
        fclose($other);
    }
}
