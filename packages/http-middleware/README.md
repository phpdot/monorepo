# phpdot/http-middleware

PSR-15 middlewares for PHPdot. Each is a small, framework-agnostic middleware that plugs into any
PSR-15 pipeline.

| Class | Does |
|---|---|
| `Pipeline` | The PSR-15 dispatcher: runs a middleware list (outermost first) around a final handler. Itself a `RequestHandlerInterface`, so pipelines nest and any transport serves one directly. Stateless per call — one shared instance is coroutine-safe under Swoole. |
| `LazyMiddleware` | Holds a middleware's class name and resolves it from a PSR-11 container inside each request, so a request-scoped middleware is never shared through a pipeline built once per worker. |
| `TraceparentMiddleware` | Owns the W3C trace context: continues the trace the caller sent in `traceparent`/`tracestate`, or starts one, runs the rest of the pipeline inside its root span, and names that span in the response's `traceparent`. |
| `StaticFiles` | Serves mapped folders and single files from disk with per-folder headers, ETag/304, `nosniff`, and a plain 404 for anything else under them. |
| `CsrfMiddleware` | Refuses every request that is not `GET`, `HEAD` or `OPTIONS` unless it carries the CSRF token of its session; throws `CsrfTokenMismatch` (403) for the error handler to render. |
| `JsonRedirects` | Answers a request that accepts JSON with `{"redirect": "<Location>"}` (200) in place of a redirect, keeping its cookies, so a script is told where to go instead of silently following. |
| `LocaleMiddleware` | Sets the language of the request from a chain of resolvers: the first one that finds a supported language wins. Ships `Locale\AcceptLanguage`, which reads the browser's header with its quality values. |
| `Security\SecurityHeaders` | Adds the security headers (CSP, HSTS, frame, sniffing, referrer, opener, resource and permissions policies, `no-store`) to every response, secure by default and never overwriting a header already set. |
| `JsonBodyMiddleware` | Decodes `application/json` request bodies into the request's parsed body; refuses malformed JSON by throwing `MalformedJsonBody` (400). |
| `AjaxMiddleware` | Restricts a route to script-issued requests; a browser navigating to it gets a 404. A convenience, not a security control — the signals are client-supplied. |

