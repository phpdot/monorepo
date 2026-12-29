# phpdot/monorepo

PHPdot framework monorepo — every phpdot package, developed and tested together, published as
read-only per-package mirrors.

## Packages

Every package in this monorepo is published as a read-only mirror at `github.com/phpdot/<name>`:

| Package | Description |
|---|---|
| [`phpdot/ai`](packages/ai) | LLM client layer for the PHPdot ecosystem — one streaming turn API over the two wire shapes that matter (Anthropic /messages and OpenAI-compatible /chat/completions), with tools, usage, and mid-turn cancellation, on ext-curl that yields coroutines under Swoole hooks. |
| [`phpdot/attribute`](packages/attribute) | PHP 8 attribute scanning, caching, and discovery. Standalone. |
| [`phpdot/bun`](packages/bun) | A PHP wrapper around the Bun binary (oven-sh/bun, MIT licensed): manages a hidden Bun runtime and exposes its CLI as console commands. |
| [`phpdot/cache`](packages/cache) | PSR-16 cache with pluggable drivers for modern PHP. |
| [`phpdot/cast`](packages/cast) | Narrowing casts for values that arrive as mixed, with the default as the caller's argument. |
| [`phpdot/cdc`](packages/cdc) | Database changes as events: a drain that turns change messages into RowChanged and RowLate for the listeners of each table. |
| [`phpdot/config`](packages/config) | Typed, cached, dot-notation configuration for modern PHP. |
| [`phpdot/console`](packages/console) | Attribute-driven console command discovery on Symfony Console. |
| [`phpdot/container`](packages/container) | Server-agnostic service scoping for PHP-DI |
| [`phpdot/container-swoole`](packages/container-swoole) | Swoole context provider and per-request dispatcher for phpdot/container |
| [`phpdot/contracts`](packages/contracts) | Shared interfaces for the PHPdot ecosystem |
| [`phpdot/crypto`](packages/crypto) | Encryption, signing, tokens and keys: every value sealed or signed for one purpose, with key rotation. |
| [`phpdot/database`](packages/database) | Query builder, schema management, and migrations for PHP. Built on Doctrine DBAL. |
| [`phpdot/env`](packages/env) | Typed, schema-validated, immutable .env configuration for modern PHP. |
| [`phpdot/error`](packages/error) | Structured error codes with context, translatable messages, and uniform output across every channel. |
| [`phpdot/error-handler`](packages/error-handler) | Modern error handler with debug pages, RFC 9457 JSON errors, customizable renderers, solution providers, and PSR-15 middleware. |
| [`phpdot/event`](packages/event) | PSR-14 event dispatcher with attribute-based listener discovery, async dispatch, ordering, and persistence abstraction. |
| [`phpdot/event-outbox`](packages/event-outbox) | Reliable background listeners for phpdot/event: publications recorded in the caller's transaction, relayed, and run once with retries. |
| [`phpdot/filesystem`](packages/filesystem) | Coroutine-safe, PSR-native file storage for the PHPdot ecosystem: local and S3-compatible (AWS S3, Cloudflare R2, MinIO, DigitalOcean Spaces) over a PSR-18 + SigV4 client, with typed streams, resumable chunked uploads and first-class progress. |
| [`phpdot/http`](packages/http) | PSR-7 HTTP messages, responses, and uploads for modern PHP. |
| [`phpdot/http-client`](packages/http-client) | The application's outbound PSR-18 HTTP client for the PHPdot ecosystem: symfony/http-client with a connect, an idle and a total timeout from config. |
| [`phpdot/http-middleware`](packages/http-middleware) | PSR-15 middlewares for PHPdot. |
| [`phpdot/iam`](packages/iam) | Identity and access management for the PHPdot ecosystem — staged policy-driven authentication, typed permissions, and policy-class authorization. No policy engine, no DSL. |
| [`phpdot/i18n`](packages/i18n) | Internationalization with ICU MessageFormat, pluggable loaders, PSR-16 caching. |
| [`phpdot/imap`](packages/imap) | Enterprise-grade IMAP4rev1/IMAP4rev2 protocol library for PHP |
| [`phpdot/jwt`](packages/jwt) | Signed tokens on firebase/php-jwt: key sets that follow an issuer's rotation, claims checks, an algorithm allow-list per key, signing and JWKS publishing. |
| [`phpdot/logs`](packages/logs) | Tracer, span, and pending-log core implementing the contracts observability boundary. |
| [`phpdot/mail`](packages/mail) | Coroutine-safe transactional email for the PHPdot ecosystem: a fluent, immutable message builder over any symfony/mailer transport. |
| [`phpdot/mail-parser`](packages/mail-parser) | Zero-dependency RFC-compliant EML/email parser for PHP 8.5+ |
| [`phpdot/mcp`](packages/mcp) | Model Context Protocol server for the PHPdot ecosystem — attribute-discovered tools, permission-filtered exposure per actor, Streamable HTTP through the official SDK, sessions shared across Swoole workers. |
| [`phpdot/mongodb`](packages/mongodb) | Resilient MongoDB client with fluent CRUD builders, Document object, exception translation, and query logging. |
| [`phpdot/oauth2-client`](packages/oauth2-client) | An OAuth 2.0 and OpenID Connect client: the authorization-code flow, sign-in by ID token, and long-lived connections whose tokens are kept sealed and refreshed by one daemon. |
| [`phpdot/package`](packages/package) | Package discovery and definition loading for the PHPdot container. |
| [`phpdot/password`](packages/password) | Passwords: Argon2id hashing with a rotating pepper, an acceptance policy (length, patterns, common, personal, breached) and a k-anonymity breach lookup. |
| [`phpdot/path`](packages/path) | Project-root discovery and named path resolution for PHPdot, configured via phpdot/config. |
| [`phpdot/pool`](packages/pool) | Generic coroutine-safe connection pool for Swoole. Holds any object. Channel-based with idle cleanup, optional heartbeat, and leak prevention. |
| [`phpdot/psr3-bridge`](packages/psr3-bridge) | PSR-3 logger bridge into the PHPdot writer pipeline. |
| [`phpdot/qrcode`](packages/qrcode) | Coroutine-safe QR code generation with SVG, PNG and data-URI renderers for the PHPdot ecosystem. |
| [`phpdot/rabbitmq`](packages/rabbitmq) | RabbitMQ client for PHP: publish, consume, retry, dead letter, topology. |
| [`phpdot/rate-limit`](packages/rate-limit) | A fixed-window rate limiter that counts before it allows, atomic in its store, with a client key and an HTTP middleware. |
| [`phpdot/realtime`](packages/realtime) | Real-time WebSocket engine — rooms, channels, presence, broadcast. Transport-agnostic: depends only on phpdot/contracts, never a concrete server. |
| [`phpdot/redis`](packages/redis) | Coroutine-safe Redis client wrapping ext-redis with auto-reconnect, exponential backoff, exception translation, and a pool connector for phpdot/pool. |
| [`phpdot/routing`](packages/routing) | High-performance segment-trie routing for PHP. PSR-7/15/17 compliant. |
| [`phpdot/routing-rt`](packages/routing-rt) | Real-time routing for WebSocket and SSE — extends phpdot/routing. |
| [`phpdot/scheduler`](packages/scheduler) | Distributed cron-style scheduler: an atomic store claim with lease heartbeats and fencing guarantees exactly one server runs each task, with first-class run history. |
| [`phpdot/server`](packages/server) | Swoole HTTP, WebSocket, and TCP server for PSR-15 handlers. |
| [`phpdot/session`](packages/session) | Secure session management with pluggable handlers, flash data, CSRF tokens, and PSR-15 middleware. |
| [`phpdot/sheets`](packages/sheets) | Fast, streaming, low-memory XLSX reader and writer with charts, images, conditional formatting and data validation built in. |
| [`phpdot/smtp-gateway`](packages/smtp-gateway) | SMTP access gateway for PHP: accepts email from users' clients over SMTP, stores it, hands it to a transport. |
| [`phpdot/template`](packages/template) | Swoole-safe Twig integration with auto-discovered extensions for the PHPdot ecosystem. |
| [`phpdot/totp`](packages/totp) | Coroutine-safe, zero-dependency HOTP/TOTP (RFC 4226 / RFC 6238) with provisioning URIs for the PHPdot ecosystem. |
| [`phpdot/translatable`](packages/translatable) | Translated content in the database: the languages a project speaks, one translation per field and language, read through one view in the request's language with the default as fallback. |
| [`phpdot/tracelog`](packages/tracelog) | Channel-based log backend: handlers, formatters, and fail-closed record encryption. |
| [`phpdot/validator`](packages/validator) | Strict, type-safe validation with structured error codes for the PHPdot ecosystem. |
| [`phpdot/webauthn`](packages/webauthn) | WebAuthn and passkeys for the PHPdot ecosystem — a production wrap of web-auth/webauthn-lib: ceremony orchestration, single-use challenges, duplicate-credential refusal, counter discipline, and an exception fence, with host-owned storage. |

