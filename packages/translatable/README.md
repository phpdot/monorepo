# phpdot/translatable

Translated content in the database. Some of what a project stores is shown to people in their own language: product
names, plan names, statuses, suggestions. Label and message files (`phpdot/i18n`) are for the interface; this package
is for stored content.

A row keeps one column per translated field, `<field>_trans_id`, and no text of its own for it. The texts, one per
language, live in a translations table, and every query reads them through one view, in the request's language,
falling back to the default language and saying when it did.

What users write themselves (messages, notes, names) is never translated: only small tables of the project's own
content are.

## Table of Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [The tables](#the-tables)
- [Usage](#usage)
- [The language list](#the-language-list)
- [Testing](#testing)
- [License](#license)

## Requirements

| Requirement | Constraint |
|---|---|
| PHP | `>= 8.5` |
| `ext-intl` | `*` |
| `phpdot/console` | `^0.9` |
| `phpdot/contracts` | `^0.9` |
| `phpdot/database` | `^0.9` |
| `psr/container` | `^2.0` |
| `symfony/console` | `^8.0` |

PostgreSQL 18 or newer, for `uuidv7()`. PostgreSQL only for now: the view, the triggers and `current_setting()` are PostgreSQL's.

## Installation

```bash
composer require phpdot/translatable
php dot translatable:migration            # writes the migration into database/migrations, once
php dot database:migrate
```

The package never touches the database. `translatable:migration` writes the migration into the project, seeded with
the project's default language (`--language=ar`, else config/i18n.php's default, else `en`), enabled and the
default. From then on the file is the project's: put the tables in a schema (config/translatable.php names them),
add the grants and row level security, and run it with the project's own `database:migrate`.

## The tables

| Table | |
|---|---|
| `languages` | `code` (`ar`, `en`: a language, never a locale), `name`, `native_name`, `country`, `is_default`, `is_enabled`. Exactly one language is the default, and it is enabled. The project owns its rows. |
| `translatables` | One per translated field of a row. `table_name` and `column_name` tell an admin where it belongs (what is missing where); they never link anything. |
| `translations` | `trans_id` → `translatables` (on delete cascade), `language` → `languages (code)`, `text`; one live text per field and language. `updated_at` is when the text last changed. A deleted text keeps its row (`deleted_at`), so the field's version still moves. |
| `translated` (view) | Each field's text in `app.language`, else the default language's, with `is_fallback`, and the field's version: the newest `modified_at` of all its texts, deleted ones included. |

`app.language` is a session setting the project sets on the connection at the start of each request
(`$db->setting('app.language', 'ar')`). Unset or empty means the default language. A language that is not enabled
falls back as well.

## Usage

### A table with translated fields

One call in the table's own migration gives it the columns and the trigger, with no SQL in the project:

```php
use PHPdot\Translatable\Schema\TranslatedColumns;

$schema->create('control.apps', static function (Blueprint $table): void { /* ... */ });

TranslatedColumns::add($schema, 'control.apps', ['app_name', 'app_description'], 'control.translatables', optional: ['app_description']);
```

Each field becomes `<field>_trans_id`: a unique foreign key to `translatables`, `NOT NULL` unless the field is
optional. Deleting the row deletes its translatables, and their translations go by the cascade.

The helper lives in this package, not in `phpdot/database`: it only uses the schema builder's public API, and the
database package never knows what a translation is. It takes the translatables table's name because a migration has
no configuration: the foreign key fails at once if the name is wrong.

### Writing

```php
use PHPdot\Translatable\Translations;

$db->transaction(function () use ($translations, $db): void {
    $name = $translations->create('control.apps', 'app_name', ['en' => 'Notes', 'ar' => 'الملاحظات']);
    $db->table('control.apps')->insert(['code' => 'notes', 'app_name_trans_id' => $name /* ... */]);
});

$translations->update($row['app_name_trans_id'], ['ar' => 'ملاحظات']);   // adds or changes languages
$translations->delete($row['app_name_trans_id'], 'ar');                 // the field shows the default there
```

- `create()` runs in the caller's transaction, the one that makes the row, and refuses to run outside one: a
  translation never exists without its row. It needs the default language's text.
- `delete()` marks one language's text deleted (`deleted_at`); the field shows the default language's text there.
  It never deletes the default language's text: it is what every language falls back to.
- A language the table does not have is refused by the database (`ForeignKeyViolationException`).

### Reading

```php
$query = $db->table('control.apps as a')->select(['a.id', 'a.code']);
$translations->join($query, 'a', ['app_name', 'app_description']);
$query->addSelect([$translations->version('a', ['app_name', 'app_description'], as: 'modified_at')]);
```

`join()` selects each field's text under the field's own name (`app_name`) and `app_name_is_fallback`, never the
`_trans_id` column. `version()` is the newest of the row's own `modified_at` and its fields' (`GREATEST`): a
changed or deleted translation moves the row's version though no trigger touches the row, so a live page takes it.

### An edit form

```php
$translations->editForm($row['app_name_trans_id']);   // ['en' => 'Notes', 'ar' => null, 'fr' => null]
```

Every enabled language, the default first, `null` where the field has no text yet.

## The language list

`phpdot/contracts` has `LanguagesInterface`: the languages a project speaks, and the default. `phpdot/i18n` reads its
list through it; its own implementation reads config/i18n.php, so i18n runs with no database. This package ships
`DatabaseLanguages`, the list the `languages` table owns. Neither package requires the other: a project that wants
the table to own the list binds the interface to it, scoped:

```php
LanguagesInterface::class => scoped(DatabaseLanguages::class),
```

The list is the same for everybody and every request asks for it, so a worker holds it from one request to the next
where the container binds `phpdot/contracts`' `WorkerMemoryInterface` (`phpdot/realtime` does, over its Redis adapter).
The project tells when the table changed, from whatever hears its rows, and every worker of every server lets go of
the list:

```php
$memory->forget(DatabaseLanguages::HELD);
```

Anywhere else it is read once per request.

## Testing

```bash
vendor/bin/phpunit
```

The integration tests need PostgreSQL 18 (`PG_HOST`, `PG_PORT`, `PG_DB`, `PG_USER`, `PG_PASS`).

## License

MIT