## Table of Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Testing](#testing)
- [License](#license)

## Requirements

| Requirement | Constraint |
|---|---|
| PHP | `>= 8.5` |
| `phpdot/contracts` | `^0.7` |
| `phpdot/logs` | `^0.7` |
| `psr/container` | `^2.0` |
| `psr/http-factory` | `^1.0` |
| `psr/http-message` | `^2.0` |
| `psr/http-server-handler` | `^1.0` |
| `psr/http-server-middleware` | `^1.0` |

Bring any PSR-7/PSR-17 implementation (for example
[phpdot/http](https://github.com/phpdot/http)).

## Installation

```bash
composer require phpdot/http-middleware
```

## Usage

### Pipeline

Compose middlewares around a final handler; the pipeline is itself a PSR-15 handler:

```php
use PHPdot\HttpMiddleware\JsonBodyMiddleware;
use PHPdot\HttpMiddleware\Pipeline;

$pipeline = new Pipeline(
    [new JsonBodyMiddleware()],
    $appHandler,
);

$response = $pipeline->handle($request);
```

Middlewares run in list order — the first is outermost. Each may short-circuit by returning a
response without delegating; when every middleware delegates, the final handler runs. Pipelines
nest: a `Pipeline` is a valid final handler for another `Pipeline`.

### JsonBodyMiddleware

For requests with a `application/json` content type, it decodes the body and exposes it via
`getParsedBody()`; non-JSON or empty bodies pass straight through. It builds no response: a malformed body
throws `Exception\MalformedJsonBody` (`getStatusCode()` 400, `getErrorCode()` `malformed_json_body`), so
place it behind the error handler, which renders the refusal in the application's one error shape:

```php
use PHPdot\HttpMiddleware\JsonBodyMiddleware;
use PHPdot\HttpMiddleware\Pipeline;

$pipeline = new Pipeline(
    [new JsonBodyMiddleware()],
    $appHandler,
);
```

```php
// Downstream, the decoded body is available as the parsed body:
$data = $request->getParsedBody();
```

### LazyMiddleware

A pipeline is usually built once and then serves every request. A middleware that must be fresh per
request — one holding request-scoped state — is listed by class name and resolved from a PSR-11 container
inside each request:

```php
use PHPdot\HttpMiddleware\LazyMiddleware;
use PHPdot\HttpMiddleware\Pipeline;

$pipeline = new Pipeline(
    [new LazyMiddleware($container, SessionMiddleware::class)],
    $appHandler,
);
```

If the container returns anything that is not a PSR-15 middleware, `process()` throws
`PHPdot\HttpMiddleware\Exception\InvalidMiddlewareException`.

### StaticFiles

Not wired by the package: in a phpdot application Swoole's static handler (or the proxy in front) serves
`public/`. A file that exists there is served, anything else reaches PHP, as nginx's `try_files`. `StaticFiles` is
for a setup with neither.

Serves files from disk. Each entry is a folder, or a single file, under the root, mapped to the headers its
files get:

```php
use PHPdot\HttpMiddleware\StaticFiles;

new StaticFiles('/var/www/app/public', [
    '/build'       => ['Cache-Control' => 'public, max-age=31536000, immutable'],
    '/img'         => ['Cache-Control' => 'public, max-age=86400'],
    '/img/mail'    => ['Cross-Origin-Resource-Policy' => 'cross-origin'],
    '/favicon.svg' => [],
], $responseFactory);
```

- Every file is sent with `X-Content-Type-Options: nosniff`, an `ETag`, and `Cache-Control: no-cache` unless
  its entry says otherwise; a matching `If-None-Match` is answered `304`.
- The longest matching entry wins, whatever the order of the map. A folder inherits the headers of the mapped
  folders above it and overrides a header by naming it again: `/img/mail` above is cached for a day and
  readable cross-origin.
- Only `GET` and `HEAD`, only files inside the entry they matched, and only these kinds: css, js, map, json,
  svg, png, jpg, webp, ico, woff2, woff. Anything else asked under an entry is a plain `404`; a path outside
  the map goes to the next handler.

### CsrfMiddleware

Deny by default: every method except `GET`, `HEAD` and `OPTIONS` must carry the token of its session, in the
`X-CSRF-Token` header or the `_token` body field. The session is read from the request attribute the session
middleware sets (`session` by default), as a `PHPdot\Contracts\Session\SessionInterface`.

```php
use PHPdot\HttpMiddleware\CsrfMiddleware;

new CsrfMiddleware();                 // or new CsrfMiddleware($tracer) to log each refusal
```

It builds no response. A refused request throws `Exception\CsrfTokenMismatch`, which answers `403` from
`getStatusCode()` and `csrf_token_mismatch` from `getErrorCode()`; place the middleware behind the error
handler, and behind the session middleware and the body parser. A request refused for carrying no token
mints none, so it leaves no session behind.

`translations/en/http.php` holds the English text of the refusal under its error code
(`http.errors.csrf_token_mismatch`). With `phpdot/package` the translator reads it by itself, and an
application replaces it by defining the same key.

### SecurityHeaders

In a phpdot application the package's provider builds it from `config/http-middleware.php`:

| Key | Default | Meaning |
|---|---|---|
| `cspNonce` | `false` | The policy allows inline scripts by the request's nonce (`CspNonce`) |
| `hsts` | `true` | Tell the browser to keep to https for a year; turn off where the site is not served over https |
| `accessLogChannel` | `http` | The channel of the access line |
| `cspForms` | `[]` | Where forms may post besides this site, added to `form-action`: an OAuth provider's sign-in host, since a browser holds the redirect a form's answer makes to the policy too. Each source is checked at boot, as `Csp::forms()` checks it |

By hand, every header is on by default; each has a named method to change it, or switch it off with `false`:

```php
use PHPdot\HttpMiddleware\Security\Csp;
use PHPdot\HttpMiddleware\Security\Headers;
use PHPdot\HttpMiddleware\Security\Hsts;
use PHPdot\HttpMiddleware\Security\SecurityHeaders;

new SecurityHeaders(fn (Headers $h) => $h
    ->csp(fn (Csp $csp) => $csp
        ->images('blob:', 'https:')
        ->connect(Csp::SAME_HOST_WSS)
        ->forms('https://accounts.example')
        ->nonce())
    ->hsts(fn (Hsts $hsts) => $hsts->includeSubDomains()),
    $container,
);
```

| Header | Default | Method |
|---|---|---|
| `Content-Security-Policy` | `default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'` | `csp()` |
| `Strict-Transport-Security` | `max-age=31536000` | `hsts()` |
| `X-Frame-Options` | `DENY` | `frameOptions()` |
| `X-Content-Type-Options` | `nosniff` | `contentTypeOptions()` |
| `Referrer-Policy` | `same-origin` | `referrerPolicy()` |
| `Cross-Origin-Opener-Policy` | `same-origin` | `openerPolicy()` |
| `Cross-Origin-Resource-Policy` | `same-origin` | `resourcePolicy()` |
| `Permissions-Policy` | `camera=(), microphone=(), geolocation=(), payment=()` | `permissionsPolicy()` |
| `Cache-Control` | `no-store` on pages, JSON and redirects that set none | `noStore()` |

A header the response already carries is never overwritten, so a response that needs another value sets its
own. `Csp` methods widen one directive each (`scripts`, `styles`, `images`, `fonts`, `connect`, `media`,
`frames`, `workers`, `forms`); a source holding a space, `;` or `,` is refused. `nonce()` adds the request's
`Security\CspNonce` to `script-src`: the middleware resolves it from the container on each request, so it needs
the container as its second argument, and a template reads the same instance for its script tags.
`Csp::SAME_HOST_WSS` becomes `wss://` plus the host the request was made to.

### TraceparentMiddleware

First in the pipeline, so every other middleware and the error handler run inside the trace:

```php
use PHPdot\HttpMiddleware\TraceparentMiddleware;

new TraceparentMiddleware($traceKernel, $tracer);   // PHPdot\Logs\TraceKernel, TracerInterface
```

The root span is named `METHOD /path`. A `traceparent` that cannot be read starts a fresh trace. The response
names the root span, read before any inner work runs, so a span left open inside never replaces it. A failure
that escapes marks the span as an error and is rethrown.

### AccessLogMiddleware

One line per request on the `http` channel under the stable key `request.handled` (method, path and status
are in the context, never in the key), with the same fields stamped on the root span. Place it inside
`TraceparentMiddleware` and outside the error handler.

```php
use PHPdot\HttpMiddleware\AccessLogMiddleware;

new AccessLogMiddleware(
    $tracer,
    user: fn (): ?string => $currentUserId,                               // logged as user.id
    clientIp: fn (ServerRequestInterface $r): ?string => $resolvedIp,     // logged as client.address
    route: fn (): ?string => $currentRoute->name(),                       // logged as route (+ app)
);
```

The path alone cannot group requests once it carries ids, so the line also names the route. `route` is asked
after the pipeline ran (the router has matched by then); a name written `app:module.action` also gives `app`,
the part before the colon. No route matched: both are left out.

In a phpdot application the package's provider builds it: the route comes from `CurrentRouteNameInterface`
(phpdot/contracts), which phpdot/routing answers, and the channel from `accessLogChannel` in
`config/http-middleware.php`. Without a router bound, the line names no route.

A page that refuses still answers 200. The door marks its answer and the line carries the codes as `refused`;
the middleware takes the mark off, so it never reaches the browser:

```php
use PHPdot\HttpMiddleware\Refused;

return Refused::mark($response, $errors->codes());   // access line: refused: ["EE01001", ...]
```

Without `clientIp` the connected peer (`REMOTE_ADDR`) is logged, which is the proxy when the site sits behind
one; give it the same resolution the application uses, for example `new Request($r, $httpConfig)->ip()` from
phpdot/http. A closure that fails or answers nothing never costs the request its line. Fields: `http.method`,
`url.host`, `url.path`, `url.query`, `http.status_code`, `http.server.duration_ms`, `client.address`,
`user.id`, `user.agent`, `http.referer`, `http.response.bytes`, `route`, `app`, `refused`.

### JsonRedirects

A script's `fetch` follows a redirect on its own and is handed the page behind it — HTML where it expected
JSON, for example the sign-in page after a session expired. For a request whose `Accept` names
`application/json`, a `3xx` response with a `Location` becomes:

```http
HTTP/1.1 200 OK
Content-Type: application/json

{"redirect":"/login"}
```

```php
use PHPdot\HttpMiddleware\JsonRedirects;

new JsonRedirects($responseFactory, $streamFactory);
```

Every `Set-Cookie` of the redirect is kept; the answer is `Cache-Control: no-store`, and both it and the
redirect it replaces carry `Vary: Accept`, so no cache hands one caller the other's answer. A script that asks for a page is redirected as usual, and a
`304` is left alone. `JsonRedirects::wantsJson($request)` answers the same question for a controller.

### LocaleMiddleware

```php
use PHPdot\HttpMiddleware\Locale\AcceptLanguage;
use PHPdot\HttpMiddleware\LocaleMiddleware;

new LocaleMiddleware($translator, [
    new UserPreference($identity),   // yours: any PHPdot\Contracts\I18n\LocaleResolverInterface
    new AcceptLanguage(),
]);
```

`$translator` is any `PHPdot\Contracts\I18n\LocaleAwareInterface`. Resolvers are asked in the order written
and return what they found, untouched (`ar`, `ar-JO`, `fr_FR`) or `null`. The middleware reduces a finding to
its language and checks it against `getSupported()`; an unsupported one moves on to the next resolver. The
first supported language is given to `setLocale()`, once. When no resolver finds one, nothing is set and the
default stays.

`AcceptLanguage` is read against the supported list: `fr-FR, ar;q=0.9, en;q=0.8` picks `ar` when French is
not supported. Quality values order the choice, `q=0` refuses a language, a regional tag falls back to its
language, and `*` accepts the first supported language the header does not name.

A translator that lives per request must be resolved per request: wrap the middleware in `LazyMiddleware`.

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
