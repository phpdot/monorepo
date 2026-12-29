# phpdot/i18n

Internationalization built on ICU MessageFormat (via `ext-intl`): one syntax for interpolation,
pluralization, and selection. Translations load through pluggable loaders (PHP arrays, JSON, or a chain),
compiled maps are cached through any PSR-16 cache, and the translator implements the
`PHPdot\Contracts\I18n\MessageTranslatorInterface` so the rest of the ecosystem depends only on the
contract.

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
| `ext-intl` | `*` |
| `phpdot/contracts` | `^0.8` |
| `psr/container` | `^2.0` |
| `psr/http-factory` | `^1.0` |
| `psr/http-message` | `^2.0` |
| `psr/simple-cache` | `^3.0` |

`phpdot/container` is a dev-only suggestion — the `#[Config('i18n')]` / binding attributes are inert
until a phpdot application reflects them.

## Installation

```bash
composer require phpdot/i18n
```

## Usage

```php
use PHPdot\I18n\I18nConfig;
use PHPdot\I18n\Translator;
use PHPdot\I18n\Loader\PhpArrayLoader;

$config = new I18nConfig(
    default: 'en',
    supported: ['en', 'ar', 'fr'],
    paths: ['/app/lang'],
);

$translator = new Translator(
    loader: new PhpArrayLoader($config),
    cache: $cache,   // any PSR-16 implementation
    config: $config,
);

$translator->setLocale('ar_JO');
echo $translator->translate('messages.welcome', ['name' => 'Omar']);
```

### Translation files

Keys are prefixed by filename, so `lang/en/messages.php` gives `messages.welcome`. Nesting flattens
onto that with dots, so group however reads best — the two `save` keys below are identical:

```php
// lang/en/messages.php
return [
    'welcome' => 'Welcome, {name}!',
    'items' => '{count, plural, one {# item} other {# items}}',
    'buttons' => [
        'save' => 'Save',       // messages.buttons.save
    ],
    'buttons.save' => 'Save',   // the same key, written flat
];
```

Every configured path is scanned, in order, and a later one wins a duplicate key — which is how an
app overrides a catalog it ships with. `JsonLoader` reads the same shape from `.json` files;
`ChainLoader` layers loaders of *different* kinds (say PHP files plus database overrides). Every
template is ICU MessageFormat — interpolation, `number`, `plural`, `select`, `date` and `time` all share one
syntax — and `ICUValidator` can check a template before it ships.

A `date` or `time` takes a `DateTimeInterface` or a Unix timestamp, not a text, and is shown in PHP's default
time zone. A boolean chooses between the `true` and `false` of a `select`. Digits follow the locale: `ar` and
`ar_JO` may write the same number differently.

### Messages shipped by packages

`PhpArrayLoader` takes a second argument: folders to read before `paths`, each laid out the
same way. They are meant for the messages installed packages ship; because `paths` is read
last, the application's text replaces a package's for the same key.

```php
new PhpArrayLoader($config, ['/app/vendor/acme/cache/translations']);
```

### In a phpdot application

The package's provider (`I18nDefinitions`) wires it from `config/i18n.php`:

| Key | Default | Meaning |
|---|---|---|
| `default` | `en` | The language every request starts in |
| `supported` | `['en']` | The languages the project offers |
| `paths` | `[]` | The project's translation folders, read after the packages' |
| `loader` | `php` | `php` (with every installed package's `translations` folder first), `json`, or `chain` (php, then json) |
| `cacheStore` | `array` | The phpdot/cache store the compiled catalogues are kept in; `array` keeps them in each worker |
| `ttl` | `3600` | How long a compiled catalogue is kept |

The translator is one per request (inherited by its child coroutines) and answers both `MessageTranslatorInterface`
and `LocaleAwareInterface`. A loader not offered, or a store config/cache.php does not define, stops the boot.

### Messages for the browser

With phpdot/routing installed, `Http\MessagesCatalog` serves one language's messages as a script the page
loads before its own, without `defer`:

```twig
<script src="{{ url('phpdot:i18n', {lang: locale()}) }}"></script>
```

```js
window.phpdot.i18n   // {"messages.welcome": "Welcome!", ...}
```

The address is `/i18n/{lang}-{hash}.js`. The language is in the address, so one address always means the
same words; the hash is of the content, so the script is served `immutable` and changes address only when
the words do. The messages are the requested language laid over the default language, so a key missing
from a translation shows the default text. A regional tag is reduced to its language (`ar_JO` → `ar`). An
unsupported language, or an older hash from a page opened before a deploy, gets a script served with
`no-store`. Add `vendor/phpdot/i18n/src/Http` to the directories given to `RouteDiscovery::mount()`, or
call `new MessagesCatalog($responseFactory, $streamFactory, $loader, $config)->routes($router)`.

## Architecture

`Translator` resolves a key to its ICU template through the configured `LoaderInterface`, formats it
with the current locale using `ext-intl`'s MessageFormatter, and caches the compiled per-language map in
a PSR-16 cache. Unknown keys are recorded so missing translations can be audited.

```mermaid
graph TD
    APP["Application / Contracts MessageTranslatorInterface"]
    TRANSLATOR["Translator<br/><br/>resolve key → ICU template → format for locale"]
    LOADER["LoaderInterface<br/><br/>PhpArrayLoader / JsonLoader / ChainLoader"]
    CACHE["PSR-16 cache<br/><br/>compiled per-language maps"]
    ICU["ext-intl MessageFormatter<br/><br/>interpolation, plural, select"]

    APP --> TRANSLATOR
    TRANSLATOR --> LOADER
    TRANSLATOR --> CACHE
    TRANSLATOR --> ICU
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
