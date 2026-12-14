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
```

### Binary UUIDs on SQLite

SQLite gives each value its own storage class, and never considers a TEXT value equal to a BLOB with the
same bytes. The `bindAsBlob` argument of a `UuidType` or `RamseyUuidType` mapped with `storage: 'binary'`
chooses how the ORM binds its values:

- `bindAsBlob: false` binds them as TEXT, like the previous versions. A UUID read from a BLOB written by
  another tool can then be saved on a second row despite a `UNIQUE` constraint.
- `bindAsBlob: true` binds them as BLOBs (`PDO::PARAM_LOB`) in every query the ORM builds from the mapped
  column: inserts, updates, deletes, refreshes, `find()` and `findAll()`, relationship queries (keys, pivot
  keys and polymorphic discriminators) and cursor pagination. Declare it on every column holding the UUID,
  foreign keys and pivot columns included.

```php
use Hector\DataTypes\Type\UuidType;
use Hector\Orm\Attributes as Orm;

#[Orm\Type(column: 'uuid', type: UuidType::class, storage: 'binary', bindAsBlob: true)]
class Token extends MagicEntity {}
```

Binary storage without `bindAsBlob` is deprecated and triggers an `E_USER_DEPRECATED`: it binds as TEXT in
1.x and as BLOB in 2.0. The argument has no effect with another storage. MySQL and MariaDB compare a
`BINARY(16)` column to the bound bytes either way.

A custom type asks for a binding type by implementing `MappedBindingTypeInterface`: in 1.x, the ORM does
not apply `getBindingType()` alone. The discriminator of a `MorphToMany` pivot belongs to no mapped column
and is bound as written.

#### Convert existing values before passing `true`

Passing `true` on a database still holding TEXT values is not supported. The entity no longer matches these
rows: `find()` returns `null`, `save()` throws `Unable to refresh a non-existing entity` and `delete()`
removes nothing. If the same bytes also exist as a BLOB, that other row is updated or deleted instead. The
ORM cannot tell the two apart: PDO returns the same PHP string for both.

Convert every mapped binary column first, in one transaction, each referencing column before the key it
references:

```php
$connection->transaction(function (Connection $connection): void {
    $connection->execute('PRAGMA defer_foreign_keys = ON');
    $connection->execute(
        "UPDATE OR ABORT token_role SET token_uuid = CAST(token_uuid AS BLOB) WHERE typeof(token_uuid) = 'text'"
    );
    $connection->execute("UPDATE OR ABORT token SET uuid = CAST(uuid AS BLOB) WHERE typeof(uuid) = 'text'");
});
```

- The order matters: `ON UPDATE SET NULL` and `ON UPDATE SET DEFAULT` run as soon as the key changes, even
  deferred. Converting the key first would erase the links and still commit.
- With `PRAGMA foreign_keys = ON`, `PRAGMA defer_foreign_keys = ON` postpones the foreign key check to the
  commit. If a referencing column was left out, the commit fails with `FOREIGN KEY constraint failed` and
  `transaction()` rolls everything back. In a SQL script, a failed `COMMIT` leaves the transaction open:
  run `ROLLBACK`.
- If a `PRIMARY KEY` or `UNIQUE` column holds the same bytes as both TEXT and BLOB, its statement fails with
  `UNIQUE constraint failed` and nothing is converted. Choose which row to keep, then run it again.
  `OR ABORT` makes it fail whatever `ON CONFLICT` clause the table declares: with `REPLACE` or `IGNORE`, a
  plain `UPDATE` would delete the BLOB row or move the references to it, and commit.

#### Conditions written by hand

A query builder condition is not tied to a mapped column, so a PHP string is bound as TEXT, whatever
`bindAsBlob`. Bind the bytes explicitly:

```php
use Hector\Connection\Bind\BindParam;
use Hector\DataTypes\Type\UuidType;

$bytes = (new UuidType('binary', bindAsBlob: true))->toSchema('b40c5c6a-e2a4-4b5c-990b-5feacdbdbe61');
$token = Token::query()->where('uuid', new BindParam('uuid', $bytes, PDO::PARAM_LOB))->get();
```
