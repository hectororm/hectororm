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

### Added

- `DateTimeInterface` values can now be bound to statements (`execute()`, `fetchOne()`, `fetchAll()`, `fetchColumn()`, `yieldAll()`, `yieldColumn()`), as an array value or through a `BindParam`/`BindParamList`: they are converted to the storage timezone of the connection and formatted when the statement is executed, instead of raising `Object of class DateTimeImmutable could not be converted to string`. The bind list given by the caller is never modified, and the logger receives the converted values (#203)
- Added the `$dateTimeFormat` (default `Y-m-d H:i:s`) and `$timezone` (default `null`: the PHP default timezone, like `DateTimeType`) parameters to `Connection::__construct()` and `Connection::fromPdo()`, with the `Connection::getDateTimeFormat()` and `Connection::getTimezone()` getters and the `Connection::DEFAULT_DATETIME_FORMAT` constant. `$timezone` is the storage timezone of the database; both values are preserved across serialization (#203)
- The `$timezone` of a connection is also applied to the session of the server when the connection is opened (read/write and read-only, and the PDO objects given to `Connection::fromPdo()`), so that `NOW()`, `CURRENT_TIMESTAMP` and MySQL/MariaDB `TIMESTAMP` columns follow the same timezone as the date/time values bound from PHP: `SET time_zone` on MySQL/MariaDB, `SET TIME ZONE` on PostgreSQL, nothing on SQLite. `UTC` is sent as `+00:00` and needs no timezone tables; a named timezone needs them on MySQL/MariaDB. A timezone refused by the server throws a `ConnectionException`. Without `$timezone`, the session is left untouched (#207)
- Added `DriverCapabilities::hasGeneratedColumns()` for the `GENERATED ALWAYS AS (...) STORED` baseline (MySQL 5.7.6+, MariaDB 10.2.1+, SQLite 3.31.0+ and PostgreSQL 12+) and `hasVirtualGeneratedColumns()` for VIRTUAL support in addition to that baseline (PostgreSQL 18+). Server version suffixes are accepted; unknown engines or versions return `false` (#205)
- Added `DriverCapabilities::hasUpsert()` for native upsert support (MySQL, MariaDB, SQLite 3.24.0+ and PostgreSQL 9.5+) and `DriverCapabilities::hasInsertRowAlias()` for the `INSERT ... VALUES (...) AS alias` row alias (MySQL 8.0.19+) (#192)
- `DriverCapabilities::hasForShare()`: whether the engine supports the `FOR SHARE` syntax for shared row locks (MySQL 8.0+, PostgreSQL); engines locking rows without it use `LOCK IN SHARE MODE` (MySQL < 8.0, MariaDB) (#219)

### Changed

- Date/time objects implementing `Stringable` (e.g. Carbon, Chronos) were bound through `__toString()`, in their own timezone; they are now converted like any other `DateTimeInterface`, with the format and storage timezone of the connection. The result only differs for an object whose timezone is not the storage timezone, or whose `__toString()` format is not the connection format (#203)
- **Interface compatibility (1.7):** third-party implementations of `DriverCapabilities` must implement `hasGeneratedColumns()` and `hasVirtualGeneratedColumns()` (#205), `hasUpsert()` and `hasInsertRowAlias()` (#192), and `hasForShare()` (#219). The interface describes the engines supported by Hector and can gain methods in minor releases

## [1.6.0] - 2026-10-18

### Added

- Added `rollBack(?bool $allTransactions = null)` on `Connection` and `ConnectionSet`: pass `false` to roll back only the current transaction level, or `true` for all Hector-managed levels. The default remains `true` in 1.x; implicit nested rollback emits `E_USER_DEPRECATED` ahead of a default of `false` in 2.0 (#184)
- Added `Connection::transaction(callable $work)` to run a unit of work in a transaction: commit and return the callback result on success, roll back and rethrow the original exception on failure. When a transaction is already active, the work runs inside a savepoint, so a failure only discards the nested work (#184)
- Added `ConnectionSet::transaction(callable $work)` to run a unit of work in a transaction on every connection of the set. Commits are not atomic across connections (#184)
- Added `DriverInfo::isRetryable(Throwable)` to detect transient concurrency failures (deadlocks, lock wait timeouts, serialization failures, SQLite busy/locked) through the exception chain, without hard-coding vendor error codes (#184)
- Added an `$attempts` parameter to `Connection::transaction()` and `ConnectionSet::transaction()` to retry the whole transaction on retryable failures. Nested transactions are never retried (#184)
- Added `Connection::afterCommit(callable $callback)` to run a callback once the outermost Hector-managed transaction is committed, in registration order. Callbacks of a released savepoint are promoted to the parent level and discarded with a rolled-back level or a failed attempt; without an active transaction, the callback runs immediately. A callback exception discards the remaining callbacks and is rethrown, but never rolls back nor retries the committed transaction. Registering inside a transaction opened directly on PDO throws a `LogicException`, and pending callbacks are discarded after an implicit commit (e.g. DDL on MySQL/MariaDB). This is an in-process hook, not a durable delivery mechanism (#189)

### Changed

- Nested manual `beginTransaction()` / `commit()` now create / release savepoints; `transaction()` reuses the public transaction methods (#184)
- `beginTransaction()` inside an externally opened PDO transaction now creates a savepoint instead of failing; committing or rolling back Hector's levels preserves the external transaction (#184)
- `beginTransaction()` now opens a real transaction when an implicit DDL commit left a stale nesting counter (#184)

### Deprecated

- Calling `rollBack()` without `$allTransactions` while several Hector transaction levels are active triggers an `E_USER_DEPRECATED`: it currently rolls back all levels, and will roll back only the current level in 2.0 (#184)

## [1.5.1] - 2026-10-16

_No changes in this release._

## [1.5.0] - 2026-10-15

### Added

- Added `DriverCapabilities::hasCheckConstraints()` for enforced CHECK support (MySQL 8.0.16+, MariaDB 10.2.1+, SQLite and PostgreSQL) and `DriverCapabilities::hasDropCheck()` for native `DROP CHECK` syntax detection. **Note:** these additions break compatibility with third-party implementations of `DriverCapabilities`, which must implement both methods
- Added `SQLiteCapabilities::hasGeneratedColumns()` to detect support for VIRTUAL and STORED generated columns (SQLite 3.31.0 or newer)
- Added an `$options` parameter to `Connection::__construct()` to pass driver-specific PDO connection options (the PDO constructor `$options` array), shared by both the read/write and read-only connections and preserved across serialization. **Note:** options such as `PDO::ATTR_AUTOCOMMIT` or `PDO::ATTR_ERRMODE` may interfere with the internal transaction handling and should not be altered lightly

## [1.4.1] - 2026-07-31

_No changes in this release._

## [1.4.0] - 2026-06-30

### Added

- Added `DriverCapabilities::hasTransactionalDdl()` to detect whether DDL statements participate in the surrounding transaction (true on SQLite/PostgreSQL, false on MySQL/MariaDB). **Note:** this adds a method to the `DriverCapabilities` interface, so any third-party implementation must implement it
- Added `ConnectionSet::beginTransaction()`, `ConnectionSet::commit()` and `ConnectionSet::rollBack()` to start/commit/roll back a transaction across every connection of the set

### Changed

- `LogEntry::__construct()` now requires a non-null `string $statement` (was `?string`): a log entry always represents a statement, and `getStatement(): string` previously threw a `TypeError` when the entry was built with `null`. The constructor now rejects `null` outright. No production caller is affected (`Logger::newEntry()` already typed `$statement` as non-null)
- `ConnectionSet::addConnection()` now throws a `ConnectionException` when a connection with the same name is already registered, instead of silently overwriting (and discarding) the previous one, which is a configuration error

### Fixed

- Fix the transaction counter desyncing when `beginTransaction()` fails: the counter is now incremented only after `PDO::beginTransaction()` succeeds (previously a failure left the counter incremented with no real transaction, permanently routing reads to the write PDO and making the next `commit()` call `PDO::commit()` without an active transaction). Nesting semantics are preserved (only the outermost call touches the real PDO)
- Fix `Connection::commit()`/`rollBack()` throwing `There is no active transaction` after a DDL statement issued an implicit `COMMIT` (MySQL/MariaDB): both now guard against `PDO::inTransaction()` and become a no-op when the transaction was already closed, instead of failing. This previously left a DDL migration applied but untracked (reported as failed and stuck pending)
- Fix `Connection::yieldColumn()` truncating the result set when a column value is boolean `false`: it now traverses the statement in `PDO::FETCH_COLUMN` mode instead of looping on `false !== fetchColumn()`, which conflated a `false` value with end-of-cursor (observable with PostgreSQL boolean columns)

### Security

- Mask `user`/`password`/`pwd` parameters embedded in the DSN before logging connection entries
- Convert PDO connection failures into a `ConnectionException` without secrets, and mark the `username`/`password` constructor arguments with `#[\SensitiveParameter]` to keep them out of stack traces on PHP < 8.2

## [1.3.0] - 2026-05-12

### Added

- Added `DriverInfo::getIdentifierQuote()` method to expose the driver-specific identifier quoting character
- Added `DriverCapabilities::hasRenameColumn()` to detect support for `RENAME COLUMN` syntax (false on MySQL < 8.0)

### Fixed

- Use `PDO::PARAM_NULL` for `null` values in `BindParam::findDataType()` instead of `PDO::PARAM_STR`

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
