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
