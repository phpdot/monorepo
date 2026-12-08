<?php

declare(strict_types=1);

/**
 * CurrentRoute answers which route the request is on, and whether it lives under a given name.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\Tests\Unit;

use PHPdot\Container\Attribute\Scoped;
use PHPdot\Http\Message\Uri;
use PHPdot\Routing\CurrentRoute;
use PHPdot\Routing\MatchedRoute;
use PHPdot\Routing\Route\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class CurrentRouteTest extends TestCase
{
    #[Test]
    public function emptyItKnowsNothingAndMatchesNothing(): void
    {
        $current = new CurrentRoute();

        self::assertNull($current->name());
        self::assertSame([], $current->params());
        self::assertSame('', $current->url());
        self::assertFalse($current->is('mail'));
        self::assertFalse($current->is(['mail', '']));
    }

    #[Test]
    public function filledItReportsTheRouteItsParametersAndItsAddress(): void
    {
        $current = $this->on('mail.open', ['id' => 5], 'https://net5.example/mail/5?tab=all');

        self::assertSame('mail.open', $current->name());
        self::assertSame(['id' => 5], $current->params());
        self::assertSame('https://net5.example/mail/5?tab=all', $current->url());
    }

    /**
     * @return array<string, array{string, string|list<string>, bool}>
     */
    public static function patterns(): array
    {
        return [
            'the name itself' => ['mail', 'mail', true],
            'a parent across a colon' => ['mail:inbox', 'mail', true],
            'a parent across a dot' => ['mail.open', 'mail', true],
            'a deeper parent' => ['admin:users.edit', 'admin:users', true],
            'the full name, separators aside' => ['admin:users.edit', 'admin.users:edit', true],
            'any of several' => ['mail:inbox', ['calendar', 'mail'], true],
            'a sibling' => ['mail:inbox', 'mail:sent', false],
            'a prefix that is not a whole segment' => ['mailbox:inbox', 'mail', false],
            'a child of the current route' => ['mail', 'mail:inbox', false],
            'a pattern ending in a colon' => ['mail:inbox', 'mail:', false],
            'a pattern ending in a dot' => ['mail.open', 'mail.', false],
            'an empty pattern' => ['mail:inbox', '', false],
            'a plain name against a plain pattern' => ['home', 'hom', false],
            'no patterns' => ['mail:inbox', [], false],
            'a later segment alone' => ['mail:inbox', 'inbox', false],
        ];
    }

    /**
     * @param string|list<string> $patterns
     */
    #[Test]
    #[DataProvider('patterns')]
    public function itMatchesByWholeSegments(string $name, string|array $patterns, bool $expected): void
    {
        self::assertSame($expected, $this->on($name)->is($patterns));
    }

    #[Test]
    public function anUnnamedRouteMatchesNothing(): void
    {
        $current = new CurrentRoute();
        $current->set(new MatchedRoute(new Route(['GET'], '/x', ['x'], static fn(): null => null), []), new Uri('/x'));

        self::assertNull($current->name());
        self::assertFalse($current->is(''));
        self::assertSame('/x', $current->url());
    }

    #[Test]
    public function isPerRequestAndInheritedByChildCoroutines(): void
    {
        $attributes = new ReflectionClass(CurrentRoute::class)->getAttributes(Scoped::class);

        self::assertTrue(($attributes[0] ?? null)?->newInstance()->inherit);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function on(string $name, array $params = [], string $url = '/'): CurrentRoute
    {
        $current = new CurrentRoute();
        $current->set(new MatchedRoute(new Route(['GET'], '/x', ['x'], static fn(): null => null)->name($name), $params), new Uri($url));

        return $current;
    }
}
