<?php

declare(strict_types=1);

/**
 * To::flatten turns a request into the one array a service is handed: the body (JSON or form), a list's envelope
 * folded in, the query last.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cast\Tests\Unit;

use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use PHPdot\Cast\To;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FlattenTest extends TestCase
{
    #[Test]
    public function aFormBodyIsReadAsParsed(): void
    {
        $request = new ServerRequest('POST', '/me/name')->withParsedBody(['name' => 'Ada', 'short_name' => '']);

        self::assertSame(['name' => 'Ada', 'short_name' => ''], To::flatten($request));
    }

    #[Test]
    public function aJsonBodyIsReadFromTheStreamWhenNothingParsedIt(): void
    {
        $request = new ServerRequest('POST', '/notes')->withBody(Stream::create('{"title":"Plan","done":true}'));

        self::assertSame(['title' => 'Plan', 'done' => true], To::flatten($request));
    }

    #[Test]
    public function aJsonBodyWinsOverAParsedOne(): void
    {
        $request = new ServerRequest('POST', '/notes')
            ->withBody(Stream::create('{"title":"From JSON"}'))
            ->withParsedBody(['title' => 'From the form']);

        self::assertSame(['title' => 'From JSON'], To::flatten($request));
    }

    #[Test]
    public function aBodyThatIsNotAnArrayIsEmpty(): void
    {
        self::assertSame([], To::flatten(new ServerRequest('POST', '/x')->withBody(Stream::create('"text"'))));
        self::assertSame([], To::flatten(new ServerRequest('GET', '/x')));
    }

    #[Test]
    public function theFilterIsFoldedIntoTheTopLevel(): void
    {
        $request = new ServerRequest('POST', '/contacts')->withParsedBody(['filter' => ['status' => 'open', 'q' => 'ada'], 'page' => 2]);

        self::assertSame(['status' => 'open', 'q' => 'ada', 'page' => 2], To::flatten($request));
    }

    #[Test]
    public function theMetaCursorIsReadAsAfter(): void
    {
        $request = new ServerRequest('POST', '/contacts')->withParsedBody(['_meta' => ['cursor' => 'c-9', 'limit' => 50]]);

        self::assertSame(['cursor' => 'c-9', 'limit' => 50, 'after' => 'c-9'], To::flatten($request));
    }

    #[Test]
    public function anAfterGivenBesideTheCursorIsKept(): void
    {
        $request = new ServerRequest('POST', '/contacts')->withParsedBody(['_meta' => ['cursor' => 'c-9', 'after' => 'a-1']]);

        self::assertSame('a-1', To::flatten($request)['after']);
    }

    #[Test]
    public function theMetaSortIsReadAsSortAndDirection(): void
    {
        $down = new ServerRequest('POST', '/contacts')->withParsedBody(['_meta' => ['sort' => ['field' => 'name', 'dir' => -1]]]);
        $up = new ServerRequest('POST', '/contacts')->withParsedBody(['_meta' => ['sort' => ['field' => 'name']]]);
        $none = new ServerRequest('POST', '/contacts')->withParsedBody(['_meta' => ['sort' => ['field' => ' ']]]);
        $plain = new ServerRequest('POST', '/contacts')->withParsedBody(['_meta' => ['sort' => 'name']]);

        self::assertSame(['sort' => 'name', 'dir' => 'desc'], To::flatten($down));
        self::assertSame(['sort' => 'name', 'dir' => 'asc'], To::flatten($up));
        self::assertSame([], To::flatten($none));
        self::assertSame(['sort' => 'name'], To::flatten($plain));
    }

    #[Test]
    public function theQueryComesLastAndNeverOverridesTheBody(): void
    {
        $request = new ServerRequest('POST', '/contacts?page=9&view=table')->withQueryParams(['page' => '9', 'view' => 'table'])->withParsedBody(['page' => 2]);

        self::assertSame(['page' => 2, 'view' => 'table'], To::flatten($request));
    }

    #[Test]
    public function theFilterWinsOverTheMetaAndTheMetaOverTheBody(): void
    {
        $request = new ServerRequest('POST', '/contacts')->withParsedBody([
            'filter' => ['limit' => 'from filter'],
            '_meta' => ['limit' => 'from meta', 'after' => 'from meta'],
            'after' => 'from body',
        ]);

        self::assertSame(['limit' => 'from filter', 'after' => 'from meta'], To::flatten($request));
    }
}
