<?php

declare(strict_types=1);

/**
 * A request that knows the client's address behind its proxies, as the framework's does.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\RateLimit\Tests\Unit;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

final readonly class ResolvingRequest implements ServerRequestInterface
{
    public function __construct(
        private ServerRequestInterface $inner,
    ) {}

    public function ip(): string
    {
        return '203.0.113.7';
    }

    public function getProtocolVersion(): string
    {
        return $this->inner->getProtocolVersion();
    }

    public function withProtocolVersion(string $version): self
    {
        return new self($this->inner->withProtocolVersion($version));
    }

    public function getHeaders(): array
    {
        return $this->inner->getHeaders();
    }

    public function hasHeader(string $name): bool
    {
        return $this->inner->hasHeader($name);
    }

    public function getHeader(string $name): array
    {
        return $this->inner->getHeader($name);
    }

    public function getHeaderLine(string $name): string
    {
        return $this->inner->getHeaderLine($name);
    }

    public function withHeader(string $name, $value): self
    {
        return new self($this->inner->withHeader($name, $value));
    }

    public function withAddedHeader(string $name, $value): self
    {
        return new self($this->inner->withAddedHeader($name, $value));
    }

    public function withoutHeader(string $name): self
    {
        return new self($this->inner->withoutHeader($name));
    }

    public function getBody(): StreamInterface
    {
        return $this->inner->getBody();
    }

    public function withBody(StreamInterface $body): self
    {
        return new self($this->inner->withBody($body));
    }

    public function getRequestTarget(): string
    {
        return $this->inner->getRequestTarget();
    }

    public function withRequestTarget(string $requestTarget): self
    {
        return new self($this->inner->withRequestTarget($requestTarget));
    }

    public function getMethod(): string
    {
        return $this->inner->getMethod();
    }

    public function withMethod(string $method): self
    {
        return new self($this->inner->withMethod($method));
    }

    public function getUri(): UriInterface
    {
        return $this->inner->getUri();
    }

    public function withUri(UriInterface $uri, bool $preserveHost = false): self
    {
        return new self($this->inner->withUri($uri, $preserveHost));
    }

    /**
     * @return array<mixed>
     */
    public function getServerParams(): array
    {
        return $this->inner->getServerParams();
    }

    /**
     * @return array<mixed>
     */
    public function getCookieParams(): array
    {
        return $this->inner->getCookieParams();
    }

    /**
     * @param array<mixed> $cookies
     */
    public function withCookieParams(array $cookies): self
    {
        return new self($this->inner->withCookieParams($cookies));
    }

    /**
     * @return array<mixed>
     */
    public function getQueryParams(): array
    {
        return $this->inner->getQueryParams();
    }

    /**
     * @param array<mixed> $query
     */
    public function withQueryParams(array $query): self
    {
        return new self($this->inner->withQueryParams($query));
    }

    /**
     * @return array<mixed>
     */
    public function getUploadedFiles(): array
    {
        return $this->inner->getUploadedFiles();
    }

    /**
     * @param array<mixed> $uploadedFiles
     */
    public function withUploadedFiles(array $uploadedFiles): self
    {
        return new self($this->inner->withUploadedFiles($uploadedFiles));
    }

    /**
     * @return array<mixed>|object|null
     */
    public function getParsedBody()
    {
        return $this->inner->getParsedBody();
    }

    /**
     * @param array<mixed>|object|null $data
     */
    public function withParsedBody($data): self
    {
        return new self($this->inner->withParsedBody($data));
    }

    /**
     * @return array<mixed>
     */
    public function getAttributes(): array
    {
        return $this->inner->getAttributes();
    }

    public function getAttribute(string $name, $default = null)
    {
        return $this->inner->getAttribute($name, $default);
    }

    public function withAttribute(string $name, $value): self
    {
        return new self($this->inner->withAttribute($name, $value));
    }

    public function withoutAttribute(string $name): self
    {
        return new self($this->inner->withoutAttribute($name));
    }
}
