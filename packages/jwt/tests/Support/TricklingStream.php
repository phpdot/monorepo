<?php

declare(strict_types=1);

/**
 * A body that gives a few bytes per read, however many are asked for.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Jwt\Tests\Support;

use Psr\Http\Message\StreamInterface;

final readonly class TricklingStream implements StreamInterface
{
    public function __construct(
        private StreamInterface $inner,
        private int $piece,
    ) {}

    public function read(int $length): string
    {
        return $this->inner->read(min($length, $this->piece));
    }

    public function __toString(): string
    {
        return (string) $this->inner;
    }

    public function close(): void
    {
        $this->inner->close();
    }

    public function detach()
    {
        return $this->inner->detach();
    }

    public function getSize(): int|null
    {
        return $this->inner->getSize();
    }

    public function tell(): int
    {
        return $this->inner->tell();
    }

    public function eof(): bool
    {
        return $this->inner->eof();
    }

    public function isSeekable(): bool
    {
        return $this->inner->isSeekable();
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $this->inner->seek($offset, $whence);
    }

    public function rewind(): void
    {
        $this->inner->rewind();
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        return 0;
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function getContents(): string
    {
        return $this->inner->getContents();
    }

    public function getMetadata(string|null $key = null): mixed
    {
        return $this->inner->getMetadata($key);
    }
}
