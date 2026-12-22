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
| `phpdot/attribute` | `^0.7` |
| `phpdot/contracts` | `^0.7` |
| `psr/container` | `^2.0` |
| `psr/http-factory` | `^1.0` |
| `psr/http-message` | `^2.0` |
| `psr/http-server-handler` | `^1.0` |
| `psr/http-server-middleware` | `^1.0` |

`phpdot/container` is a dev-only suggestion: the container attributes are inert until a phpdot application
reflects them.

## Installation

```bash
composer require phpdot/routing
```

## Usage

In a phpdot application the package's provider (`RoutingDefinitions`) builds the router from
`config/routing.php`:

| Key | Default | Meaning |
|---|---|---|
| `url` | `''` | The address people open the site at; empty, `url()` returns paths |
| `basePath` | `''` | The path the site is mounted under |
| `paths` | `[]` | The folders scanned for route providers (a project adds its development-only folders by its environment) |
| `uniqueNames` | `true` | Two routes sharing a name stop the boot |

It binds the one `RouteDiscovery` that mounted the router, so `routing:list` names each route's provider. The scan
is a discovery (`RouteProviders`, kept as `routing.providers`): after `php dot optimize` the router is mounted from
the kept list of providers, in the same order, without scanning; `optimize:clear` scans again. The kept list holds
the folders it came from: when config names others (optimize ran under another environment), the boot stops. By hand:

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

### Sealed ids

An id in a URL is sealed: the address bar, the history and a shared link never show it, and a
guessed or copied-together id opens nothing.

```php
$router->get('/notes/{id:uuid|sealed}', [NoteController::class, 'show'])->name('notes.show')->seals('notes.note');
$router->get('/notes/{id:uuid|sealed}/edit', [NoteController::class, 'edit'])->name('notes.edit')->seals('notes.note');

$router->url('notes.show', ['id' => $note->id]);   // https://example.com/notes/v1.1.Hk3…
```

- `{id:uuid|sealed}` means **sealed, carrying a uuid** — never "a uuid or a sealed value". The
  type before `|sealed` is required and is what the opened value must be (`int`, `uuid`, or any
  registered type). A plain id in that place is a 404.
- `->seals('notes.note')` names the thing the id belongs to, with the application in front. It
  is the purpose the id is sealed for, passed to the cipher as it is: one sealed id works on
  every route sealing for `notes.note` (show, edit, delete) and on no other. A route with
  several sealed parameters names each: `->seals(['id' => 'notes.note', 'folder' => 'notes.folder'])`.
  A group names it once for its routes — `$router->group('/notes', ...)->seals('notes.note')` — a
  route's own `seals()` wins over its group's, and an inner group over an outer one. Naming a
  purpose where nothing is sealed (a route, or a group none of whose routes seals a parameter)
  is an error at boot.
- The router opens the id before any middleware or controller: the controller receives the
  plain id, an `int` as an int. What does not open, was sealed for another thing, or opens to
  something that is not of the declared type is a 404 that reaches nothing.
- `url()` and `path()` seal the id; a value that is not of the declared type is refused. The
  same id seals to a different text every time, and every one of them opens.
- Sealing needs a `PHPdot\Contracts\Crypt\CipherInterface` in the container (`phpdot/crypto`).
  A sealed parameter with no type, no purpose or no cipher is an error, never a 404.
- Only parameters marked `|sealed` are sealed: page numbers, slugs and names stay as they are.
  The exposed route templates keep `{id}`; the page fills it with a sealed id the server gave
  it, which the application makes with `$cipher->encrypt($id, 'notes.note')`.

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

### Host parameters

A route, group or scope host may hold parameters, written as path parameters are, with the same types and
`where()` conditions. The package fixes no name: whatever is between the braces comes back under that name.

```php
$router->group('', function (RouteGroup $group): void {
    $group->get('/notes/{id:uuid}', [NotesController::class, 'show'])->name('notes.show');
})->host('{workspace:slug}.example.com');

$request->getAttribute('workspace');            // 'acme' on acme.example.com
$router->url('notes.show', ['id' => $id]);      // https://acme.example.com/notes/… (the current request's)
$router->url('notes.show', ['id' => $id, 'workspace' => 'other']);
```

- A label is either written as it is or one whole parameter (`w-{x}` is refused); a parameter matches
  one DNS label only, never a dot, read in lower case. A port, when written, must be the request's own.
  Exact hosts match as before. Sealed, optional and wildcard parameters cannot be a host's.
- The values are request attributes and part of `_route_params` (and `CurrentRoute::params()`), beside
  the path's. They are not handler arguments: a handler gets the request and the path's values, so a
  group moved onto a host pattern keeps every handler's signature.
- A name both in the host and in the path is refused when the routes are compiled.
- `url()` fills a host parameter from what is given, else from the current request's own value
  (`CurrentRoute::hostParams()`, per request, never kept on the router), else throws naming the route and
  the parameter. A value that is not one lower-case label of its type throws: it can never move a link
  onto another host.
- One path may be served on several hosts, each by its own route: the most precise route whose host
  matches the request answers (an exact host first, then a host pattern, then a route with no host). The
  same method and path twice on one host, or twice with no host, is refused when the routes are compiled.
  A route cannot hold a host pattern beside other hosts: give each its own route.
- `Router::host()` puts every route registered after it on that host; `RouteGroup::host()` and
  `->hosts()` reach only the group's own routes.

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
window.phpdot.route('mail.open', {id: 5}, {tab: 'all'})   // "https://example.com/mail/5?tab=all"
```

A host pattern stays a placeholder in the map (`https://{workspace}.example.com/notes/{id}`): `route()`
fills it from what is given, else from the page's own host, as `url()` does on the server; a missing value,
or one that is not one lower-case label, throws. The map carries no types, so the page checks a host value is one label
and leaves its type (`{shard:int}`) to the server.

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

It answers phpdot/contracts' `CurrentRouteNameInterface`, which the access log of phpdot/http-middleware reads: a
request attribute set by the router would never reach a middleware that wraps it.

The router fills it when a route matches, if its container holds one; with phpdot/container it is one
instance per request, shared with child coroutines. On a 404 or 405 it stays empty: `name()` is null and
`is()` is false, so an error page renders without special cases. `url()` is the address asked for, moved
onto the configured host — the request's own `Host` never reaches it.

## Architecture

Route providers are mounted through `Router::provide($provider)`, which calls the provider's `routes()`. A router
that knows more kinds of route overrides it to ask the provider for those too (phpdot/routing-rt asks a
`SocketRouteProviderInterface` for its socket routes).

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
