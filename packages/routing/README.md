# phpdot/routing

High-performance HTTP routing built on a segment trie: routes compile into a prefix tree, so matching is
proportional to the request path's depth, not the number of routes. Fully PSR-7/15/17 — `Router` is a
PSR-15 `RequestHandlerInterface` with a middleware pipeline, typed route parameters, groups, and reverse
URL generation.

## Table of Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Architecture](#architecture)
- [Testing](#testing)
- [License](#license)

## Requirements

| Requirement | Constraint |
|---|---|
| PHP | `>= 8.5` |
| `psr/container` | `^2.0` |
| `psr/http-factory` | `^1.0` |
| `psr/http-message` | `^2.0` |
| `psr/http-server-handler` | `^1.0` |
| `psr/http-server-middleware` | `^1.0` |

`phpdot/container` is a dev-only suggestion — the `#[Singleton]` attribute on `Router` is inert until a
phpdot application reflects it.

## Installation

```bash
composer require phpdot/routing
```

## Usage

```php
use PHPdot\Routing\Router;

$router = new Router($container, $responseFactory);

$router->get('/users', [UserController::class, 'index']);
$router->get('/users/{id:int}', [UserController::class, 'show']);
$router->post('/users', [UserController::class, 'store']);

$response = $router->handle($request);
```

Route parameters can be typed (`{id:int}`), optional, or catch-all; handlers are `[Controller::class,
'method']` arrays, `Controller::class` strings, or closures. Groups apply a shared prefix, name, and
middleware:

```php
use PHPdot\Routing\Route\RouteGroup;

$router->group('/admin', function (RouteGroup $group) {
    $group->addRoute('GET', '/dashboard', [DashboardController::class, 'index']);
})->middleware(AdminAuthMiddleware::class);
```

`UrlGenerator` builds URLs for named routes in reverse, and PSR-15 middleware runs as a pipeline around
the matched handler.

### Absolute URLs

Tell the router where the application lives and every generated link is a full URL:

```php
use PHPdot\Routing\Route\RouteScope;

$router->setBaseUrl('https://example.com');
$router->addScope(new RouteScope('apps')->host('apps.example.com'));

$router->url('mail.open', ['id' => 5]);   // https://example.com/mail/5
$router->url('apps:inbox');               // https://apps.example.com/inbox  (a route in the apps scope)
```

A route with a host of its own — from its scope or `->host()` — is linked on that host over `https` (the
first one when it has several). Every other route is linked on the base URL. With neither, `url()` returns
a path. The host is configuration only: it is never read from a request, whose `Host` header is chosen by
whoever sent it — a password-reset link built from it would point wherever an attacker liked.
`getUrlGenerator()->path()` returns the path alone.

### Parameter defaults

A parameter can be given a value to link with when the caller passes none — fixed, or computed from the
parameters the caller did pass:

```php
$router->get('/docs/{version}/{page}', $handler)->name('docs')->default('version', 'v2');

$router->url('docs', ['page' => 'intro']);   // /docs/v2/intro
```

### Routes for the browser

`Catalog\RoutesCatalog` serves every route marked `->expose()` as a script the page loads before its own:

```twig
<script src="{{ url('phpdot:routes') }}"></script>
```

```js
window.phpdot.routes   // {"mail.open": "https://example.com/mail/{id}", ...}
```

The address is `/routes-{hash}.js`, where the hash is of the content: it changes only when the routes do,
so the script is served `immutable`. A page opened before a deploy still asks for the old address and gets
the current script with `no-store`. Type constraints are removed from the placeholders (`{id:uuid}` →
`{id}`). Add `vendor/phpdot/routing/src/Catalog` to the directories given to `RouteDiscovery::mount()`, or
call `new RoutesCatalog($responseFactory, $streamFactory)->routes($router)`.

### CurrentRoute

`PHPdot\Routing\CurrentRoute` tells any service which route the request is on, without the request in hand:

```php
$current->name();                 // 'mail.open', or null when nothing matched
$current->params();               // ['id' => 5]
$current->url();                  // https://example.com/mail/5?tab=all — this page, to link back to
$current->is('mail');             // true on 'mail', 'mail:inbox', 'mail.open'
$current->is(['mail', 'calendar']);
```

The router fills it when a route matches, if its container holds one; with phpdot/container it is one
instance per request, shared with child coroutines. On a 404 or 405 it stays empty: `name()` is null and
`is()` is false, so an error page renders without special cases. `url()` is the address asked for, moved
onto the configured host — the request's own `Host` never reaches it.

## Architecture

Registered routes are compiled by `RouteCompiler` into segment sequences and inserted into a trie. On
each request `TrieMatcher` walks the trie by path segment, producing a `RouteMatch` (or a
`MethodNotAllowed` when the path exists under a different method). `Router` then runs the route's PSR-15
middleware pipeline and invokes the handler, resolving it through the container.

```mermaid
graph TD
    REG["Route registration<br/><br/>get / post / group / name"]
    COMPILER["RouteCompiler + PatternRegistry<br/><br/>pattern → segments"]
    COLLECTION["RouteCollection → trie<br/><br/>TrieNode prefix tree"]
    REQ["PSR-7 request → Router (PSR-15 handler)"]
    MATCHER["TrieMatcher<br/><br/>walk by segment → RouteMatch / MethodNotAllowed"]
    PIPE["Middleware pipeline → handler<br/><br/>resolved via the container"]

    REG --> COMPILER
    COMPILER --> COLLECTION
    REQ --> MATCHER
    COLLECTION --> MATCHER
    MATCHER --> PIPE
```

## Testing

```bash
composer install
composer test        # PHPUnit
composer analyse     # PHPStan, level max + strict rules
composer cs-check    # PHP-CS-Fixer
composer check       # All three
```

## License

MIT.

**This repository is a read-only mirror**, generated by CI from
[phpdot/monorepo](https://github.com/phpdot/monorepo). [Pull requests](https://github.com/phpdot/monorepo/pulls)
and [issues](https://github.com/phpdot/monorepo/issues) belong in the monorepo.
