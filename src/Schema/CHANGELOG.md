# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.7.2] - 2026-12-21

_No changes in this release._

## [1.7.1] - 2026-12-17

_No changes in this release._

## [1.7.0] - 2026-12-13

### Changed

- SQLite and MySQL/MariaDB schema dialects now check generated-column support through `DriverCapabilities`, including the requested STORED/VIRTUAL mode, and throw `PlanException` when supplied capabilities deny support. Compilation without capabilities remains available for offline SQL generation without server-version validation (#205)

## [1.6.0] - 2026-10-18

_No changes in this release._

## [1.5.1] - 2026-10-16

_No changes in this release._

## [1.5.0] - 2026-10-15

### Added

- Native column `charset` and `collation` options on `addColumn()` and `modifyColumn()`, including generated columns. MySQL/MariaDB emit both clauses; SQLite ignores charset and uses the supplied native collation name without translation
- SQLite column collation introspection, retained through serialization and table rebuilds, including unrelated changes and generated columns
- Native SQL definitions on `Table` (including views) and `Index`, with named trigger definitions attached to their table/view and implicit-index metadata. Definitions survive serialization; older payloads leave definitions unavailable
- SQLite CHECK additions/removals through table rebuilds, retaining named and anonymous CHECKs during unrelated rebuilds. CHECK-only changes preserve source table definitions, indexes, triggers, generated columns, rowids and AUTOINCREMENT history; incomplete CHECK metadata and unsafe dependency rewrites fail explicitly
- Named CHECK plan operations (`addCheck()` / `dropCheck()`) with non-empty input validation, CREATE compilation on MySQL/MariaDB/SQLite and native ALTER compilation on supported MySQL/MariaDB versions. MySQL-family CHECK compilation requires explicit enforcement capabilities, including for offline compilers
- CHECK introspection for MySQL/MariaDB and SQLite, preserving MySQL enforcement state and SQLite named/unnamed column and table constraints. Unsupported catalogs (including older MariaDB versions without `CHECK_CONSTRAINTS`) retain unknown metadata
- `CheckConstraint` metadata with nullable names, verbatim SQL expressions and nullable enforcement state; `Table` CHECK accessors and serialization preserve unnamed constraints and distinguish unavailable metadata from a known empty list, including when reading older serialized schemas
- `Generated` value object and `generated: Generated|string|null` on column operations, `addColumn()` and `modifyColumn()`. Strings declare VIRTUAL columns; `new Generated($expression, stored: true)` declares STORED columns on MySQL/MariaDB and SQLite 3.31+. Generated columns reject explicit defaults, AUTO_INCREMENT and useCurrentOnUpdate
- Generated-column introspection (`Column::getGenerationExpression()`, `isGenerated()`, `isGeneratedStored()`) with backward-compatible serialization. SQLite uses `table_xinfo` and token-aware extraction of generation expressions; hidden virtual-table implementation columns remain excluded
- Automatic SQLite table rebuilds for STORED column additions, preserving generated definitions and recalculating generated destinations instead of copying their values
- `useCurrentOnUpdate` option on column operations, `TableOperation::addColumn()` and `AlterTable::modifyColumn()` to emit MySQL/MariaDB `ON UPDATE CURRENT_TIMESTAMP` for `TIMESTAMP` / `DATETIME` columns, preserving fractional seconds precision. SQLite accepts and ignores this option without creating triggers
- `Column::getOnUpdate()` and `Column::getDatetimePrecision()` with MySQL/MariaDB introspection and backward-compatible serialization
- Added `Plan::purge(string|Table $table, bool $resetIncrement = false)` and the `PurgeTable` operation to clear a table before schema changes. MySQL/MariaDB use `DELETE` or `TRUNCATE` depending on the reset option; SQLite uses `DELETE` and optionally removes the table's `sqlite_sequence` entry (the system table must exist when requesting a reset). Purges follow structure declaration order and use the existing migration logging, dry-run, and failure handling
- Added `compilePurgeTable(PurgeTable $purgeTable): iterable` to `DialectInterface`; custom dialect implementations must implement this method

### Changed

- Require internal `hectororm/*` packages with `self.version`, so each release depends on the exact same release of its sibling packages (#172)
- Refactored the plan compiler to separate responsibilities: a single ordering-only `Compiler` orchestrates the three compilation passes and delegates all DBMS-specific SQL to a `Dialect` (`Hector\Schema\Plan\Compiler\Dialect\DialectInterface`), with `MySQLDialect` and `SqliteDialect` implementations. This removes the large `switch` and the dialect-specific SQL that had leaked into the shared base class, and makes adding a new DBMS a single new `Dialect`. The SQLite table rebuild is now isolated in a dedicated `TableRebuilder`
- Compilation is now stateless: per-run state (schema, foreign-key-check management) travels in an immutable `CompilationContext` instead of mutable compiler properties
- `MySQLCompiler` and `SqliteCompiler` are kept as thin backward-compatible wrappers around `Compiler` (their constructor signature and behaviour are unchanged); the internal `AbstractCompiler` base class has been removed

### Fixed

- Preserve column character sets and collations in legacy MySQL/MariaDB `CHANGE COLUMN` renames
- Reject SQLite rebuilds that would reuse a schema snapshot after earlier structural changes to the same table in one plan; combine operations in a single `alter()` or use separate migrations
- Preserve generated expressions and storage modes in the legacy MySQL/MariaDB CHANGE COLUMN rename fallback; avoid reconstructing integer types with decimal precision/scale
- Preserve SQL expression and quoted literal defaults during SQLite rebuilds. Follow column rename chains, update generated references and index/local foreign-key metadata, and avoid copying dropped-and-readded columns. Reject rebuilds without surviving writable columns and ambiguous keyword rewrites before emitting destructive SQL
- Preserve column-level `ON UPDATE`, fractional seconds precision and temporal expression defaults when renaming columns via the legacy MySQL `CHANGE COLUMN` fallback

## [1.4.1] - 2026-07-31

### Fixed

- Inline foreign keys declared in `Plan::create()` into the `CREATE TABLE` statement on SQLite instead of emitting an unsupported `ALTER TABLE ... ADD CONSTRAINT ... FOREIGN KEY` (which failed with `near "CONSTRAINT": syntax error`)
- Skip standalone `AddForeignKey`/`DropForeignKey` operations on SQLite, which has no `ALTER TABLE` syntax to add or drop a foreign key (such changes go through the existing table rebuild)

## [1.4.0] - 2026-06-30

### Added

- `Hector\Schema\Plan\Raw` to express a column default as a raw SQL expression (e.g. `new Raw('CURRENT_TIMESTAMP()')`), emitted verbatim instead of being quoted as a string literal
- `TableOperation::addColumn()` and `AlterTable::modifyColumn()` now auto-detect `hasDefault` when it is omitted (`null`): the `DEFAULT` clause is enabled when a `Raw` expression or a non-null value is provided

### Fixed

- `Index::getColumns()` no longer throws `TypeError` on multi-column indexes (e.g. composite primary keys): the ordering comparator used `strcmp()` on the integer column positions, which fails under `strict_types`; it now uses the `<=>` operator
- Keep the numeric precision of a SQLite column type that has no scale (e.g. `DECIMAL(10)`, `INT(11)`): the precision was driven by the presence of a *scale*, so a precision-only type ended up with `numeric_precision = null` and the size was dropped on table rebuilds. Precision is now driven by the size, exclusively for numeric (non-string) types
- Parse SQLite column types with a MySQL-style trailing `unsigned` keyword (e.g. `int(10) unsigned`): the type was matched right-anchored, which captured only the trailing `unsigned` word, yielding the bogus type name `unsigned`, a lost size and `unsigned = false`. The type, size and `unsigned` flag are now parsed regardless of the keyword's position
- `ForeignKey::getReferencedTable()` now returns `null` instead of raising a `Call to a member function on null` error when the schema or its container cannot be resolved: the nullsafe operator was applied only to the first link of the chain and not propagated to `getSchema()`/`getTable()`
- Report every column of a composite primary key as not nullable on SQLite: `PRAGMA table_info` exposes `pk` as the 1-based position in the primary key, and the nullability check compared it to `1`, so the 2nd, 3rd… columns of a composite primary key were wrongly marked nullable
- Scope MySQL foreign-key introspection to the constraint schema: the join between `key_column_usage` and `referential_constraints` matched on the constraint name only, which is unique per schema, so another database holding a same-named foreign key produced a cartesian product (duplicated columns and `UPDATE`/`DELETE` rules read from the wrong database). The join now also matches `constraint_schema`
- Report a zero numeric scale as `0` instead of `null` on MySQL: `NUMERIC_SCALE` is falsy for integers and `DECIMAL(x,0)`, and a truthy check turned it into `null`, so `getNumericScale()` lost the distinction between "no scale" and "scale 0" (e.g. dropping the `,0` when re-compiling a column definition)
- Column default values that are SQL expressions (e.g. `CURRENT_TIMESTAMP()`) were quoted as string literals, producing invalid DDL such as `DEFAULT 'CURRENT_TIMESTAMP()'`; wrap them in `Hector\Schema\Plan\Raw` to emit them verbatim
- Preserve numeric precision/scale (e.g. `DECIMAL(10,2)`) on SQLite table rebuilds: columns carried over unchanged were reconstructed using only the string length, dropping precision/scale (`DECIMAL(10,2)` became `decimal`)
- Preserve the `INTEGER PRIMARY KEY` and its `AUTOINCREMENT` on SQLite table rebuilds: the generator now introspects the rowid primary key from `PRAGMA table_info` (it never appears in `PRAGMA index_list`) and detects `AUTOINCREMENT` on quoted identifiers, and the compiler emits `INTEGER` (not the `int` synonym, which SQLite rejects) for autoincrement columns. Previously both were silently dropped, corrupting the table on `modifyColumn`/rebuild

## [1.3.0] - 2026-05-12

### Added

- Schema Plan system for declarative schema migrations (tables, indexes, foreign keys, views)

### Deprecated

- The `$quoted` parameter on `Schema::getName()`, `Table::getName()`, `Table::getSchemaName()`, `Table::getFullName()`, `Table::getColumnsName()`, `Column::getName()`, `Column::getFullName()`, `Index::getColumnsName()`, `ForeignKey::getColumnsName()`, and `ForeignKey::getReferencedColumnsName()` is deprecated; use `Hector\Query\Statement\Quoted` for driver-aware identifier quoting instead

### Fixed

- Sanitize identifiers in SQLite schema generator to prevent SQL injection via PRAGMA statements
- PHPUnit deprecation warnings in tests (Generator passed as `$haystack`)
- Table charset detection on MariaDB 11.4.5+ by joining `information_schema.collation_character_set_applicability` on `FULL_COLLATION_NAME`

## [1.2.2] - 2026-02-05

_No changes in this release._

## [1.2.1] - 2026-01-13

_No changes in this release._

## [1.2.0] - 2026-01-13

_No changes in this release._

## [1.1.0] - 2025-11-21

### Changed

- Performed code cleanup and refactoring using Rector

## [1.0.0] - 2025-07-02

Initial release.
