# phpdot/iam

> **This is an experimental package.** The API surface may change in any release without a
> deprecation cycle — pin the constraint and read the release notes before upgrading.

Identity and access management for the PHPdot ecosystem: staged, policy-driven authentication
(password plus any further factors, resumed across requests), typed permission keys declared as
attributes and mirrored into storage, and policy-class authorization over explicit identity and
typed resource objects. No policy engine, no DSL — a permission is membership, a policy is a class
you wrote.

## Table of Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Devices, sessions and remember-me](#devices-sessions-and-remember-me)
- [Signing in](#signing-in)
- [The second step](#the-second-step)
- [Passkeys](#passkeys)
- [A code by e-mail](#a-code-by-e-mail)
- [Signing in with a provider](#signing-in-with-a-provider)
- [Storage contract](#storage-contract)
- [Architecture](#architecture)
- [Testing](#testing)
- [License](#license)

## Requirements

| Requirement | Constraint |
|---|---|
| PHP | `>= 8.5` |
| `ext-mbstring` | `*` |
| `phpdot/attribute` | `^0.8` |
| `phpdot/console` | `^0.8` |
| `phpdot/contracts` | `^0.8` |
| `psr/clock` | `^1.0` |
| `psr/container` | `^2.0` |
| `psr/event-dispatcher` | `^1.0` |
| `psr/http-factory` | `^1.0` |
| `psr/http-message` | `^2.0` |
| `psr/http-server-handler` | `^1.0` |
| `psr/http-server-middleware` | `^1.0` |
| `psr/simple-cache` | `^3.0` |
| `symfony/clock` | `^8.0` |
| `symfony/console` | `^8.0` |

`phpdot/container` is a dev-only suggestion for the binding attributes; `phpdot/http` and
`phpdot/session` are suggested for hosts wiring the authorization edge as middleware and running
the session-backed authenticator.

## Installation

```bash
composer require phpdot/iam
```

## Usage

Declare permissions on catalog class constants — the constant's value is the key (single source of
truth), the attribute carries the metadata. App code references the constant, so a mistyped
permission is a static-analysis error, not a silent deny. `iam:permission:sync` finds them in the
folders `iam.discoveryPaths` names (`config/iam.php`) and mirrors them into storage at deploy; with
no folder named it refuses, since every stored permission would read as orphaned:

```php
use PHPdot\Iam\Authorization\Attribute\Permission;

final class Permissions
{
    #[Permission(name: 'Edit employees', description: 'Edit employee records')]
    public const string EmployeeEdit = 'hr.employee.edit';

    #[Permission(name: 'Restart the server', root: true)]
    public const string ServerRestart = 'system.server.restart';
}
```

Authorization is two verbs on the scoped `AuthorizerInterface` — possession (`has`, `hasAny`,
`hasAll`) and policy (`can`). Every verb fails closed: an empty permission list answers `false`,
an unknown key is a grant nobody holds, and a context with no identity denies everything.

```php
$authorizer->has('hr.employee.edit');
$authorizer->hasAll(['hr.employee.edit', 'hr.employee.view']);
$authorizer->can(SalaryVisiblePolicy::class, $identity, $employeeResource);
```

Authentication is staged: each stage proves one factor, an `AuthenticationPolicy` decides how many
factors a login needs, and a half-finished login parks in the pending-auth store — namespaced away
from the authenticated session, expiring after a TTL — until the remaining factors arrive or the
attempt fails. Every attempt runs through a `LoginThrottleInterface` seam: a closed throttle
refuses before any stage (and its Argon2id cost) runs; bind a cache- or table-backed limiter, the
default lets everything through.

```php
$engine->attempt(new PasswordCredentials($email, $password)); // → pending, OTP expected
$engine->attempt(new OtpCredentials($code));                  // → authenticated
```

The `iam:*` CLI (over `phpdot/console`) administers the result: `iam:permission:sync`,
`iam:permission:list`, `iam:policy:list`, `iam:role:create`, `iam:role:delete`, `iam:role:grant`,
`iam:role:revoke`, `iam:role:list`, `iam:assign`, `iam:unassign`, `iam:has`, and `iam:why`. Every
command addresses roles and mirrored permissions by id; the list commands take `--q`, `--page`
and `--limit`.

### The HTTP edge

```php
use PHPdot\Iam\Http\IdentityMiddleware;   // puts the signed-in identity, or the guest, on IdentityContext
use PHPdot\Iam\Http\RequireSignedIn;      // lets everyone but the guest through
use PHPdot\Iam\Http\RequireGuest;         // lets only the guest through: sign-up, sign-in
```

- A session whose identity no longer exists, or that the revalidator refuses, is ended the
  moment `SessionAuthenticator::current()` reads it: the keys are removed, the session is
  invalidated, and `session.ended` (`identity_revoked`) is noted on the `security` channel.
- `RequireSignedIn` lets nobody through who is not signed in: it throws `Exception\NotSignedIn`,
  which the error handler renders as 401, whatever was asked for. Whether a page sends the guest to
  a sign-in page, and how it remembers where they were going, is the application's: it catches
  `NotSignedIn` for the requests it calls pages.
- `RequireGuest` sends someone already signed in to the home route (`iam.homeRoute`, default `home`)
  with a 303, whatever the method: a door in front of sign-in has nothing for them. An application
  whose sign-in page carries where the guest was going binds `Http\Contract\SignedInPlaceInterface`:
  it is given the query of the door's address and answers the address to go to, or null for home. The
  query is whatever anyone wrote there, so it answers only with an address it made itself.

### Route guards

Every route answers to one of four guards. A route that states none is **not** open.

```php
use PHPdot\Iam\Http\PermissionMiddleware;
use PHPdot\Iam\Http\RouteGuards;

$router->middleware(RouteGuards::class);                       // once, on the router

$router->group('/hr', function (RouteGroup $hr): void {
    $hr->get('/employees', [EmployeesController::class, 'index']);
})->middleware(PermissionMiddleware::require('hr:employees.view'));   // every permission named

$router->get('/me', [AccountController::class, 'show'])
    ->middleware(PermissionMiddleware::signedIn());            // anyone real, whatever they hold

$router->get('/signin', [SignInController::class, 'form'])
    ->middleware(PermissionMiddleware::public());              // everyone, the guest included

$router->get('/reports', [ReportsController::class, 'index']); // no guard: anyone real
```

| Guard | Who goes through |
|---|---|
| `PermissionMiddleware::require(...)` | Who holds every permission named |
| `PermissionMiddleware::signedIn()` | Anyone real: a signed-in person or an API client |
| `PermissionMiddleware::public()` | Everyone |
| none | Anyone real. A forgotten guard is "anyone signed in", never "everyone" |

- A guest is refused with 401 (`Exception\NotSignedIn`), as `RequireSignedIn` does.
- Someone signed in without the grant is refused with 403 (`Exception\AuthorizationDeniedException`)
  and `access.denied` is noted; they are never sent to a sign-in page they are already past.
- `RouteGuards` must be a middleware of the router: a guard that runs without it throws.
  `RequireSignedIn::class` and `RequireGuest::class` on a route count as that route's guard.
- The route guard is an early check for pages. A service still checks its own permission, so
  every door (form, Ajax, API, MCP) gets the same answer.

### Who is running

Every entry point puts an identity on `IdentityContext` before any application code runs.
Nothing runs as nobody.

| Identity | `type:id` | Who |
|---|---|---|
| `UserIdentity` | `user:<id>` | A signed-in person |
| `GuestIdentity` | `guest` | A request nobody signed in to; `IdentityMiddleware` sets it |
| `ClientIdentity` | `client:<id>` | A machine holding an API key of its own. A token acting for a person is that person's `UserIdentity` |
| `CliIdentity` | `cli:cli` | Whatever is started from the console — a command, a worker, a daemon — whoever starts it; holds `root` |

```php
$context->identity();        // who is running; throws NoIdentityException when nobody was set
$context->authenticated();   // false for the guest, true for everyone else
```

`current()` still answers `null` before an entry point has set anyone; application code calls
`identity()`, so a missing identity is a failure at once and never "no one". The authorizer does
the same: `has()`, `hasAny()`, `hasAll()` and `identity()` throw `NoIdentityException` instead of
answering no.

Where only text travels, an identity is written as `Identities\Actor::key()` writes it —
`user:42`, `client:key-7`, `cli:cli`, `guest` — and read back with `Actor::identity()`.
`Identities\CurrentActor` is bound to `PHPdot\Contracts\Security\CurrentActorInterface`: phpdot/event's
envelope factory asks it who is acting, and seals a background event's envelope with that key, the time and the
current trace. Without iam the factory names `system`.

`Identities\ActorRunner` is bound to `PHPdot\Contracts\Security\ActorRunnerInterface`:
`runAs('user:42', $work)` runs the work as that actor and puts back whoever was running before,
also when the work throws. The actor lives in the running coroutine's own context, so two pieces
of work running at once in one worker never see each other's actor, and a coroutine the work
starts runs as the same actor. A queue worker uses it to run each listener as the event's actor.

A session never becomes a `ClientIdentity`: the identity a session is rebuilt from is a person
or the guest.

### Events

The package dispatches its security events (`RememberTokenReused`, `SecondStepClosed`,
`SecondStepChanged`, `PasskeyCounterWentBack`, `SignInLinkConnected`) through the bound
`Psr\EventDispatcher\EventDispatcherInterface`, when there is one. A dispatch that throws is
never caught here: it fails the operation it belongs to. With an outbox the dispatch is a write
in the caller's transaction, so a failure means the database is failing, and what was done is
rolled back with it. Wrap the operation in a transaction for that to hold.

One of them no application service can wrap: `RememberMeMiddleware` meets a copied cookie in
the pipeline. It asks the container for `PHPdot\Contracts\Database\TransactionInterface`
(bind it to the same `DatabaseConnection` the iam stores hold; `phpdot/database`'s connection implements it) and spends the cookie, signs the device out and raises the
alarm as one unit: an alarm that cannot be recorded leaves the device signed in and the cookie
unspent, and the next request raises it again. With nothing bound the three run in sequence.

### Usernames

```php
$usernames->shaped($name);      // lower-case letters, digits, hyphens; 3–39; no hyphen at either end
$usernames->reserved($name);    // generated-looking, or on the application's list
$usernames->generated($name);   // born with the account, never chosen
$usernames->random();           // "u-k7m3p9xq"
```

Lengths and the prefix come from the `iam` configuration (`usernameShortest`, `usernameLongest`,
`usernamePrefix`, `usernameRandomLength`). The reserved names are the application's: it binds
`Identities\Contract\ReservedUsernamesInterface`, kept where it keeps them (a table seeded with the words its own
addresses use). It is asked for the word as it is read, lower-cased with its hyphens taken out (`Sign-In` arrives as
`signin`); without it bound, `reserved()` throws rather than let a name through.

## Devices, sessions and remember-me

iam never touches the database: it creates no table and runs no migration. Its tables (`iam_sessions`,
`iam_remember_tokens`, `iam_known_devices`, `iam_totp`, `iam_backup_codes`, `iam_signin_codes`, `iam_passkeys`,
`iam_signin_links`; the prefix is the `tablePrefix` setting: `auth.` alone gives `auth.sessions`, `auth.iam_` gives `auth.iam_sessions`) are made by
a migration the project keeps:

```bash
php dot iam:migration     # writes database/migrations/<year>/<month>/<date>_iam_keeps_its_records.php, then the later ones
php dot database:migrate
```

The command writes each migration once, in order, with the table names the configuration gives at that moment; run
again, it finds each by its name and writes only those a project does not have yet. After updating iam, run it again:
`iam_known_devices_remember_their_last_use` adds a known device's `used_at`, the rows already there starting from
when they were made. The file is the project's from then on: put the tables in a schema of
its own, add roles, grants and row level security, and keep `tablePrefix` naming the same tables. The ready stores
need `phpdot/database`; any other store implements the same contracts.

```php
// a sign-in completed: register it, remember the browser
$sessionId = $registry->open($identity->id(), $identity->type(), $deviceScope->current(), $sessionToken, 'password', 86400);
$cookie = $rememberMe->issue($identity->id(), $identity->type(), $deviceScope->current()->id, $sessionId);
$response = $response->withAddedHeader('Set-Cookie', $rememberMe->header($cookie));

// every request: does the session still stand?
$due = $registry->stands($sessionId, $identity->id(), $identity->type());   // null: ended
if ($due === true) {
    $registry->seen($sessionId, 86400);
}

// "my devices": one DeviceEntry per device, this one first
foreach ($signedInDevices->list($id, $type, $thisDevice) as $entry) {
    $entry->browser;    // 'Chrome', or null when not known
    $entry->system;     // 'macOS', or null when not known
    $entry->handheld;   // true for a phone or a tablet
}
$signedInDevices->leave($id, $type, $deviceId, 'signed_out');            // the person signs out here: the device stays known
$signedInDevices->signOut($id, $type, $deviceId, 'signed_out_by_person'); // signed out from the list: the device is forgotten
$signedInDevices->signOutAll($id, $type, $thisSession, null, 'password_changed');
```

- The registry and the token store keep only hashes: a session token and a remember secret are never stored.
- A device is never stored as a sentence. The registry keeps what the browser said (`agent`), and
  `Devices\DeviceLabels` reads its parts from it: `browser()`, `system()` (product names, never translated; null when
  not known) and `handheld()`. The application builds the sentence when it shows one ("Chrome on macOS", or its own
  words for an unknown device) through its translation. `DeviceEntry` carries the three parts already read.
- A remember cookie is spent on every use and replaced. One that comes back after `rememberGraceSeconds` is a copy:
  `RememberMeMiddleware` signs its device out and dispatches `Remember\Event\RememberTokenReused`. It is a background
  event, so the listener that writes to the person can be `async: true`; its envelope names the guest as the actor.
- `RememberMeMiddleware` runs after the request's device is on `DeviceScope` and before `IdentityMiddleware`. It signs
  a remembered browser in through `Remember\Contract\RememberedSignInInterface`, which `Sessions\SignIn`
  implements.
- `Sessions\SessionStanding` answers the realtime `SocketStandingInterface` from the registry; a socket names its
  session in the identity attribute `session`.
- **Signing out keeps the device known.** `Sessions\SignIn::leave()` ends this browser's session and, on this device,
  the identity's other sessions and remember tokens; the next sign-in here asks for no code. It answers the ids of
  the sessions it ended, so what hangs on them (their sockets) can be closed at once. Forgetting a device at
  once is `signOut()` (from the list of devices) and `signOutAll()`.
- **A known device is one used lately.** Every full sign-in and every remembered return stamps the device used;
  `KnownDevices::knows()` is true only for a device not forgotten and used within `knownDeviceDays` (90). It is
  judged when asked: nothing has to run for an unused device to be asked again.
- The device cookie is signed with a `SignerInterface` (`Devices\DeviceCookie`). The address and the place (city
  and country) come from `phpdot/http`'s `Request`: give `DeviceMiddleware` the `HttpConfig`, whose trusted proxies
  and `cityHeader` / `countryHeader` say what is believed. Without it, the address is the peer and there is no place.
- `Http\DeviceMiddleware` does that reading: it runs first, puts the request's device on `DeviceScope` and the
  request's details on the identity context, and sends the device cookie to a browser that has none.
- **The cookies' domain.** The remember and device cookies (`rememberCookie`, `deviceCookie`, `__Host-` names by
  default) stay on the host that set them. To share one sign-in and one device across subdomains, name them
  `__Secure-` and set `cookieDomain` (`.example.com`), with the session cookie on the same domain: both are set and
  cleared with it (`IamConfig::cookieScope()`), since a browser clears a cookie only with the domain it was set
  with. A `__Host-` name with a domain is refused, and so is a domain that is not a host name of two labels or
  more. A site served on an IP leaves it empty.

## Signing in

In a phpdot application the package's provider (`IamDefinitions`) builds the engine from `config/iam.php`:

| Key | Default | Meaning |
|---|---|---|
| `stages` | `['password', 'device']` | The stages a sign-in may go through, by factor: `password`, `device` (the mailed code), `totp`, `backup`, `passkey`, `provider` |
| `policy` | `new-device` | What is asked after the identifying step: `new-device` asks a device iam does not know for a mailed code (`Devices\NewDevicePolicy`); `none` asks nothing |
| `throttle` | `standard` | `standard` is `SignInThrottle` (phpdot/rate-limit, or the boot stops); `none` only by name |
| `cutoffStore` | `null` | The phpdot/cache store cut-offs are kept in; `null` is the cache's default. Never `array`: every worker must see a mark |
| `discoveryPaths` | `[]` | The folders scanned for each app's `Permissions.php`, by the permission catalog and by `iam:permission:sync`; after `php dot optimize` the catalog is built from what was kept (`iam.declarations`) without scanning, held to the same key and policy laws and refused when config names other folders, while `iam:permission:sync` always scans; under `phpdot/server` `Bridge\DeclarationsAtStart` has both catalogs built as the worker starts, so no request waits for the scan |

The application binds who its people are (`CredentialsProviderInterface`, `IdentityReconstructorInterface`), how a
code is mailed (`CodeDeliveryInterface`), whether an account still stands
(`Authentication\Contract\AccountStandingInterface`) and its reserved usernames. With phpdot/webauthn installed,
`Passkeys\PasskeyIdentities` answers webauthn's `WebauthnIdentityProviderInterface` from iam's own passkey handles.

```php
$engine = new AuthenticationEngine($stages, $policy, $pendingStore, $clock, pendingTtl: 300, throttle: $throttle, pendingTries: 5, cutoff: $cutoff);

$result = $engine->attempt(new PasswordCredentials($email, $password));
// authenticated → $signIn->enter($result->identity, 'password')
// pending       → ask for what $result->pendingAuth()->current()->factors() names
// failed        → $result->reason
```

- **The policy says what a sign-in needs.** A requirement names one factor, or several of which any one will do:
  `Requirement::anyOf('totp', 'backup')`. The policy is asked again after every step and is told which factors
  were proven.
- **How long a sign-in waits** for a step is `pendingTtl`, unless its requirement says:
  `Requirement::anyOf('totp', 'backup')->within(300)`. The wait starts when the step is reached. Keep
  `cutoffSeconds` longer than all the steps of one sign-in may wait together.
- **`pendingTries`** is how many wrong proofs one waiting sign-in takes; the last one ends it and the sign-in starts
  over. The default is 1.
- **`Authentication\SignInThrottle`** is the ready `LoginThrottleInterface` (needs `phpdot/rate-limit`). Every
  attempt is counted before anyone is looked for, against the account from this address
  (`throttleAccountAttempts`, 5) and against the address alone (`throttleAddressAttempts`, 20), in a window of
  `throttleSeconds` (900). A guesser closes an account only to their own address. A sign-in that completes, all of
  its steps, forgives the account; a right password alone does not. It needs the client's address: put
  `DeviceMiddleware` in the pipeline and configure the trusted proxies, or every request shares one counter and
  `signin.no_client_address` is logged.
- **The cut-off — pass it whenever a sign-in can wait for a step.** It is optional only so an engine with a single
  step needs no cache. Give the engine a `SignInCutoffInterface` (`Authentication\CacheSignInCutoff`, on any PSR-16
  cache) and a sign-in that is waiting for a step is ended, unread, once the identity was marked after it began.
  `SignedInDevices::signOutAll()` makes the mark; call `mark()` yourself wherever what a waiting sign-in proved
  stops being true, such as a changed password. A mark is kept for `cutoffSeconds` (900).
- **`Sessions\SignIn::enter()`** registers the session. `IdentityRevalidatorInterface` must be
  `Sessions\StandingRevalidator`, which the provider binds: it asks the registry whether the session stands and the
  application's `AccountStandingInterface` whether the account does. With any other revalidator `enter()` throws
  `Exception\SessionsNotChecked`, because an ended session would keep working.
- **Each waiting sign-in has a random id** (`PendingAuth::$id`), given when it begins and kept through its steps: two
  sign-ins begun in the same instant are still two. A code sent for one is never taken as sent for another.
- **The words of a failure.** `translations/en/iam.php` holds English text for every reason a result fails with,
  as `iam.errors.<reason>` (`iam.errors.throttled`, `iam.errors.code_expired`, …). With `phpdot/package` the
  translator reads it by itself, and an application replaces any of them by defining the same key.

## The second step

```php
$second->begin($id, $type);                                   // a fresh secret, sealed, waiting for its first code
$second->address($id, $type, $email)?->reveal();              // otpauth://… for the QR code; needs phpdot/totp's `issuer` (config/totp.php)
$second->waiting($id, $type)?->reveal();                      // the same secret, to type by hand
$codes = $second->turnOn($id, $type, $firstCode);             // backup codes, shown once — or null: wrong code
$second->newCodes($id, $type);
$second->removeApp($id, $type);

$answer = $second->answer($id, $type, SecondStep::APP, $code, confirming: true);   // ->right, ->closed, ->left
```

- **Sign-in:** add `Stages\TotpStage` and `Stages\BackupCodeStage` to the engine and let the policy require
  `Requirement::anyOf(SecondStep::APP, SecondStep::BACKUP)` when `$second->on($id, $type)`. The stages answer only a
  waiting sign-in, for the identity that is waiting.
- **The secret** is sealed with a `CipherInterface` for its owner (`totp:{id}`), the backup codes are kept as
  signatures made by a `SignerInterface`; `phpdot/crypto` is both. What is shown to the person comes back as
  `Secret`, so it does not reach a log by accident.
- **A code is taken once.** The step of the moment and the one just before are accepted, never one ahead.
- **The door:** wrong answers are counted for the identity itself, from any browser and for sign-in and
  confirmation alike (`secondStepAttempts`, 5, in `secondStepSeconds`, 900). Past the mark no answer is read, the
  right one included, and `Event\SecondStepClosed` is dispatched once.
- Turning the second step on or off signs every other device out and ends its remember tokens.
  `Event\SecondStepChanged` tells what changed and how many backup codes are left.
- Needs `phpdot/totp`, `phpdot/rate-limit` and, for the ready store, `phpdot/database`.

## Passkeys

A passkey signs a person in alone, or answers the second step of a sign-in that waits. With `phpdot/webauthn`
installed and its `WebauthnConfig` set (the relying party id and the allowed origins come from configuration,
never from the request):

```php
$options = $passkeys->offer($id, $type, $email, $name);                  // JSON for navigator.credentials.create()
$added   = $second->addPasskey($id, $type, $browserAnswer, 'My laptop'); // ['id' => …, 'codes' => backup codes] or null
$passkeys->held($id, $type);                                             // list<HeldPasskey>
$passkeys->rename($id, $type, $passkeyId, 'Work key');
$second->removePasskey($id, $type, $passkeyId);                          // PasskeyRemoval

$options = $passkeys->ask();                                             // to sign in: any passkey
$options = $passkeys->ask($id, $type);                                   // second step: one of this identity's
$engine->attempt(new PasskeyCredentials($browserAnswer));                // Stages\PasskeyStage
```

- **An answer stands only for the last thing this browser was asked**, once, for the purpose and the person it
  was asked about. Who a passkey proves is read from the store, never from the answer.
- **Signing in with a passkey alone:** the stage proves the passkey and asks your `IdentityReconstructorInterface`
  for the identity; null refuses. Let the policy ask nothing more after the `passkey` factor. The attempt names no
  account, so `SignInThrottle` counts it for the address alone.
- **As a second step** it shares the door with the app and the backup codes: let the policy require
  `Requirement::anyOf(SecondStep::PASSKEY, SecondStep::APP, SecondStep::BACKUP)`. A passkey turns the second step
  on like an app does, and the first one brings the backup codes.
- **The last way in:** bind `SecondStep\Contract\OtherWaysInInterface` to say whether an identity can still sign
  in without a passkey; while it says no, its last passkey is not removed (`PasskeyRemoval::LAST_WAY_IN`). Unbound,
  nothing is asked.
- While a sign-in waits in a browser, a passkey answer is taken as its second step. To sign in with a passkey
  alone instead, clear the pending store first.
- **A counter that goes back** refuses the answer, keeps nothing and dispatches `Passkeys\Event\PasskeyCounterWentBack`.
- Records are kept by `Passkeys\PasskeyRecords`, bound as webauthn's `CredentialRecordRepositoryInterface`; do not
  register webauthn's own `WebauthnStage` beside `PasskeyStage`. A record is kept for the first time only while
  its identity adds a passkey, so an answer never brings a removed passkey back. The
  user handle is the identity's type and id, so keep personal data out of identity ids; together they must fit
  in 64 bytes.
- Needs `phpdot/webauthn`, a session, and for the ready store `phpdot/database`.

## A code by e-mail

For a sign-in the policy wants confirmed by a code sent to the person, such as a right password from a browser
`KnownDevices` has not seen:

```php
$result = $engine->attempt(new PasswordCredentials($email, $password), [
    SignInCodes::DEVICE => $deviceScope->current()->id,   // the device this sign-in begins on
]);

if ($result->isPending() && $result->pendingAuth()->current()->metBy(SignInCodes::FACTOR)) {
    $codes->send($result->pendingAuth());              // again to send again
}

$engine->attempt(new SignInCodeCredentials($typed));   // Stages\EmailCodeStage
```

- **You deliver it.** Bind `SignInCode\Contract\CodeDeliveryInterface`: it is given the identity and the **id** of
  the code, never the code, and answers whether the message will be sent. Put the id in a background event; its
  listener asks `SignInCodes::reveal($identityId, $identityType, $codeId)` for the code when it writes the message,
  and writes nothing when that is null: the code was used, ended by a later one, or ran out. The package knows no
  address and sends no mail. A code it did not take is dropped and the one before it stays good. When the delivery writes to the database, put `send()` in a
  transaction so the code and its event are kept together; a write that fails there then throws and undoes both.
  Lock the person's row first in that transaction, so two sends for one person wait for each other.
- **A sign-in is bound to the device it began on.** Give the request's device id as `SignInCodes::DEVICE` with the
  password; codes are sent and answered only from that device, and a sign-in without it is sent none. A browser
  that drops its device cookie is no new device with sends of its own: it proves the password again, which the
  sign-in throttle counts. A send ends only the earlier codes of its own sign-in, never the code another device
  waits on. `isOnItsDevice($waiting)` tells the page to ask for the password again rather than for a code. Codes sent
  before this binding name no device and no longer work: a sign-in waiting at the update starts again.
- **Sends are counted for the identity on each device** (the device cookie's id): at least
  `signInCodeResendSeconds` (300) apart, and at most `signInCodeDailySends` (3) in a day; the first, at sign-in,
  counts. A send held back answers false without asking the delivery; `wait($identityId, $identityType)` says how
  many seconds are left. Per device, so whoever knows the password and spends the sends from their own device never
  holds back the owner's.
- **A code finishes only the sign-in it was sent for**, once, within `signInCodeSeconds` (600). It is six digits
  made from its row's id with a `SignerInterface`; the code itself is stored nowhere.
- **Answers are counted for the identity on each device**: `signInCodeAttempts` (5) in the window and
  `signInCodeDailyAttempts` (20) in a day. Past either mark no answer is read on that device. A right answer gives its
  attempt back. A fresh sign-in on the same device does not start the count again; another device needs the
  password again, which the sign-in throttle counts.
- Let the requirement wait as long as the code lives: `new Requirement(SignInCodes::FACTOR)->within(600)`.
- A stage answers `code_wrong`, or `code_expired` when the answer was not read. To start over in the same browser,
  clear the pending store first: while a sign-in waits, the engine takes only its next step.

## Signing in with a provider

Once your application has verified an identity provider's answer (with `phpdot/oauth2-client`, or anything that
gives a provider code and the subject the provider signed for):

```php
$result = $engine->attempt(new OAuthCredentials($provider, $subject), ['provider' => $provider]);   // Stages\OAuthStage

if ($result->reason === 'provider_unknown') {                       // no identity owns this account
    if ($email !== null && $links->wait($provider, $subject, $email, $name, $avatar)) {
        // somebody holds the address: ask them to sign in, then offer the link
    } else {
        // nobody does: sign the person up, then $store->attach(...)
    }
}

$links->offer($id, $type);      // after signing in: ['provider', 'email', 'name'] or null
$links->connect($id, $type);    // on the person's word; Event\SignInLinkConnected
$links->decline();
```

- **The subject alone says who it is.** `Stages\OAuthStage` signs in the owner of the link for that provider and
  subject. An address the provider sends never finds, links or signs in anybody, vouched for or not.
- **`provider_unknown`** is an account nobody owns; **`provider_refused`** is an owner your
  `IdentityReconstructorInterface` no longer gives.
- **An unlinked account whose address somebody holds waits** in the browser for `signInLinkSeconds` (600). Only the
  holder of that address — your `SignInLinks\Contract\EmailHolderInterface` says who — is offered it after
  signing in, and it is connected only when they say so. Anyone else signing in ends the wait.
- **Not throttled, like any credentials that implement `ProvenElsewhereInterface`:** build `OAuthCredentials` only
  from an answer the provider signed and you verified. The steps that follow (a second step) are throttled as always.
- The policy may ask for a second step after the `provider` factor; the attributes of the first attempt are kept
  with the waiting sign-in, so the provider's code is still known when it finishes.
- While a sign-in waits in a browser the engine takes only its next step: a provider arrival answers
  `unexpected_factor`. Clear the pending store first to start over with the provider.
- `SignInLinkStoreInterface` (`owner`, `attach`, `used`, `held`) has a ready `DatabaseSignInLinkStore`.

## Storage contract

The package owns the engine; the host owns storage. Four repository contracts, the permission
mirror's read half, and the two catalogs (`PermissionCatalogInterface`, `PolicyCatalogInterface`)
are implemented by the host against its own schema. Reads take a `FilterDTO` (`q`, named filters,
`page`/`perPage`) and answer a `SearchDTO` composing a `Paginator` of entity DTOs — there is no
unfiltered `all()`: a list without a question does not exist. Mutations arrive as `SaveDTO`s and
address roles and mirrored permissions **by id** — a name is unique data a person reads, never an
address. Permission keys stay strings exactly where a key is the currency: the check path
(`has`, `hasAny`, `hasAll`, `can`) and `permissionsOf()`. Terms every adapter must hold:

- **Reserved system roles** — `root` and `guest` always exist, are undeletable and are never
  assigned by hand. `root` implies every permission and is what the console identity holds;
  `guest` carries the grants an anonymous actor holds.
- **Permission status** — the closed vocabulary `active` / `orphaned`. A key the scanner no longer
  declares is `orphaned`, granting it is refused, and grant resolution over it answers false:
  un-declaring a permission revokes it.
- **Grants validate against the mirror** — `DefaultRoleManager` reads the mirrored permission row
  by id (existence, root-only flag, life-stage) before persisting an edge; the catalog serves
  checks and sync, not grant validation.
- **Failures fail loudly** — an assignment to a nonexistent identity is a storage error that
  surfaces to the caller, never a silent no-op (`INSERT IGNORE` downgrading a foreign-key
  violation to a warning violates this contract).
- **Identity ids are strings** — the package never narrows them; adapters map to their column type
  without coercing through an integer cast.
- **Deterministic order** — repositories order internally with an id tiebreak so page boundaries
  are stable; the filter carries no sort (ordering joins it the day it is asked for).

## Architecture

`DefaultAuthorizer` is request-scoped over an `IdentityContext`; it resolves an actor's effective
permissions once through the `PermissionProviderInterface` (assignments joined to role grants) and
answers possession questions by membership. `IamScan` walks the declared paths with
`phpdot/attribute` and produces the permission and policy inventory that `iam:permission:sync`
mirrors into storage. The `AuthenticationEngine` runs stages to an `AuthenticationPolicy`'s
satisfaction, parking partial attempts in a `PendingAuthStoreInterface`.

```mermaid
graph TD
    CTX["IdentityContext<br/><br/>scoped, per-coroutine"]
    AUTH["DefaultAuthorizer<br/><br/>has / hasAny / hasAll / can"]
    PROV["PermissionProviderInterface<br/><br/>assignments + role grants"]
    REPOS["Host repositories<br/><br/>roles, assignments, permissions"]
    SCAN["IamScan<br/><br/>#[Permission] + policy inventory"]
    ENGINE["AuthenticationEngine<br/><br/>stages to policy satisfaction"]
    PENDING["PendingAuthStoreInterface<br/><br/>half-finished logins"]

    CTX --> AUTH
    AUTH --> PROV
    PROV --> REPOS
    SCAN --> REPOS
    ENGINE --> PENDING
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
