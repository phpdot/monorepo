<?php

declare(strict_types=1);

/**
 * The production error page shows the trace id as a reference the visitor can report.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\ErrorHandler\Tests\Unit\Renderer;

use PHPdot\ErrorHandler\Context\ErrorContext;
use PHPdot\ErrorHandler\Context\StackTrace;
use PHPdot\ErrorHandler\Renderer\HtmlProdRenderer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ProdReferenceTest extends TestCase
{
    #[Test]
    public function thePageShowsTheTraceIdWhenThereIsOne(): void
    {
        $html = $this->page('4bf92f3577b34da6a3ce929d0e0e4736');

        self::assertStringContainsString('Reference', $html);
        self::assertStringContainsString('<code>4bf92f3577b34da6a3ce929d0e0e4736</code>', $html);
    }

    #[Test]
    public function withoutATraceThereIsNoReference(): void
    {
        self::assertStringNotContainsString('class="reference"', $this->page(null));
    }

    #[Test]
    public function theReferenceIsEscaped(): void
    {
        self::assertStringNotContainsString('<script>', $this->page('<script>alert(1)</script>'));
    }

    private function page(string|null $traceId): string
    {
        return new HtmlProdRenderer()->render(new ErrorContext(
            exception: new RuntimeException('Secret detail'),
            stackTrace: new StackTrace(frames: []),
            statusCode: 500,
            request: null,
            environment: [],
            context: [],
            solutions: [],
            isDevelopment: false,
            traceId: $traceId,
        ));
    }
}
