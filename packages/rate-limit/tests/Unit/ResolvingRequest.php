<?php

declare(strict_types=1);

/**
 * A request that knows the client's address behind its proxies, as the framework's does.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\RateLimit\Tests\Unit;

use Nyholm\Psr7\ServerRequest;

abstract class ResolvingRequest extends ServerRequest
{
    public function ip(): string
    {
        return '203.0.113.7';
    }
}
