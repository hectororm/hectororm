# Hector Orm

[![Latest Version](https://img.shields.io/packagist/v/hectororm/orm.svg?style=flat-square)](https://github.com/hectororm/orm/releases)
![Packagist Dependency Version](https://img.shields.io/packagist/dependency-v/hectororm/orm/php?version=dev-main&style=flat-square)
[![Software license](https://img.shields.io/github/license/hectororm/orm.svg?style=flat-square)](https://github.com/hectororm/orm/blob/main/LICENSE)

> **Note**
>
> This repository is a **read-only split** from the [main HectorORM repository](https://github.com/hectororm/hectororm).
>
> For contributions, issues, or more information, please visit
> the [main HectorORM repository](https://github.com/hectororm/hectororm).
>
> **Do not open issues or pull requests here.**

---

**Hector Orm** is an independent ORM.

📖 **[Full documentation](https://gethectororm.com/)**

## Installation

You can install **Hector Orm** with [Composer](https://getcomposer.org/), it's the recommended installation.

```shell
$ composer require hectororm/orm
```

## Documentation

For usage and examples, visit
the [official documentation on **gethectororm.com**](https://gethectororm.com/).

### Optimistic locking with a read replica

If you use a separate reader, run `save()` inside a transaction on the entity's Hector `Connection`.
The automatic refresh then reads from the writer. Otherwise, a lagging replica can replace the saved
values and version in memory with stale data or hide a conflict on a save without changes.

```php
$connection->transaction(fn() => $article->save());
```

### Queries and writes while iterating `yield()` or `chunk()`

`yield()` and `chunk()` (lazy by default) read a single query row by row: its result stays active on the
connection while the loop body or the callback runs.

- With unbuffered MySQL queries (`PDO::MYSQL_ATTR_USE_BUFFERED_QUERY`, or `Pdo\Mysql::ATTR_USE_BUFFERED_QUERY`
  since PHP 8.4, set to `false`), any other query on that connection (`Collection::load()`, a lazily loaded
  relation, `save()`...) then throws a `PDOException` (error 2014). Use `chunk(..., lazy: false)` or
  `chunkPaginate()`: both read each chunk entirely before calling the callback.
- On SQLite, rows written through that connection may or may not be returned by the running iteration
  ([SQLite does not define it](https://www.sqlite.org/isolation.html)): a callback inserting into the table
  it iterates can receive its own rows. Collect the identifiers before writing when the input set must not
  change.

```php
// The callback can query the connection, even with unbuffered MySQL queries
Film::query()->chunk(100, fn(Collection $films) => $films->load(['language']), lazy: false);

// The identifiers are read before the first write
$ids = iterator_to_array(Film::query()->resetColumns()->column('film_id')->fetchColumn(), false);
foreach (array_chunk($ids, 100) as $chunk) {
    foreach (Film::findAll(...$chunk) as $film) {
        // ...
    }
}

### Binary UUIDs on SQLite

SQLite gives each value its own storage class, and never considers a TEXT value equal to a BLOB with the
same bytes. By default, the ORM binds a `UuidType` or `RamseyUuidType` value mapped with `storage: 'binary'`
as TEXT. A UUID read from a BLOB written by another tool can then be saved on a second row despite a
`UNIQUE` constraint.

Add `bindAsBlob: true` to bind these values as BLOBs (`PDO::PARAM_LOB`) in every query the ORM builds from
the mapped column: inserts, updates, deletes, refreshes, `find()` and `findAll()`, relationship and pivot
queries, and cursor pagination. Declare it on every column holding the UUID, foreign keys and pivot columns
included:

```php
use Hector\DataTypes\Type\UuidType;
use Hector\Orm\Attributes as Orm;

#[Orm\Type(column: 'uuid', type: UuidType::class, storage: 'binary', bindAsBlob: true)]
class Token extends MagicEntity {}
```

The option has no effect with another storage, and is not needed with MySQL or MariaDB, which compare a
`BINARY(16)` column to the bound bytes either way. BLOB binding is planned to become the default in 2.0.

#### Convert existing values first

Enabling the option on a database still holding TEXT values is not supported. The entity no longer matches
these rows: `find()` returns `null`, `save()` throws `Unable to refresh a non-existing entity` and `delete()`
removes nothing. If the same bytes also exist as a BLOB, that other row is updated or deleted instead. The
ORM cannot tell the two apart: PDO returns the same PHP string for both.

Before enabling the option, convert every mapped binary column in a single transaction:

```sql
BEGIN;
PRAGMA defer_foreign_keys = ON;
UPDATE token SET uuid = CAST(uuid AS BLOB) WHERE typeof(uuid) = 'text';
UPDATE token_role SET token_uuid = CAST(token_uuid AS BLOB) WHERE typeof(token_uuid) = 'text';
COMMIT;
```

- If a `PRIMARY KEY` or `UNIQUE` column holds the same bytes as both TEXT and BLOB, its statement fails with
  `UNIQUE constraint failed` and changes no row. Choose which row to keep, then run it again.
- With `PRAGMA foreign_keys = ON`, converting a key or a column referencing it on its own fails with
  `FOREIGN KEY constraint failed`, whichever comes first. `PRAGMA defer_foreign_keys = ON` postpones the
  check to `COMMIT`, which fails and rolls everything back if a referencing column was left out.

#### Conditions written by hand

A query builder condition is not tied to a mapped column, so a PHP string is bound as TEXT, with or without
the option. Bind the bytes explicitly:

```php
use Hector\Connection\Bind\BindParam;
use Hector\DataTypes\Type\UuidType;

$bytes = (new UuidType('binary'))->toSchema('b40c5c6a-e2a4-4b5c-990b-5feacdbdbe61');
$token = Token::query()->where('uuid', new BindParam('uuid', $bytes, PDO::PARAM_LOB))->get();
```