## How it works

- Packages live in `packages/<name>/`, each a complete Composer package that also stands alone: `bin/check` copies each
  one out of the tree, installs it by itself and runs its tests, static analysis and code style.
- Work is pushed to `next`. The pipeline checks the commit once, then moves `main` to it, so `main` only ever holds
  commits that passed. It is the development version of every package, `dev-main`, under the alias of the coming minor.
  A released line is a branch of its own, `0.8`, reached the same way through `next-0.8`.
- Each package's history is then split (`git subtree split`) and fast-forwarded to `phpdot/<name>`, with the original
  authors, dates and messages. No push to a mirror is ever forced: a refused one means the mirror has diverged.
- Every tool, library, extension and service has an exact version here, and updates come as their own commits. A new
  version somewhere else never changes the result of a commit.

## Adding a package

1. Create the empty mirror repository `phpdot/<name>`: public, no README, no license, with the two rulesets every mirror
   has (`immutable-tags`, `sole-pusher-main`). The pipeline names a mirror that is missing.
2. Add `packages/<name>/` with the files `bin/check --fast` asks for, and map it in the root `composer.json`
   (`autoload`, `autoload-dev`, `replace`). A dependency new to the tree goes into the root `composer.json` too, which
   is what locks its version.
3. Run `bin/check <name>`, then push to `next`. The mirror is filled by the first pipeline that passes.
4. Submit the mirror to Packagist, once.

## Development

```bash
composer install
git config core.hooksPath .githooks   # once per clone: bin/check --fast before every push

bin/check redis iam    # these packages
bin/check              # every package, exactly as the pipeline does
bin/check --fast       # only the tree: manifests, README tables, declared dependencies

bin/link ~/www/project              # the project's vendor/phpdot/* become links to this tree
bin/link ~/www/project --rollback   # and back to the versions of its composer.lock
```

`bin/check` starts the services the packages need from `docker-compose.yml`. They listen on 127.0.0.1, on ports shifted
off the usual ones (mysql 3307, postgres 5433, redis 6380, rabbitmq 5673, mongodb 27018 and 27019, mailpit 1026, s3 9002); the
variable of a service moves it. A test that skips because its service is missing is a failure. PHP, the extensions and
Composer have to be at the versions in `.github/versions.env`.

What is particular to your machine goes in `.check.local`, which git ignores: a port that is taken, or the extensions
built beside the ones your own PHP keeps. [CONTRIBUTING.md](CONTRIBUTING.md#the-check-on-your-machine) says how.

See [CONTRIBUTING.md](CONTRIBUTING.md) for the conventions and for how releases are cut.

## License

MIT
