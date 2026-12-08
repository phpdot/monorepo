<?php

declare(strict_types=1);

/**
 * A test client that shows the requests it was sent.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Tests\Unit;

use Psr\Http\Message\RequestInterface;

interface RecordsRequests
{
    /**
     * @var list<RequestInterface>
     */
    public array $asked { get; }
}
