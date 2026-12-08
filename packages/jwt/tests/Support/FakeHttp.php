<?php

declare(strict_types=1);

/**
 * An HTTP client that answers from a queue and remembers what it was asked.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Jwt\Tests\Support;

use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

final class FakeHttp implements ClientInterface
{
    /**
     * @var list<RequestInterface>
     */
    public array $asked = [];

    /**
     * @param list<array{int, string}|null> $answers Status and body in order; null is a network failure. The last one repeats
     */
    public function __construct(
        private array $answers,
    ) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->asked[] = $request;
        $answer = count($this->answers) > 1 ? array_shift($this->answers) : ($this->answers[0] ?? null);

        if ($answer === null) {
            throw new class ('unreachable') extends RuntimeException implements ClientExceptionInterface {};
        }

        return new Response($answer[0], [], $answer[1]);
    }
}
