# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed

- Cursor pagination uses `Quoted` column references of the `ORDER BY` clause as cursor keys, like string column references; they were ignored before. `AbstractQueryPaginator::normalizeColumnKey()` accepts a `Quoted` column (#240)

### Fixed

- `fetchAll()` and `fetchColumn()` now yield results without first collecting every row in a PHP array. Driver-side buffering still depends on the PDO configuration. The result now stays active on the connection while the generator is iterated: with unbuffered MySQL queries, any other query on that connection throws a `PDOException` (error 2014) until the generator is exhausted or released; on SQLite, rows written through that connection during the iteration may be yielded. Collect the rows first, e.g. with `iterator_to_array()`, when the loop queries or writes through the same connection (#244)
- A condition arrow function returning its own fluent group now renders the group once (#234)
- Static query closures now preserve condition groups and values without binding an object on PHP 8.0+ (#232, #249)
- INSERT and UPDATE now reject iterable assignment values instead of rendering them as SQL lists (#233)

## [1.7.0] - 2026-12-13

### Added

- `DateTimeInterface` values are supported wherever a value is bound (conditions, `BETWEEN`, `IN` lists, `insert()` and `update()` values, `Raw` binds): the connection converts them to its date/time format and storage timezone when the query runs (#203)
- `QueryBuilder::upsert(array $rows, array $uniqueBy, ?array $update = null)` for a native, atomic "insert or update on conflict" in a single statement, with multiple rows, composite conflict keys, bound values and quoted column names. The SQL is driver- and version-aware: `ON DUPLICATE KEY UPDATE` on MySQL/MariaDB (through a row alias on MySQL 8.0.19+, `VALUES()` otherwise) and `ON CONFLICT ... DO UPDATE` on PostgreSQL 9.5+ and SQLite 3.24.0+. Without `$update`, every inserted column but the conflict ones is updated; with an empty list, existing rows are left untouched. An unsupported driver or version throws a `RuntimeException` instead of falling back to a non-atomic read-then-write. **Note:** MySQL/MariaDB detect the conflict on any primary/unique index and do not honor `$uniqueBy`, and the affected-row count is driver-specific (#192)
- `Upsert` statement, with support for explicit bindings in `Raw` values, usable with or without a `QueryBuilder` (#192)
- `QueryBuilder::forUpdate(bool $skipLocked = false)` to lock the rows selected by `fetchOne()`/`fetchAll()`/`fetchColumn()` as part of the builder state: a blocking `FOR UPDATE` by default, `FOR UPDATE SKIP LOCKED` on request (plain `FOR UPDATE` when the driver does not support it, no clause on SQLite). The lock never applies to `count()`, `exists()`, `getStatement()`, sub statements or pagination queries (#217)
- `QueryBuilder::resetLock()` to remove the lock clause from the next queries; it does not release locks already acquired (#217)
- `Component\Lock` and `Clause\Lock` (#217)
- `QueryBuilder::forShare(bool $skipLocked = false)` to lock the selected rows in share mode, with the same scope as `forUpdate()`: `FOR SHARE` on MySQL 8.0+ and PostgreSQL, `LOCK IN SHARE MODE` on MySQL < 8.0 and MariaDB (and without driver information), no clause on SQLite; `SKIP LOCKED` on request when supported. `Component\Lock::FOR_SHARE` mode (#219)

### Changed

- Paginators remove the builder lock from the queries they run (the original builder keeps it) (#217)

### Deprecated

- `lock` and `skipLocked` parameters of `QueryBuilder::fetchOne()`/`fetchAll()`/`fetchColumn()`, and the protected `QueryBuilder::addLockForUpdate()`: use `forUpdate()` instead, removal in 2.0. Locking with `lock: true` triggers a single `E_USER_DEPRECATED` (replacing the 1.6 deprecation about omitting `skipLocked`), behaves as before and takes precedence over the builder lock (#217)

## [1.6.0] - 2026-10-18

### Added

- `skipLocked` parameter on `QueryBuilder::fetchOne()`/`fetchAll()`/`fetchColumn()` (and the protected `addLockForUpdate()`): pass `lock: true, skipLocked: false` to get a blocking `FOR UPDATE` that waits for rows locked by another transaction instead of silently excluding them with `SKIP LOCKED`. When omitted, the current behavior (`SKIP LOCKED`) is preserved (#181)
- `Statement\Increment` and `Statement\Decrement` assignment values for atomic arithmetic updates in a single statement (e.g. `update(['stock' => new Decrement(5)])` renders `stock = stock - :amount`); the amount accepts an `int`, a finite `float` or a numeric string and is always bound as a parameter (#190)
- `Statement\AssignmentValueInterface` for UPDATE assignment values computed from the assigned column (#190)

### Changed

- `Component\AbstractComponent::getSubStatementValue()` throws an `InvalidArgumentException` when given an `AssignmentValueInterface` (e.g. in an INSERT or a condition), instead of binding the object (#190)

### Deprecated

- Locking rows (`lock: true`) without passing `skipLocked` explicitly now triggers an `E_USER_DEPRECATED`: it currently behaves as `skipLocked: true`, and will default to `false` (blocking `FOR UPDATE`) in 2.0 (#182)

## [1.5.1] - 2026-10-16

_No changes in this release._

## [1.5.0] - 2026-10-15

### Changed

- Require internal `hectororm/*` packages with `self.version`, so each release depends on the exact same release of its sibling packages (#172)

## [1.4.1] - 2026-07-31

_No changes in this release._

## [1.4.0] - 2026-06-30

### Added

- `Helper::isColumnReference()` to detect whether a value is a plain (possibly qualified/quoted) column reference, as opposed to an SQL expression/function, closure or sub-query. Quoted segments may contain dots/spaces, bare segments accept Unicode, and numeric literals are rejected
- `Helper::explodePath()` to split a (possibly qualified/quoted) SQL identifier path on its dot separators, ignoring dots enclosed in a matching pair of identifier quotes, with an `explode()`-like `$limit` and a configurable `$quotes` parameter (defaults to backtick and double quote; pass `''` to split unconditionally)
- `Pagination\AbstractQueryPaginator::extractColumnOrderItems()` returning the ORDER BY items that are plain column references (deterministic and materialisable)
- `Helper::unquote()` to de-quote an identifier: trims surrounding whitespace then strips a matching enclosing quote pair (undoubling the inner quote character), with a configurable set of quote characters
- `Pagination\AbstractQueryPaginator::fetchTotal()` extension point so subclasses can customise how the total is counted (e.g. count distinct primary keys instead of JOIN-inflated rows)
- `Statement\RandomFunction` rendering the driver-specific random function (`RAND()` on MySQL/MariaDB, `RANDOM()` on SQLite/PostgreSQL) via `DriverInfo`

### Changed

- Cursor pagination now ignores ORDER BY expressions that are not column references (e.g. `ORDER BY RAND()`) instead of producing an invalid cursor navigation; if no column-based ORDER BY remains, it throws as before
- `Statement\Quoted` now splits composite identifiers with `Helper::explodePath()`, so a dot enclosed in identifier quotes (e.g. `` `a.b`.`c` ``) is no longer mistaken for a segment separator
- `Helper::trim()` second parameter is now the set of characters to strip (defaults to whitespace) instead of a single quote character; identifier de-quoting moved to the new `Helper::unquote()`. `Statement\Quoted`, the alias handling of `Component\Columns`/`Component\Join`/`Component\Table`, and `Pagination\AbstractQueryPaginator::normalizeColumnKey()` now rely on `Helper::unquote()`/`Helper::explodePath()`

### Fixed

- `Insert::ignore()` / `QueryBuilder::ignore()` now emit driver-specific "ignore duplicates" syntax instead of always producing the MySQL-only `INSERT IGNORE`, which raised a syntax error on SQLite and PostgreSQL: SQLite gets `INSERT OR IGNORE`, PostgreSQL gets the `ON CONFLICT DO NOTHING` suffix, and MySQL/MariaDB (or an unknown/absent driver) keep `INSERT IGNORE`
- `Order::random()` now emits the driver-specific random function instead of a hardcoded `RAND()` (invalid on SQLite/PostgreSQL, which use `RANDOM()`); the function is resolved at render time from `DriverInfo`
- `whereIn`/`whereNotIn`/`havingIn`/`havingNotIn` (and the `IN` auto-detected by `Conditions::equal()`) with an empty list no longer emit an invalid `IN (  )` clause: `IN []` now renders the always-false `1 = 0` and `NOT IN []` the always-true `1 = 1`, preserving the correct set semantics across drivers
- `QueryBuilder` locking (`fetchOne`/`fetchAll`/`fetchColumn` with `lock: true`) now emits a plain `FOR UPDATE` on drivers that lock rows but do not support `SKIP LOCKED` (e.g. MySQL < 8.0), instead of silently emitting no lock clause at all
- `Statement\Quoted` now drops empty segments (leading/trailing/double dots, empty identifier) instead of emitting invalid SQL like `` `a`.`b`. `` or an empty string; an all-empty identifier returns `null`

## [1.3.0] - 2026-05-12

### Added

- `Statement\Expression` for composing heterogeneous SQL fragments (`StatementInterface|string`) with deferred driver-aware resolution
- `Statement\Quoted` for driver-aware deferred identifier quoting (supports composite `schema.table.column` and `*` wildcard)
- `Statement\Encapsulated` wrapper class for explicit sub-expression parenthesization
- `CompoundStatementInterface` marker interface for statements (queries, grouped conditions) that should be auto-encapsulated as sub-expressions
- Tuple format `[column, value]` in `Assignments::assignments()` and `Conditions::equals()` to allow `StatementInterface` column names (e.g. `Quoted`)
- Driver-aware identifier quoting via `DriverInfo` parameter on `StatementInterface::getStatement()`
- `Helper::quote()` and `Helper::trim()` now accept a `$quote` parameter for driver-specific quote character
- `Helper::quote()` now escapes embedded quote characters by doubling them
- Method `Component\Order::getOrder()` to get defined order
- Method `QueryBuilder::paginate()` for built-in pagination support (offset, cursor, range)
- Namespace `Pagination` with `QueryOffsetPaginator`, `QueryCursorPaginator`, `QueryRangePaginator`
- Namespace `Sort` with `SortInterface`, `Sort`, `MultiSort` and `SortConfig` for type-safe, composable sorting
- Method `QueryBuilder::applySort(SortInterface)` to apply a sort object to the query builder
- Cursor position validation in `QueryCursorPaginator` (columns match, scalar values only)
- Method `QueryBuilder::chunkPaginate()` to iterate through all pages, with callback `function (mixed $items, PaginationInterface $pagination)`. Honors the builder's `limit()` as a global bound across pages by adjusting the next request via `PaginationRequestInterface::withPerPage()`

### Changed

- **BREAKING:** Removed `bool $encapsulate` parameter from `StatementInterface::getStatement()` — callers needing parentheses should use `Statement\Encapsulated` wrapper instead
- `Statement\Row` now accepts `StatementInterface|string` values (was `string` only)
- `Statement\Row::getStatement()` now always returns parenthesized format `(val1, val2)`
- `Component\AbstractComponent::getSubStatement()` and `getSubStatementValue()` auto-encapsulate `CompoundStatementInterface` instances

### Removed

- `Component\EncapsulateHelperTrait` — replaced by `Statement\Encapsulated` and `CompoundStatementInterface`

### Fixed

- Escape LIKE wildcard characters (`%`, `_`, `\`) in `whereContains`, `whereStartsWith`, `whereEndsWith` and their Having equivalents

## [1.2.2] - 2026-02-05

### Fixed

- Closure binding issue in `Conditions::getStatement()` by removing unnecessary reference in foreach loop

## [1.2.1] - 2026-01-13

_No changes in this release._

## [1.2.0] - 2026-01-13

_No changes in this release._

## [1.1.0] - 2025-11-21

### Changed

- Perf: replace a loop with foreach to avoid repeated count()
- Performed code cleanup and refactoring using Rector

## [1.0.0] - 2025-07-02

Initial release.
