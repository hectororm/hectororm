# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.7.2] - 2026-12-21

### Fixed

- **hectororm/orm**: `OrmFactory::orm()` and `OrmFactory::schemaContainer()` no longer open a database connection when the schema list is empty (#260)

## [1.7.1] - 2026-12-17

### Changed

- **hectororm/orm**: `yield()` and the default lazy `chunk()` now read rows from the connection as the iteration advances instead of collecting the whole result in a PHP array first, so the loop body or the callback runs while the result is active on the connection. With unbuffered MySQL queries (`PDO::MYSQL_ATTR_USE_BUFFERED_QUERY` set to `false`), a callback querying that connection (e.g. `Collection::load()`) now throws a `PDOException` (error 2014): use `chunk(..., lazy: false)` or `chunkPaginate()`. On SQLite, rows written through that connection during the iteration may now be returned by it: collect the identifiers before writing when the input set must not change (#244)

### Fixed

- **hectororm/orm**: Infer implicit OneToMany and ManyToOne columns from foreign keys to the primary index, including SQLite shorthand references and mixed-case identifiers. Prefer a same-name mapping and require explicit columns if ambiguity remains or a SQLite shorthand reference conflicts with the entity primary key (#243)
- **hectororm/orm**: Preserve unmapped columns when saving a partially mapped entity with GenericMapper (#239)
- **hectororm/orm**: OrmFactory now uses the SQLite schema generator for SQLite connections and reports unsupported drivers explicitly (#231)
- **hectororm/orm**: Many-to-many relationships now load both pivot keys and all extra columns without rewriting or copying loaded values on save. A grouped or distinct query keeps selecting the source-side pivot keys only (#241)
- **hectororm/orm**: Preserve the first letter of the default table name for entities in the global namespace (#242)
- **hectororm/query**: `fetchAll()` and `fetchColumn()` now yield results without first collecting every row in a PHP array. Driver-side buffering still depends on the PDO configuration. The result now stays active on the connection while the generator is iterated: with unbuffered MySQL queries, any other query on that connection throws a `PDOException` (error 2014) until the generator is exhausted or released; on SQLite, rows written through that connection during the iteration may be yielded. Collect the rows first, e.g. with `iterator_to_array()`, when the loop queries or writes through the same connection (#244)
- **hectororm/query**: A condition arrow function returning its own fluent group now renders the group once (#234)
- **hectororm/query**: Static query closures now preserve condition groups and values without binding an object on PHP 8.0+ (#232, #249)
- **hectororm/query**: INSERT and UPDATE now reject iterable assignment values instead of rendering them as SQL lists (#233)

## [1.7.0] - 2026-12-13

### Added

- **hectororm/connection**: `DateTimeInterface` values can now be bound to statements (`execute()`, `fetchOne()`, `fetchAll()`, `fetchColumn()`, `yieldAll()`, `yieldColumn()`), as an array value or through a `BindParam`/`BindParamList`: they are converted to the storage timezone of the connection and formatted when the statement is executed, instead of raising `Object of class DateTimeImmutable could not be converted to string`. The bind list given by the caller is never modified, and the logger receives the converted values (#203)
- **hectororm/connection**: Added the `$dateTimeFormat` (default `Y-m-d H:i:s`) and `$timezone` (default `null`: the PHP default timezone, like `DateTimeType`) parameters to `Connection::__construct()` and `Connection::fromPdo()`, with the `Connection::getDateTimeFormat()` and `Connection::getTimezone()` getters and the `Connection::DEFAULT_DATETIME_FORMAT` constant. `$timezone` is the storage timezone of the database; both values are preserved across serialization (#203)
- **hectororm/connection**: The `$timezone` of a connection is also applied to the session of the server when the connection is opened (read/write and read-only, and the PDO objects given to `Connection::fromPdo()`), so that `NOW()`, `CURRENT_TIMESTAMP` and MySQL/MariaDB `TIMESTAMP` columns follow the same timezone as the date/time values bound from PHP: `SET time_zone` on MySQL/MariaDB, `SET TIME ZONE` on PostgreSQL, nothing on SQLite. `UTC` is sent as `+00:00` and needs no timezone tables; a named timezone needs them on MySQL/MariaDB. A timezone refused by the server throws a `ConnectionException`. Without `$timezone`, the session is left untouched (#207)
- **hectororm/connection**: Added `DriverCapabilities::hasGeneratedColumns()` for the `GENERATED ALWAYS AS (...) STORED` baseline (MySQL 5.7.6+, MariaDB 10.2.1+, SQLite 3.31.0+ and PostgreSQL 12+) and `hasVirtualGeneratedColumns()` for VIRTUAL support in addition to that baseline (PostgreSQL 18+). Server version suffixes are accepted; unknown engines or versions return `false` (#205)
- **hectororm/connection**: Added `DriverCapabilities::hasUpsert()` for native upsert support (MySQL, MariaDB, SQLite 3.24.0+ and PostgreSQL 9.5+) and `DriverCapabilities::hasInsertRowAlias()` for the `INSERT ... VALUES (...) AS alias` row alias (MySQL 8.0.19+) (#192)
- **hectororm/connection**: `DriverCapabilities::hasForShare()`: whether the engine supports the `FOR SHARE` syntax for shared row locks (MySQL 8.0+, PostgreSQL); engines locking rows without it use `LOCK IN SHARE MODE` (MySQL < 8.0, MariaDB) (#219)
- **hectororm/datatypes**: Added `StorageTimezoneAwareInterface`, implemented by `DateTimeType`: `withStorageTimezone(DateTimeZone)` returns a new type reading and writing the stored values in the given timezone, for the layers knowing the timezone of the database (e.g. the connection of an entity). The `$timezone` of a `DateTimeType` is then only the timezone of the objects it returns; without a storage timezone, it is still used for both (#206)
- **hectororm/datatypes**: Added `TypeSet::has()` to know whether a type is declared, without catching the exception of `TypeSet::get()` (#229)
- **hectororm/orm**: Opt-in optimistic locking with an integer version column declared with the `Version` attribute: updates increment the version atomically. Stale saves and deletions throw an `OptimisticLockException` even on repeated attempts (#191)
- **hectororm/orm**: `Entity::expectVersion()` to validate a version submitted by a previous request; the next write stays conditioned on it, even after a refresh (#191)
- **hectororm/orm**: `MorphMany` and `MorphOne` attributes, and `Relationships::morphMany()` / `morphOne()`, to declare the parent side of a polymorphic relationship with an explicit `discriminator` mapping columns to string or integer values (e.g. `['commentable_type' => 'article']`): it filters reads and joins even with `orWhere()` relationship filters, and is written on children together with the parent key (#196)
- **hectororm/orm**: `Relationship::getDiscriminator()` to expose the fixed target column values of a polymorphic relationship (#196)
- **hectororm/orm**: `MorphTo` attribute and `Relationships::morphTo()` to declare the child side of a polymorphic relationship: repeated under the same `name`, it resolves to the target named by the row's discriminator; under its own `name`, it resolves to that target or `null`. Saving an assignment writes the key and discriminator and invalidates cached relationships sharing those columns (#197)
- **hectororm/orm**: Conditions through a `MorphTo` relationship with a single target (e.g. `where('article.title', ...)`) join on the discriminator; a relationship with several targets cannot be joined (#197)
- **hectororm/orm**: `MorphToMany` attribute and `Relationships::morphToMany()` to declare a many-to-many relationship through a pivot table shared with other entities: an explicit `discriminator` mapping pivot columns to string or integer values (e.g. `['taggable_type' => 'article']`) filters reads and joins and is part of every pivot write. Additional pivot data must use exact schema column names and cannot override the foreign keys or discriminator (#200)
- **hectororm/orm**: `ManyToMany::getPivotDiscriminator()` to expose the fixed pivot column values of a polymorphic many-to-many relationship (#200)
- **hectororm/orm**: `datetime_format` and `timezone` option keys on `OrmFactory::connection()` (and so `OrmFactory::orm()`), forwarded to the connection to convert the date/time values bound to statements. `timezone` accepts a timezone name or a `DateTimeZone`; an invalid name throws an `OrmException` (#203)
- **hectororm/orm**: The date/time columns of an entity are read and written in the storage timezone of its connection, like the values bound to statements: `ReflectionEntity::getType()` gives it to the types implementing `StorageTimezoneAwareInterface`, whether they come from the `TypeSet` or from a `#[Type]` attribute. The timezone of a `DateTimeType` is then the timezone of the returned objects (`null`: the PHP default timezone). Each entity follows its own connection; `DATE` columns are not converted, and the entities of a connection without timezone are unchanged (#206)
- **hectororm/orm**: Entity queries honor `forUpdate()`: `Builder::get()`, `find()`, `findAll()`, `all()`, `yield()` and `chunk()` load locked entities in a single query (e.g. `User::query()->forUpdate()->find(1)`); relations loaded with `with()` and pagination queries are not locked (#217)
- **hectororm/orm**: Entity queries honor `forShare()` the same way (e.g. `User::query()->forShare()->find(1)`) (#219)
- **hectororm/query**: `DateTimeInterface` values are supported wherever a value is bound (conditions, `BETWEEN`, `IN` lists, `insert()` and `update()` values, `Raw` binds): the connection converts them to its date/time format and storage timezone when the query runs (#203)
- **hectororm/query**: `QueryBuilder::upsert(array $rows, array $uniqueBy, ?array $update = null)` for a native, atomic "insert or update on conflict" in a single statement, with multiple rows, composite conflict keys, bound values and quoted column names. The SQL is driver- and version-aware: `ON DUPLICATE KEY UPDATE` on MySQL/MariaDB (through a row alias on MySQL 8.0.19+, `VALUES()` otherwise) and `ON CONFLICT ... DO UPDATE` on PostgreSQL 9.5+ and SQLite 3.24.0+. Without `$update`, every inserted column but the conflict ones is updated; with an empty list, existing rows are left untouched. An unsupported driver or version throws a `RuntimeException` instead of falling back to a non-atomic read-then-write. **Note:** MySQL/MariaDB detect the conflict on any primary/unique index and do not honor `$uniqueBy`, and the affected-row count is driver-specific (#192)
- **hectororm/query**: `Upsert` statement, with support for explicit bindings in `Raw` values, usable with or without a `QueryBuilder` (#192)
- **hectororm/query**: `QueryBuilder::forUpdate(bool $skipLocked = false)` to lock the rows selected by `fetchOne()`/`fetchAll()`/`fetchColumn()` as part of the builder state: a blocking `FOR UPDATE` by default, `FOR UPDATE SKIP LOCKED` on request (plain `FOR UPDATE` when the driver does not support it, no clause on SQLite). The lock never applies to `count()`, `exists()`, `getStatement()`, sub statements or pagination queries (#217)
- **hectororm/query**: `QueryBuilder::resetLock()` to remove the lock clause from the next queries; it does not release locks already acquired (#217)
- **hectororm/query**: `Component\Lock` and `Clause\Lock` (#217)
- **hectororm/query**: `QueryBuilder::forShare(bool $skipLocked = false)` to lock the selected rows in share mode, with the same scope as `forUpdate()`: `FOR SHARE` on MySQL 8.0+ and PostgreSQL, `LOCK IN SHARE MODE` on MySQL < 8.0 and MariaDB (and without driver information), no clause on SQLite; `SKIP LOCKED` on request when supported. `Component\Lock::FOR_SHARE` mode (#219)

### Changed

- **hectororm/connection**: Date/time objects implementing `Stringable` (e.g. Carbon, Chronos) were bound through `__toString()`, in their own timezone; they are now converted like any other `DateTimeInterface`, with the format and storage timezone of the connection. The result only differs for an object whose timezone is not the storage timezone, or whose `__toString()` format is not the connection format (#203)
- **hectororm/connection**: **Interface compatibility (1.7):** third-party implementations of `DriverCapabilities` must implement `hasGeneratedColumns()` and `hasVirtualGeneratedColumns()` (#205), `hasUpsert()` and `hasInsertRowAlias()` (#192), and `hasForShare()` (#219). The interface describes the engines supported by Hector and can gain methods in minor releases
- **hectororm/orm**: `Collection::load()` loads entities of different classes through their own mapper, so nested relations can be loaded on the mixed result of a `MorphTo` relationship; a relation missing on some of the classes is skipped for them (#197)
- **hectororm/query**: Paginators remove the builder lock from the queries they run (the original builder keeps it) (#217)
- **hectororm/schema**: SQLite and MySQL/MariaDB schema dialects now check generated-column support through `DriverCapabilities`, including the requested STORED/VIRTUAL mode, and throw `PlanException` when supplied capabilities deny support. Compilation without capabilities remains available for offline SQL generation without server-version validation (#205)

### Deprecated

- **hectororm/query**: `lock` and `skipLocked` parameters of `QueryBuilder::fetchOne()`/`fetchAll()`/`fetchColumn()`, and the protected `QueryBuilder::addLockForUpdate()`: use `forUpdate()` instead, removal in 2.0. Locking with `lock: true` triggers a single `E_USER_DEPRECATED` (replacing the 1.6 deprecation about omitting `skipLocked`), behaves as before and takes precedence over the builder lock (#217)

### Fixed

- **hectororm/datatypes**: `DateTimeType::fromSchema()` to an `int` property read the stored value in the PHP default timezone (`strtotime()`), whatever the timezone of the type: it now uses the same timezone as the returned objects and as `toSchema()`. The result only differs for a type whose timezone is not the PHP default timezone (#206)
- **hectororm/orm**: Restrict additional pivot data to non-key column names to protect many-to-many keys on insert and update (#204)
- **hectororm/orm**: `ReflectionEntity::getMapper()` kept the mapper of the first ORM created in the process: after the ORM was created again (e.g. between tests), loaded entities were tracked by the previous ORM and `save()` tried to insert them. It now returns the mapper of the current ORM (#225)
- **hectororm/orm**: `ReflectionEntity` kept the table, the version column check and the date/time storage types resolved with the first ORM created in the process: an ORM created again with another schema still used the previous one. They are now resolved again for the current ORM (#227)
- **hectororm/orm**: `ReflectionEntity::getType()` stored the `StringType` fallback of a column whose type was not declared in the `TypeSet` among the declared types of the entity: a type added later, or declared by an ORM created again, was ignored, and the fallback was serialized with the reflection. The fallback is no longer stored (#229)

## [1.6.0] - 2026-10-18

### Added

- **hectororm/connection**: Added `rollBack(?bool $allTransactions = null)` on `Connection` and `ConnectionSet`: pass `false` to roll back only the current transaction level, or `true` for all Hector-managed levels. The default remains `true` in 1.x; implicit nested rollback emits `E_USER_DEPRECATED` ahead of a default of `false` in 2.0 (#184)
- **hectororm/connection**: Added `Connection::transaction(callable $work)` to run a unit of work in a transaction: commit and return the callback result on success, roll back and rethrow the original exception on failure. When a transaction is already active, the work runs inside a savepoint, so a failure only discards the nested work (#184)
- **hectororm/connection**: Added `ConnectionSet::transaction(callable $work)` to run a unit of work in a transaction on every connection of the set. Commits are not atomic across connections (#184)
- **hectororm/connection**: Added `DriverInfo::isRetryable(Throwable)` to detect transient concurrency failures (deadlocks, lock wait timeouts, serialization failures, SQLite busy/locked) through the exception chain, without hard-coding vendor error codes (#184)
- **hectororm/connection**: Added an `$attempts` parameter to `Connection::transaction()` and `ConnectionSet::transaction()` to retry the whole transaction on retryable failures. Nested transactions are never retried (#184)
- **hectororm/connection**: Added `Connection::afterCommit(callable $callback)` to run a callback once the outermost Hector-managed transaction is committed, in registration order. Callbacks of a released savepoint are promoted to the parent level and discarded with a rolled-back level or a failed attempt; without an active transaction, the callback runs immediately. A callback exception discards the remaining callbacks and is rethrown, but never rolls back nor retries the committed transaction. Registering inside a transaction opened directly on PDO throws a `LogicException`, and pending callbacks are discarded after an implicit commit (e.g. DDL on MySQL/MariaDB). This is an in-process hook, not a durable delivery mechanism (#189)
- **hectororm/orm**: `Orm::transaction(callable $work)` to run a unit of work in a transaction on every connection; the in-memory state of entities is not restored on failure (#184)
- **hectororm/orm**: `$attempts` parameter on `Orm::transaction()` to retry the whole transaction on transient concurrency failures (#184)
- **hectororm/query**: `skipLocked` parameter on `QueryBuilder::fetchOne()`/`fetchAll()`/`fetchColumn()` (and the protected `addLockForUpdate()`): pass `lock: true, skipLocked: false` to get a blocking `FOR UPDATE` that waits for rows locked by another transaction instead of silently excluding them with `SKIP LOCKED`. When omitted, the current behavior (`SKIP LOCKED`) is preserved (#181)
- **hectororm/query**: `Statement\Increment` and `Statement\Decrement` assignment values for atomic arithmetic updates in a single statement (e.g. `update(['stock' => new Decrement(5)])` renders `stock = stock - :amount`); the amount accepts an `int`, a finite `float` or a numeric string and is always bound as a parameter (#190)
- **hectororm/query**: `Statement\AssignmentValueInterface` for UPDATE assignment values computed from the assigned column (#190)

### Changed

- **hectororm/connection**: Nested manual `beginTransaction()` / `commit()` now create / release savepoints; `transaction()` reuses the public transaction methods (#184)
- **hectororm/connection**: `beginTransaction()` inside an externally opened PDO transaction now creates a savepoint instead of failing; committing or rolling back Hector's levels preserves the external transaction (#184)
- **hectororm/connection**: `beginTransaction()` now opens a real transaction when an implicit DDL commit left a stale nesting counter (#184)
- **hectororm/orm**: `Orm::persist()` called inside an active transaction now uses a savepoint: on failure, only its own writes are rolled back instead of the whole caller transaction (#184)
- **hectororm/orm**: Relationship lifecycle transactions delegate database handling to `Connection::transaction()`; a failing rollback no longer replaces the original exception (#184)
- **hectororm/query**: `Component\AbstractComponent::getSubStatementValue()` throws an `InvalidArgumentException` when given an `AssignmentValueInterface` (e.g. in an INSERT or a condition), instead of binding the object (#190)

### Deprecated

- **hectororm/connection**: Calling `rollBack()` without `$allTransactions` while several Hector transaction levels are active triggers an `E_USER_DEPRECATED`: it currently rolls back all levels, and will roll back only the current level in 2.0 (#184)
- **hectororm/query**: Locking rows (`lock: true`) without passing `skipLocked` explicitly now triggers an `E_USER_DEPRECATED`: it currently behaves as `skipLocked: true`, and will default to `false` (blocking `FOR UPDATE`) in 2.0 (#182)

## [1.5.1] - 2026-10-16

### Fixed

- **hectororm/datatypes**: Avoid PHP 8.6 `is_a()` deprecations when converting scalar values to backed enum schema values.
- **hectororm/orm**: Avoid PHP 8.6 deprecations by using non-nullable array return types for entity debug information.
- **hectororm/orm**: Avoid PHP 8.5 `SplObjectStorage` deprecations when traversing materialized relationship graphs for lifecycle operations.

## [1.5.0] - 2026-10-15

### Added

- **hectororm/connection**: Added `DriverCapabilities::hasCheckConstraints()` for enforced CHECK support (MySQL 8.0.16+, MariaDB 10.2.1+, SQLite and PostgreSQL) and `DriverCapabilities::hasDropCheck()` for native `DROP CHECK` syntax detection. **Note:** these additions break compatibility with third-party implementations of `DriverCapabilities`, which must implement both methods
- **hectororm/connection**: Added `SQLiteCapabilities::hasGeneratedColumns()` to detect support for VIRTUAL and STORED generated columns (SQLite 3.31.0 or newer)
- **hectororm/connection**: Added an `$options` parameter to `Connection::__construct()` to pass driver-specific PDO connection options (the PDO constructor `$options` array), shared by both the read/write and read-only connections and preserved across serialization. **Note:** options such as `PDO::ATTR_AUTOCOMMIT` or `PDO::ATTR_ERRMODE` may interfere with the internal transaction handling and should not be altered lightly
- **hectororm/migration**: CHECK migration integration with transactional SQLite rebuilds, integrity verification and preservation of the original `foreign_keys` setting on success or failure
- **hectororm/orm**: `InverseOf` and programmatic `inverseOf()` declarations for structural inversion of an explicitly named relationship (#145)
- **hectororm/orm**: Independent query clauses and non-destructive parent-side defaults for `InverseOf`; lifecycle options are validated on the resulting relation (#145)
- **hectororm/orm**: `HasOneChild` and programmatic `hasOneChild()` / `oneToOne()` declarations for scalar child relations, with shared lifecycle policies and non-destructive `orphanRemoval: false` default (#135)
- **hectororm/orm**: Optional `isParent` on `OneToOne`: infer unambiguous FK direction/mappings, propagate parent keys after insertion, and invert resolved direction in `reverse()` while preserving the unresolved historical fallback until v2 (#135)
- **hectororm/orm**: Scalar assignment tracking for loaded and unloaded child replacement, atomic removal and retry after rollback; filtered-out children are never implicitly deleted (#135)
- **hectororm/orm**: Internal `LifecycleSnapshotInterface` shared by `Related`, ORM collections and `EntityData`; transaction snapshots retain pending scalar assignments independently of the existing PHP serialization format (#135)
- **hectororm/orm**: Added support for an `options` key in the `OrmFactory::connection()` configuration array, forwarded as the driver-specific PDO connection options to the created `Connection`
- **hectororm/orm**: Explicit `orphanRemoval` policy for `HasMany`, `Relationships::hasMany()` and `OneToMany`: detach nullable child links or delete removed children; omitted policy preserves historical deletion until v2 (#146)
- **hectororm/orm**: Shared child lifecycle operations and single-connection transactions with savepoint isolation and rollback restoration of mapped entity state, relation caches and collection removal tracking (#146)
- **hectororm/orm**: `Orm::lifecycle()` exposes a dedicated `Lifecycle` service for lifecycle transactions, child removal policies and internal change tracking (#146)
- **hectororm/orm**: Opt-in whole-collection replacement tracking limited to materialized members; query hydration and unseen rows never imply orphan removal (#146)
- **hectororm/schema**: Native column `charset` and `collation` options on `addColumn()` and `modifyColumn()`, including generated columns. MySQL/MariaDB emit both clauses; SQLite ignores charset and uses the supplied native collation name without translation
- **hectororm/schema**: SQLite column collation introspection, retained through serialization and table rebuilds, including unrelated changes and generated columns
- **hectororm/schema**: Native SQL definitions on `Table` (including views) and `Index`, with named trigger definitions attached to their table/view and implicit-index metadata. Definitions survive serialization; older payloads leave definitions unavailable
- **hectororm/schema**: SQLite CHECK additions/removals through table rebuilds, retaining named and anonymous CHECKs during unrelated rebuilds. CHECK-only changes preserve source table definitions, indexes, triggers, generated columns, rowids and AUTOINCREMENT history; incomplete CHECK metadata and unsafe dependency rewrites fail explicitly
- **hectororm/schema**: Named CHECK plan operations (`addCheck()` / `dropCheck()`) with non-empty input validation, CREATE compilation on MySQL/MariaDB/SQLite and native ALTER compilation on supported MySQL/MariaDB versions. MySQL-family CHECK compilation requires explicit enforcement capabilities, including for offline compilers
- **hectororm/schema**: CHECK introspection for MySQL/MariaDB and SQLite, preserving MySQL enforcement state and SQLite named/unnamed column and table constraints. Unsupported catalogs (including older MariaDB versions without `CHECK_CONSTRAINTS`) retain unknown metadata
- **hectororm/schema**: `CheckConstraint` metadata with nullable names, verbatim SQL expressions and nullable enforcement state; `Table` CHECK accessors and serialization preserve unnamed constraints and distinguish unavailable metadata from a known empty list, including when reading older serialized schemas
- **hectororm/schema**: `Generated` value object and `generated: Generated|string|null` on column operations, `addColumn()` and `modifyColumn()`. Strings declare VIRTUAL columns; `new Generated($expression, stored: true)` declares STORED columns on MySQL/MariaDB and SQLite 3.31+. Generated columns reject explicit defaults, AUTO_INCREMENT and useCurrentOnUpdate
- **hectororm/schema**: Generated-column introspection (`Column::getGenerationExpression()`, `isGenerated()`, `isGeneratedStored()`) with backward-compatible serialization. SQLite uses `table_xinfo` and token-aware extraction of generation expressions; hidden virtual-table implementation columns remain excluded
- **hectororm/schema**: Automatic SQLite table rebuilds for STORED column additions, preserving generated definitions and recalculating generated destinations instead of copying their values
- **hectororm/schema**: `useCurrentOnUpdate` option on column operations, `TableOperation::addColumn()` and `AlterTable::modifyColumn()` to emit MySQL/MariaDB `ON UPDATE CURRENT_TIMESTAMP` for `TIMESTAMP` / `DATETIME` columns, preserving fractional seconds precision. SQLite accepts and ignores this option without creating triggers
- **hectororm/schema**: `Column::getOnUpdate()` and `Column::getDatetimePrecision()` with MySQL/MariaDB introspection and backward-compatible serialization
- **hectororm/schema**: Added `Plan::purge(string|Table $table, bool $resetIncrement = false)` and the `PurgeTable` operation to clear a table before schema changes. MySQL/MariaDB use `DELETE` or `TRUNCATE` depending on the reset option; SQLite uses `DELETE` and optionally removes the table's `sqlite_sequence` entry (the system table must exist when requesting a reset). Purges follow structure declaration order and use the existing migration logging, dry-run, and failure handling
- **hectororm/schema**: Added `compilePurgeTable(PurgeTable $purgeTable): iterable` to `DialectInterface`; custom dialect implementations must implement this method

### Changed

- **hectororm/migration**: Require internal `hectororm/*` packages with `self.version`, so each release depends on the exact same release of its sibling packages (#172)
- **hectororm/orm**: Attribute-based relationship construction and dependency validation now happen on lookup; `getRelationships()` discovers declarations, while `exists()` and `count()` inspect them without constructing relationships. Programmatic declarations remain immediate (#153)
- **hectororm/orm**: Require internal `hectororm/*` packages with `self.version`, so each release depends on the exact same release of its sibling packages; prevents installing the ORM with `hectororm/connection` versions lacking the `options` constructor parameter used by `OrmFactory::connection()` (#170, #172)
- **hectororm/query**: Require internal `hectororm/*` packages with `self.version`, so each release depends on the exact same release of its sibling packages (#172)
- **hectororm/schema**: Require internal `hectororm/*` packages with `self.version`, so each release depends on the exact same release of its sibling packages (#172)
- **hectororm/schema**: Refactored the plan compiler to separate responsibilities: a single ordering-only `Compiler` orchestrates the three compilation passes and delegates all DBMS-specific SQL to a `Dialect` (`Hector\Schema\Plan\Compiler\Dialect\DialectInterface`), with `MySQLDialect` and `SqliteDialect` implementations. This removes the large `switch` and the dialect-specific SQL that had leaked into the shared base class, and makes adding a new DBMS a single new `Dialect`. The SQLite table rebuild is now isolated in a dedicated `TableRebuilder`
- **hectororm/schema**: Compilation is now stateless: per-run state (schema, foreign-key-check management) travels in an immutable `CompilationContext` instead of mutable compiler properties
- **hectororm/schema**: `MySQLCompiler` and `SqliteCompiler` are kept as thin backward-compatible wrappers around `Compiler` (their constructor signature and behaviour are unchanged); the internal `AbstractCompiler` base class has been removed

### Deprecated

- **hectororm/orm**: `BelongsTo` resolving to collections or parent-side `OneToOne` relations: use `InverseOf` with an explicit `foreignName`; existing behavior is preserved before v2 and warnings are emitted once per relation registry/name (#145)
- **hectororm/orm**: The implicit `OneToMany` deletion policy: declare `orphanRemoval: true` to preserve it across v2, whose target default is non-destructive detachment

### Fixed

- **hectororm/datatypes**: `DateTimeType::toSchema()` now normalizes date objects and strings containing an explicit timezone or offset to the configured timezone (or the ambient PHP default when none is configured), consistently with numeric timestamps. Fractional seconds are preserved according to the output format, and caller-owned date objects are not mutated (#158).
- **hectororm/migration**: Fully compile migrations before executing SQL, so compilation failures cannot leave partial DDL changes
- **hectororm/migration**: Move SQLite foreign-key toggles outside the migration transaction and reject rebuilds inside caller-owned transactions. Refresh supplied SQLite schema metadata between executed migrations; reject CHECK additions when session enforcement is disabled
- **hectororm/orm**: Avoid preloading an opposite relationship from a collection when its cardinality, mapping or query clauses require its own lookup (#145)
- **hectororm/orm**: Exclude generated columns from entity INSERT and UPDATE statements while preserving hydration and refresh, including saves that only change generated values. `MagicEntity` rejects assignments to generated columns as read-only (#168)
- **hectororm/orm**: Discover relationship attributes before resolving individual relationships, so named inversions no longer depend on declaration order (#153)
- **hectororm/orm**: Report the dependency path when relationship inversions form a cycle without a concrete definition (#153)
- **hectororm/orm**: Keep failed relationship attribute initialization retryable and expose cached relations only after their options and clauses are applied (#153)
- **hectororm/orm**: Preserve target-mismatch and ambiguity diagnostics across unresolved declarations, and skip unrelated in-progress relationships in column-filtered lookups (#153)
- **hectororm/orm**: One-to-one bidirectional saves can start at either entity without reinserting an active parent or child; child key propagation is shared with collection relations through `Lifecycle::linkChild()` (#135)
- **hectororm/orm**: Keep cascading saves and nested `persist()` batches inside the active lifecycle transaction, restore queued entity state on rollback, and cancel removed transient children before queued writes regardless of scheduling order
- **hectororm/orm**: Reject lifecycle writes when an event listener restores a detached link or redirects an attached child to a different parent
- **hectororm/orm**: Track explicit collection offset replacement and cancel removals when an entity is reattached before saving; transient removed children no longer cause invalid deletes
- **hectororm/orm**: Release removed child links before persisting replacements, preserving unique constraints and restoring pending edits when persistence fails
- **hectororm/schema**: Preserve column character sets and collations in legacy MySQL/MariaDB `CHANGE COLUMN` renames
- **hectororm/schema**: Reject SQLite rebuilds that would reuse a schema snapshot after earlier structural changes to the same table in one plan; combine operations in a single `alter()` or use separate migrations
- **hectororm/schema**: Preserve generated expressions and storage modes in the legacy MySQL/MariaDB CHANGE COLUMN rename fallback; avoid reconstructing integer types with decimal precision/scale
- **hectororm/schema**: Preserve SQL expression and quoted literal defaults during SQLite rebuilds. Follow column rename chains, update generated references and index/local foreign-key metadata, and avoid copying dropped-and-readded columns. Reject rebuilds without surviving writable columns and ambiguous keyword rewrites before emitting destructive SQL
- **hectororm/schema**: Preserve column-level `ON UPDATE`, fractional seconds precision and temporal expression defaults when renaming columns via the legacy MySQL `CHANGE COLUMN` fallback

## [1.4.1] - 2026-07-31

### Fixed

- **hectororm/schema**: Inline foreign keys declared in `Plan::create()` into the `CREATE TABLE` statement on SQLite instead of emitting an unsupported `ALTER TABLE ... ADD CONSTRAINT ... FOREIGN KEY` (which failed with `near "CONSTRAINT": syntax error`)
- **hectororm/schema**: Skip standalone `AddForeignKey`/`DropForeignKey` operations on SQLite, which has no `ALTER TABLE` syntax to add or drop a foreign key (such changes go through the existing table rebuild)

## [1.4.0] - 2026-06-30

### Added

- **hectororm/collection**: `Collection::unique()` and `LazyCollection::unique()` now accept an optional `Closure` that computes the comparison key of each item (`$value`, `$key`); items whose computed keys are strictly identical (`===`) are de-duplicated. This allows de-duplicating objects or arrays (e.g. by an `id`) without relying on their string cast. Without a callback the behaviour is unchanged
- **hectororm/connection**: Added `DriverCapabilities::hasTransactionalDdl()` to detect whether DDL statements participate in the surrounding transaction (true on SQLite/PostgreSQL, false on MySQL/MariaDB). **Note:** this adds a method to the `DriverCapabilities` interface, so any third-party implementation must implement it
- **hectororm/connection**: Added `ConnectionSet::beginTransaction()`, `ConnectionSet::commit()` and `ConnectionSet::rollBack()` to start/commit/roll back a transaction across every connection of the set
- **hectororm/datatypes**: `AbstractType::assertNullable()` helper to validate that a `null` value is permitted by the expected type (always allowed when no `ExpectedType` is provided)
- **hectororm/datatypes**: `TypeSet` now maps the `time`, `bit`, `binary` and `varbinary` MySQL column types (previously they threw `UnexpectedValueException`)
- **hectororm/datatypes**: New `DecimalType` for exact `DECIMAL`/`NUMERIC` columns: it keeps the value as its canonical numeric string instead of going through a lossy PHP `float`, and hydrates a `\BcMath\Number` (PHP 8.4+) when the entity property is typed as such. `TypeSet` now maps `decimal` and `numeric` to this type automatically (the approximate `float`/`double` types are unchanged), preventing precision loss on high-precision values such as monetary amounts
- **hectororm/query**: `Helper::isColumnReference()` to detect whether a value is a plain (possibly qualified/quoted) column reference, as opposed to an SQL expression/function, closure or sub-query. Quoted segments may contain dots/spaces, bare segments accept Unicode, and numeric literals are rejected
- **hectororm/query**: `Helper::explodePath()` to split a (possibly qualified/quoted) SQL identifier path on its dot separators, ignoring dots enclosed in a matching pair of identifier quotes, with an `explode()`-like `$limit` and a configurable `$quotes` parameter (defaults to backtick and double quote; pass `''` to split unconditionally)
- **hectororm/query**: `Pagination\AbstractQueryPaginator::extractColumnOrderItems()` returning the ORDER BY items that are plain column references (deterministic and materialisable)
- **hectororm/query**: `Helper::unquote()` to de-quote an identifier: trims surrounding whitespace then strips a matching enclosing quote pair (undoubling the inner quote character), with a configurable set of quote characters
- **hectororm/query**: `Pagination\AbstractQueryPaginator::fetchTotal()` extension point so subclasses can customise how the total is counted (e.g. count distinct primary keys instead of JOIN-inflated rows)
- **hectororm/query**: `Statement\RandomFunction` rendering the driver-specific random function (`RAND()` on MySQL/MariaDB, `RANDOM()` on SQLite/PostgreSQL) via `DriverInfo`
- **hectororm/schema**: `Hector\Schema\Plan\Raw` to express a column default as a raw SQL expression (e.g. `new Raw('CURRENT_TIMESTAMP()')`), emitted verbatim instead of being quoted as a string literal
- **hectororm/schema**: `TableOperation::addColumn()` and `AlterTable::modifyColumn()` now auto-detect `hasDefault` when it is omitted (`null`): the `DEFAULT` clause is enabled when a `Raw` expression or a non-null value is provided

### Changed

- **hectororm/collection**: `Collection::chunk()` no longer accepts the undocumented `?callable $callback` second argument that `LazyCollection::chunk()` and `CollectionInterface::chunk(int $length)` did not have; it now matches the interface and `array_chunk()`. Use `->chunk($length)->map($callback)` for the previous behaviour
- **hectororm/collection**: Documented `LazyCollection`'s single-use contract: terminal operations drain the underlying generator, so the data must be materialised with `collect()` (or a `Collection` used) to be traversed more than once
- **hectororm/connection**: `LogEntry::__construct()` now requires a non-null `string $statement` (was `?string`): a log entry always represents a statement, and `getStatement(): string` previously threw a `TypeError` when the entry was built with `null`. The constructor now rejects `null` outright. No production caller is affected (`Logger::newEntry()` already typed `$statement` as non-null)
- **hectororm/connection**: `ConnectionSet::addConnection()` now throws a `ConnectionException` when a connection with the same name is already registered, instead of silently overwriting (and discarding) the previous one, which is a configuration error
- **hectororm/datatypes**: `AbstractType::equals()` (the dirty-checking base used by most types) no longer compares with loose `==`. `null` is equal only to `null`, and scalars are compared by their string form, so real changes previously hidden (e.g. `"1e3"` vs `"1000"`, `"1.0"` vs `"1"`, `null` vs `""`) are now detected and persisted, while the legitimate int/float vs numeric-string juggling between the entity and the database value (e.g. `1` vs `"1"`) still compares as equal
- **hectororm/datatypes**: All concrete types now handle `null` consistently: `fromSchema(null)` returns `null` when the expected type allows it (or when no expected type is given) and throws `ValueException` otherwise; `toSchema(null)` returns `null` so nullable columns persist as SQL `NULL`. The return types of `BooleanType::toSchema()` (`?int`) and `StringType`/`DateTimeType`/`UuidType`/`RamseyUuidType`/`SetType` `toSchema()` (`?string`) were widened accordingly
- **hectororm/migration**: The `DbTracker` tracking table now has an `id` auto-increment column (driver-specific: `INTEGER PRIMARY KEY AUTOINCREMENT` on SQLite, `INT AUTO_INCREMENT PRIMARY KEY` on MySQL/MariaDB, `INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY` on PostgreSQL) used to replay applied migrations in their exact application order, and `migration_id` is now a `UNIQUE` column instead of the primary key. `DbTracker` now ensures the table exists (via `CREATE TABLE IF NOT EXISTS`) before reading it, then orders by `id`. A tracking table created by a previous (unreleased) iteration without the `id` column can no longer be read and raises a clear `MigrationException` asking to upgrade the tracking table schema (no silent fallback, no automatic table migration)
- **hectororm/migration**: `DbTracker` now stores `applied_at` in UTC (`gmdate()`) instead of the local timezone
- **hectororm/migration**: `MigrationRunner` now records the tracking write inside the migration transaction when the driver supports transactional DDL (SQLite/PostgreSQL), so a migration and its tracking row commit or roll back atomically
- **hectororm/orm**: `Entity\ReflectionEntity::getTable()` now caches the resolved `Table` (the `??=` assignment that was intended but missing), avoiding a repeated schema-container lookup on every query build, hydration, persist and relationship resolution. No behaviour change
- **hectororm/orm**: `Query\Component\Conditions` relationship detection now relies on the shared `Helper::isColumnReference()` and `Helper::explodePath()` helpers instead of a local regex and `explode('.')`, keeping the same behaviour for relation conditions (e.g. `where('relation.column', ...)`)
- **hectororm/pagination**: The `OffsetPaginationRequest` and `RangePaginationRequest` constructors now throw `InvalidArgumentException` on invalid values (`page`/`perPage` < 1, `start` < 0, `end` < `start`), consistent with the `OffsetPagination` and `RangePagination` model classes. The `fromRequest()`/`fromHeader()` factories keep clamping untrusted HTTP input silently and never throw.
- **hectororm/query**: Cursor pagination now ignores ORDER BY expressions that are not column references (e.g. `ORDER BY RAND()`) instead of producing an invalid cursor navigation; if no column-based ORDER BY remains, it throws as before
- **hectororm/query**: `Statement\Quoted` now splits composite identifiers with `Helper::explodePath()`, so a dot enclosed in identifier quotes (e.g. `` `a.b`.`c` ``) is no longer mistaken for a segment separator
- **hectororm/query**: `Helper::trim()` second parameter is now the set of characters to strip (defaults to whitespace) instead of a single quote character; identifier de-quoting moved to the new `Helper::unquote()`. `Statement\Quoted`, the alias handling of `Component\Columns`/`Component\Join`/`Component\Table`, and `Pagination\AbstractQueryPaginator::normalizeColumnKey()` now rely on `Helper::unquote()`/`Helper::explodePath()`

### Removed

- **hectororm/orm**: Removed unused `AbstractMapper::getPrimaryHash()` and `AbstractMapper::getDataHash()` (dead code, not part of the `Mapper` interface and never called); `getPrimaryHash()` additionally crashed on entities without a primary key
- **hectororm/orm**: Removed the unreachable loose `!=` fallback in `AbstractMapper::getEntityAlteration()`: `ReflectionEntity::getType()` always returns a `TypeInterface` (a mapped type, a `StringType` fallback, or it throws) and every `TypeInterface::equals()` returns a strict `bool`, so the column comparison now relies solely on the type's `equals()`

### Fixed

- **hectororm/collection**: `Collection::median()` (and `LazyCollection::median()`, which delegates to it) returned a wrong result on unsorted data: it read the middle element by key after an `asort()` that preserves keys, instead of by position. Values are now re-indexed after sorting
- **hectororm/collection**: `LazyCollection::slice()` (and therefore `get()`) no longer drains the whole source for a positive offset/length window: once the window is filled it stops consuming the underlying generator, restoring the lazy contract and making `get()`/`slice()` usable on very large or infinite generators
- **hectororm/collection**: `LazyCollection::unique()` now de-duplicates items consistently with `Collection::unique()` / `array_unique()`: items are compared by their string cast (default `SORT_STRING` semantics) instead of a loose `==`, so it no longer merges distinct values that share the same numeric value (e.g. `'1e3'`/`'1000'`)
- **hectororm/collection**: `Collection::search()` and `LazyCollection::search()` no longer treat a string/array that happens to be callable (e.g. `'trim'`, `'date'`) as a predicate: only a `Closure` is now used as a predicate, any other value is searched as a value (previously `is_callable($needle)` invoked such strings as functions instead of comparing them)
- **hectororm/collection**: `LazyCollection::chunk()` now throws a `ValueError` for a length `<= 0`, consistently with `array_chunk()` and `Collection::chunk()` (it previously built chunks of a single element)
- **hectororm/collection**: `Collection::multiSort()` / `LazyCollection::multiSort()` now require at least one comparator in their signature (`multiSort(callable $callback, callable ...$_callback)`); calling them without any argument used to invoke a `null` comparator and fail with "null is not callable", and now raises a native `ArgumentCountError`
- **hectororm/collection**: `LazyCollection::flip()` no longer throws a fatal `TypeError` on non-scalar items; such values are now skipped, mirroring `array_flip()`'s "entry skipped" behaviour (`Collection::flip()` already delegated to `array_flip()` and is unchanged)
- **hectororm/connection**: Fix the transaction counter desyncing when `beginTransaction()` fails: the counter is now incremented only after `PDO::beginTransaction()` succeeds (previously a failure left the counter incremented with no real transaction, permanently routing reads to the write PDO and making the next `commit()` call `PDO::commit()` without an active transaction). Nesting semantics are preserved (only the outermost call touches the real PDO)
- **hectororm/connection**: Fix `Connection::commit()`/`rollBack()` throwing `There is no active transaction` after a DDL statement issued an implicit `COMMIT` (MySQL/MariaDB): both now guard against `PDO::inTransaction()` and become a no-op when the transaction was already closed, instead of failing. This previously left a DDL migration applied but untracked (reported as failed and stuck pending)
- **hectororm/connection**: Fix `Connection::yieldColumn()` truncating the result set when a column value is boolean `false`: it now traverses the statement in `PDO::FETCH_COLUMN` mode instead of looping on `false !== fetchColumn()`, which conflated a `false` value with end-of-cursor (observable with PostgreSQL boolean columns)
- **hectororm/datatypes**: `StringType::fromSchema()` now resolves backed-enum typed columns: the `is_a()` class-string check was missing its third `$allow_string` argument, so the `BackedEnum` branch was never reached and valid enum values were rejected with a "not builtin" error
- **hectororm/datatypes**: `StringType::toSchema()` now serializes a `BackedEnum` to its backing value, making the round-trip symmetric with `fromSchema()`; previously an entity with a backed-enum property could be hydrated but not persisted (the enum was neither scalar nor `Stringable`, so it raised a "cast" error)
- **hectororm/datatypes**: `StringType::fromSchema()` now hydrates int-backed enums from the numeric strings returned by PDO (the value is coerced to the enum backing type) and wraps the native `TypeError`/`ValueError` raised by `Enum::from()` in a `ValueException`; previously an int-backed enum could never be hydrated from MySQL (raw `TypeError`) and an unknown enum value leaked a raw `ValueError`
- **hectororm/datatypes**: `DateTimeType::fromSchema()` now raises a `ValueException` when an invalid date is requested as an `int`, instead of silently casting `strtotime()`'s `false` to `0` (1970-01-01)
- **hectororm/datatypes**: `JsonType::fromSchema()` null handling is now reachable (the `assertScalar()` call previously rejected `null` before the null branch could run)
- **hectororm/datatypes**: `JsonType::fromSchema()` with a `stdClass`-typed property now uses `JSON_THROW_ON_ERROR` instead of the misplaced encode-only `JSON_FORCE_OBJECT` flag (which `json_decode` ignored): invalid JSON now raises a `ValueException` instead of returning `null` silently, and the decoded value is cast to `stdClass` so a JSON array or scalar always yields an object instead of a PHP array/scalar
- **hectororm/datatypes**: `JsonType::equals()` now compares both sides canonically (recursive key sorting) so object/associative-array values with a different key order are considered equal, avoiding spurious `UPDATE` queries; it also no longer triggers a `TypeError` when the schema side is already a decoded array
- **hectororm/datatypes**: `UuidType::fromSchema()` no longer triggers a `strlen(null)` deprecation and casts the value to string before length checks
- **hectororm/datatypes**: `UuidType` now validates the value as a 16-byte binary string, a 32-character hexadecimal string or a 36-character dashed UUID before formatting; a malformed value now raises a `ValueException` instead of being returned unchanged (`fromSchema()`), emitting a `hex2bin()` warning and returning `false` (`toSchema()` binary), or raising a raw `vsprintf()` "must contain 8 items" error (`toSchema()` string)
- **hectororm/datatypes**: `SetType::equals()` now treats an empty string and an empty array as the same empty set (empty members are stripped), avoiding a spurious "not equal" result that triggered unnecessary `UPDATE` queries
- **hectororm/datatypes**: `JsonType::equals()` no longer uses `empty()` against a NULL column, which wrongly treated meaningful falsy JSON values (`0`, `0.0`, `false`, `[]`, `'0'`) as unchanged so they were never persisted; only an empty JSON payload (empty string) is now considered equal to a NULL column
- **hectororm/datatypes**: `DateTimeType` now applies a single, consistent timezone to every conversion path. Previously the numeric/timestamp path (`@timestamp`) rendered UTC wall-clock while the string and object paths used the ambient PHP timezone, so the same instant produced different values and round-trips could shift. An optional `$timezone` constructor argument has been added (defaulting to `null`, i.e. the ambient `date_default_timezone_get()`, which preserves the previous string-path behaviour while making the numeric path agree with it)
- **hectororm/datatypes**: `NumericType` now rejects non-numeric strings with a `ValueException` instead of silently coercing them to `0`/`0.0` through `settype()` (e.g. `fromSchema('abc')` previously returned `0`). Booleans and already-numeric values are unaffected, and the legitimate `float`-to-`int` truncation driven by the configured numeric type is preserved
- **hectororm/datatypes**: `BooleanType` now resolves the textual values `"true"`/`"false"` before casting, so a column holding the string `"false"` is no longer interpreted as `true` when the entity property is typed `bool`/`int` (the textual normalization previously applied only when no expected type was set, and `settype((bool) "false")` yields `true`)
- **hectororm/datatypes**: `EnumType` now hydrates int-backed enums from the numeric strings returned by PDO (the value is coerced to the enum backing type), so an int-backed enum is no longer impossible to read from MySQL (raw `TypeError`); it also wraps the native `TypeError`/`ValueError` raised by `from()`/`toSchema()` in a `ValueException`. In "try" mode a type mismatch now yields `null` instead of a `TypeError`
- **hectororm/datatypes**: `SetType::fromSchema()` now hydrates an empty SET as an empty array instead of `['']` (a single empty member), and `SetType::toSchema()` now accepts the raw comma-separated string in addition to an array, so a SET property typed as `string` is persistable (round-trip symmetric with `fromSchema()`)
- **hectororm/migration**: `FileTracker` now writes its JSON tracking file atomically (write to a temporary file in the same directory, then `rename()` over the target) and detects partial writes (bytes written must match the payload), so a crash mid-write can no longer truncate or corrupt the tracking file (the source of truth)
- **hectororm/migration**: `DirectoryProvider` now orders recursively-scanned migrations by file name instead of by absolute path, so a timestamp-prefixed migration in a subdirectory is no longer mis-ordered relative to one at the root (sorting full paths interleaved directories, e.g. `20260301_Root.php` sorted before `sub/20260101_Nested.php`). `Psr4Provider` keeps ordering by fully-qualified class name (it has no timestamp-in-filename convention); the file sort key is exposed via a protected `sortKey()` hook
- **hectororm/migration**: Directory/PSR-4 migration providers now reject a non-instantiable migration class (e.g. an abstract class that implements `MigrationInterface`) with a clear `MigrationException` instead of letting `new` raise a raw `Error` (the class is checked with `ReflectionClass::isInstantiable()` before direct construction; classes built by the PSR-11 container are left to the container)
- **hectororm/migration**: `DbTracker::markReverted()` is now idempotent: deleting a migration it does not track is a no-op instead of throwing. This stops a `ChainTracker` from breaking mid-way (leaving trackers out of sync) when reverting a migration that only some trackers recorded
- **hectororm/migration**: `ChainTracker` now validates its strategy in the constructor (throwing `MigrationException` on an unknown value) instead of only failing later on the first read operation
- **hectororm/migration**: `MigrationRunner` now runs a migration's own `up()`/`down()` (the user code that builds the `Plan`) inside the failure handling: an exception thrown while building the plan is logged, dispatched as a `MigrationFailedEvent` and wrapped in a `MigrationException` (with the original as `previous`), like an execution failure — previously it escaped raw. A failing `rollBack()` in the error path no longer masks the original exception, and a rollback is attempted only when a transaction was actually started
- **hectororm/migration**: `MigrationRunner` no longer leaves the database in an "applied but untracked" state when tracking fails: on transactional-DDL drivers the whole migration is rolled back, and on other drivers a tracking failure now raises a `MigrationException` and dispatches a `MigrationFailedEvent` instead of throwing silently outside the error path
- **hectororm/migration**: `DbTracker` now replays migrations in their exact application order via the `id` auto-increment column. Previously it ordered by `applied_at` (second precision) then `migration_id` (alphabetical), so migrations applied within the same second were re-ordered alphabetically, causing `down()` to revert them in the wrong order
- **hectororm/migration**: `DbTracker::markApplied()` is now safe against concurrent processes: it uses an "ignore duplicates" insert and checks the affected-row count (1 = applied, 0 = already inserted by another process) instead of a non-atomic check-then-insert that could raise a unique-constraint violation when two runners marked the same migration at once
- **hectororm/migration**: `MigrationRunner::down()` now reverts migrations in their actual application order (as recorded by the tracker), newest first, instead of the reverse provider order. This fixes incorrect rollback order when migrations were applied out of order. Applied migrations no longer resolvable by the provider are skipped.
- **hectororm/migration**: `DbTracker` operations (`isApplied`, `markApplied`, `markReverted`, iteration) no longer break when the tracking table name needs quoting (e.g. a reserved word such as `order`); previously only `createTable()` quoted it
- **hectororm/orm**: Fix `OrmFactory::orm()` fataling with `Call to a member function set() on null` when called without a cache (the default): the cache write is now nullsafe (`$cache?->set(...)`), matching the already-nullsafe `$cache?->get(...)`, so the factory is usable without a PSR-16 cache
- **hectororm/orm**: Fix `#[Type]` precedence in `ReflectionEntity`: a `#[Type('col', ...)]` declared in a subclass was overwritten by the same column declared in a parent class (the hierarchy walk unconditionally reassigned the column key). The child now wins (first-write-wins), consistent with how `#[Mapper]` and `#[Table]` resolution already stop at the first match
- **hectororm/orm**: Fix `Entity::load()` fataling with `Call to a member function load() on null` when a nested relation is requested on a `ManyToOne`/`HasOne` that resolves to `null` (e.g. `$film->load(['original_language' => ['films']])` when `original_language_id` is `NULL`): the nested load is now nullsafe and is skipped when the relation is null
- **hectororm/orm**: Fix silently losing a modified primary key on `update`: changing a primary-key value on a loaded entity and saving it used to build the `UPDATE` `WHERE` clause from the new (non-existent) key while stripping the key from the `SET` clause, so no row was updated and the entity was silently reverted to its original key on refresh. `AbstractMapper::updateEntity()` now throws a `MapperException` when the primary key of a loaded entity has been mutated
- **hectororm/orm**: `Relationship\ManyToOne::valid()` now accepts a subclass of the target entity (`instanceof`) instead of requiring the exact class, so a related entity that extends the target is no longer rejected
- **hectororm/orm**: `Mapper\AbstractMapper::refreshEntity()` no longer falls back to a condition built from all the entity's columns (or an unconditioned `SELECT`) when no primary value is available: it now throws a clear `MapperException` instead of risking hydrating an arbitrary row. The not-found message typo ("unexciting") is fixed to "non-existing"
- **hectororm/orm**: Fix `OneToMany::linkNative()` not clearing detached entities: after deleting the detached children it now calls `$foreign->clearDetached()` (as `ManyToMany::linkNative()` already does). Previously a second save of the parent re-iterated the already-deleted children and threw `OrmException('Entity does not exists in storage')`
- **hectororm/orm**: Fix `Entity::isEqualTo()` and `OneToMany::linkNative()` dropping falsy primary-/foreign-key values (`0`, `'0'`): `array_filter()` is now called with a `null`-only callback so an entity (or relation) whose key is `0` is no longer treated as having no key. `isEqualTo()` now filters both compared primary-key arrays identically (previously only the left side was filtered, breaking comparison of composite keys containing a falsy value). This also fixes `Collection::contains()` for such entities
- **hectororm/orm**: Fix `ManyToMany::linkNative()` doubling the in-memory related collection on every `save()`: when the relation was already loaded, `Related::get()` returned the very same collection instance that was passed in as `$foreign`, so appending it onto itself duplicated its content (and triggered a redundant pivot `EXISTS`/`UPDATE` per duplicate). The append loop is now skipped when the two are the same instance, and otherwise only adds entities not already contained
- **hectororm/orm**: Fix `ManyToMany::linkNative()` losing pivot foreign keys and never persisting pivot data: pivot keys (foreign keys, from `getPivotData()`) and additional pivot data (`getPivot()->getData()`) are now handled separately. Previously, when the foreign entity carried a `PivotData`, the resolved foreign keys were overwritten by the (possibly empty) extra data — causing an unjustified `RelationException` when re-attaching an already-loaded entity (empty `getData()`), an `INSERT` without the foreign-key columns when the extra data was non-empty, and an `UPDATE` that rewrote the keys to themselves and never persisted pivot-data changes. The `INSERT` now merges keys and extra data, and the `UPDATE` writes only the additional data (skipped when there is none)
- **hectororm/orm**: Fix `RegularRelationship::getBuilder()` and `ManyToMany::getBuilder()` emitting an invalid `IN (  )` clause when the source key-set is empty (e.g. an entity whose foreign key is `NULL`, such as `film.original_language_id`): both now check the resolved key values and return an unfiltered builder when there are none, instead of guarding only on the entity count. `RegularRelationship::get()` now also computes its emptiness guard on the filtered entities (consistent with the builder it then calls)
- **hectororm/orm**: Fix loose `==`/`!=` key-tuple comparison during eager-loading association (`ManyToOne`, `OneToOne`, `OneToMany`, `ManyToMany`): a new normalized per-key comparison keeps the int/string tolerance (e.g. `5` and `"5"`) but no longer coerces numeric-looking strings (`"01"` vs `"1"`, `"1e2"` vs `"100"`) nor conflates `null` with `0`, preventing wrong associations on string-typed numeric keys
- **hectororm/orm**: Fix `Orm::persist()` failing on any pending entity: `EntityStorage::getIterator()` wrapped the underlying `WeakMap` in an `IteratorIterator`, which yields the statuses (map values) instead of the entities, so `persist()` passed integers to `persistEntity()` and always threw `OrmException('Error while persisting entities')`. Iteration now yields the `Entity` instances.
- **hectororm/orm**: Fix `Orm::persist()` calling `beginTransaction()`/`commit()`/`rollBack()` on `ConnectionSet`, which did not implement them (fatal `Error`); the transaction now spans every connection of the set
- **hectororm/orm**: Fix `SQLSTATE[HY000] 3065` in optimized pagination (`Builder::paginate(..., optimized: true)`) when ordering by a non-primary-key column: ORDER BY column references are now added to the `SELECT DISTINCT` id subquery (SQL-standard, portable across MySQL/MariaDB/PostgreSQL/SQLite). SQL expressions such as `RAND()` are intentionally not mirrored, to preserve de-duplication.
- **hectororm/orm**: Fix inflated total in optimized pagination (`Builder::paginate(..., optimized: true, withTotal: true)`) when the query has a duplicating JOIN: the total now counts distinct primary keys (via the same `SELECT DISTINCT` subquery used to fetch items) instead of the JOIN-inflated row count
- **hectororm/orm**: Fix `Undefined array key` warning in `AbstractMapper::getEntityAlteration()` when the entity's stored original data does not contain all checked columns (e.g. after a partial-column fetch): missing columns are now reported as altered instead of emitting a warning
- **hectororm/orm**: Fix `Builder::findOrFail()` not throwing `NotFoundException` when called with several primary keys that all match nothing: `find()` returns an empty `Collection` in that case, and `empty()` is always false on an object, so the emptiness is now checked explicitly
- **hectororm/orm**: Fix `MagicEntity` magic accessors blocking `#[Hidden]` columns: `__isset()` no longer hides them, so reading, writing and `isset()` work again (hidden becomes an output filter only, aligned with Eloquent/Doctrine)
- **hectororm/pagination**: A pagination built from a generator can now be iterated after `count()`, `isEmpty()`, `getArrayCopy()` or `jsonSerialize()` materialised it: `getIterator()` serves the cached items instead of returning the exhausted generator (which raised "Cannot rewind/traverse an already closed generator")
- **hectororm/pagination**: `OffsetPaginationNavigator::getLastRequest()` no longer returns a request for page `0` when the total is `0` (an empty result set): it returns `null`, consistently with `RangePaginationNavigator`. This previously produced a `Link rel="last"` to `page=0` (an invalid page yielding a negative offset)
- **hectororm/pagination**: `OffsetPaginator`, `CursorPaginator` and `RangePaginator` now validate their per-page/limit configuration in the constructor (`defaultPerPage`/`defaultLimit` must be `>= 1`, and `maxPerPage`/`maxLimit` must be `>= 1` or `false`), throwing `InvalidArgumentException` instead of silently producing a `LIMIT 0`
- **hectororm/pagination**: `PaginationView` no longer reports `end < start` for an empty page: `start`/`end` are `null` when the page has no items, instead of `start = offset` and `end = offset - 1` (e.g. `0` / `-1`)
- **hectororm/pagination**: `CacheCursorStorage::store()` now throws a `RuntimeException` when the underlying PSR-16 cache `set()` returns `false`, instead of returning a cursor name that was never stored (and would be unresolvable later)
- **hectororm/query**: `Insert::ignore()` / `QueryBuilder::ignore()` now emit driver-specific "ignore duplicates" syntax instead of always producing the MySQL-only `INSERT IGNORE`, which raised a syntax error on SQLite and PostgreSQL: SQLite gets `INSERT OR IGNORE`, PostgreSQL gets the `ON CONFLICT DO NOTHING` suffix, and MySQL/MariaDB (or an unknown/absent driver) keep `INSERT IGNORE`
- **hectororm/query**: `Order::random()` now emits the driver-specific random function instead of a hardcoded `RAND()` (invalid on SQLite/PostgreSQL, which use `RANDOM()`); the function is resolved at render time from `DriverInfo`
- **hectororm/query**: `whereIn`/`whereNotIn`/`havingIn`/`havingNotIn` (and the `IN` auto-detected by `Conditions::equal()`) with an empty list no longer emit an invalid `IN (  )` clause: `IN []` now renders the always-false `1 = 0` and `NOT IN []` the always-true `1 = 1`, preserving the correct set semantics across drivers
- **hectororm/query**: `QueryBuilder` locking (`fetchOne`/`fetchAll`/`fetchColumn` with `lock: true`) now emits a plain `FOR UPDATE` on drivers that lock rows but do not support `SKIP LOCKED` (e.g. MySQL < 8.0), instead of silently emitting no lock clause at all
- **hectororm/query**: `Statement\Quoted` now drops empty segments (leading/trailing/double dots, empty identifier) instead of emitting invalid SQL like `` `a`.`b`. `` or an empty string; an all-empty identifier returns `null`
- **hectororm/schema**: `Index::getColumns()` no longer throws `TypeError` on multi-column indexes (e.g. composite primary keys): the ordering comparator used `strcmp()` on the integer column positions, which fails under `strict_types`; it now uses the `<=>` operator
- **hectororm/schema**: Keep the numeric precision of a SQLite column type that has no scale (e.g. `DECIMAL(10)`, `INT(11)`): the precision was driven by the presence of a *scale*, so a precision-only type ended up with `numeric_precision = null` and the size was dropped on table rebuilds. Precision is now driven by the size, exclusively for numeric (non-string) types
- **hectororm/schema**: Parse SQLite column types with a MySQL-style trailing `unsigned` keyword (e.g. `int(10) unsigned`): the type was matched right-anchored, which captured only the trailing `unsigned` word, yielding the bogus type name `unsigned`, a lost size and `unsigned = false`. The type, size and `unsigned` flag are now parsed regardless of the keyword's position
- **hectororm/schema**: `ForeignKey::getReferencedTable()` now returns `null` instead of raising a `Call to a member function on null` error when the schema or its container cannot be resolved: the nullsafe operator was applied only to the first link of the chain and not propagated to `getSchema()`/`getTable()`
- **hectororm/schema**: Report every column of a composite primary key as not nullable on SQLite: `PRAGMA table_info` exposes `pk` as the 1-based position in the primary key, and the nullability check compared it to `1`, so the 2nd, 3rd… columns of a composite primary key were wrongly marked nullable
- **hectororm/schema**: Scope MySQL foreign-key introspection to the constraint schema: the join between `key_column_usage` and `referential_constraints` matched on the constraint name only, which is unique per schema, so another database holding a same-named foreign key produced a cartesian product (duplicated columns and `UPDATE`/`DELETE` rules read from the wrong database). The join now also matches `constraint_schema`
- **hectororm/schema**: Report a zero numeric scale as `0` instead of `null` on MySQL: `NUMERIC_SCALE` is falsy for integers and `DECIMAL(x,0)`, and a truthy check turned it into `null`, so `getNumericScale()` lost the distinction between "no scale" and "scale 0" (e.g. dropping the `,0` when re-compiling a column definition)
- **hectororm/schema**: Column default values that are SQL expressions (e.g. `CURRENT_TIMESTAMP()`) were quoted as string literals, producing invalid DDL such as `DEFAULT 'CURRENT_TIMESTAMP()'`; wrap them in `Hector\Schema\Plan\Raw` to emit them verbatim
- **hectororm/schema**: Preserve numeric precision/scale (e.g. `DECIMAL(10,2)`) on SQLite table rebuilds: columns carried over unchanged were reconstructed using only the string length, dropping precision/scale (`DECIMAL(10,2)` became `decimal`)
- **hectororm/schema**: Preserve the `INTEGER PRIMARY KEY` and its `AUTOINCREMENT` on SQLite table rebuilds: the generator now introspects the rowid primary key from `PRAGMA table_info` (it never appears in `PRAGMA index_list`) and detects `AUTOINCREMENT` on quoted identifiers, and the compiler emits `INTEGER` (not the `int` synonym, which SQLite rejects) for autoincrement columns. Previously both were silently dropped, corrupting the table on `modifyColumn`/rebuild

### Security

- Bump minimum phpunit version to ^9.6.34
- **hectororm/connection**: Mask `user`/`password`/`pwd` parameters embedded in the DSN before logging connection entries
- **hectororm/connection**: Convert PDO connection failures into a `ConnectionException` without secrets, and mark the `username`/`password` constructor arguments with `#[\SensitiveParameter]` to keep them out of stack traces on PHP < 8.2
- **hectororm/migration**: `DbTracker` now quotes the tracking table name in all its DML queries (via `Query\Statement\Quoted`) instead of interpolating it verbatim, removing the SQL injection surface on a dynamically configured `tableName`
- **hectororm/orm**: `MagicEntity::jsonSerialize()` and `MagicEntity::__debugInfo()` no longer expose columns declared with `#[Hidden]`, preventing leakage of secrets (passwords, tokens) through `json_encode()` or dumps
- **hectororm/pagination**: `OffsetPaginationRequest::fromRequest()` now bounds `page` from above so a hostile `?page=PHP_INT_MAX` no longer overflows `getOffset()` into a float and throws an uncaught `TypeError` (HTTP 500)
- **hectororm/pagination**: `RangePaginationRequest::fromRequest()` / `fromHeader()` now normalize a reversed range (e.g. `range=20-10`) so `getLimit()` can no longer become negative and be injected as an invalid SQL `LIMIT`
- **hectororm/pagination**: `CursorPaginationRequest::fromRequest()` now treats a non-string `cursor` parameter (e.g. `?cursor[]=x`) as no cursor instead of passing an array to `fromCursor(?string)` and throwing an uncaught `TypeError` (HTTP 500)

## [1.3.0] - 2026-05-12

### Added

- **hectororm/migration**: New package — database migrations with attribute-based configuration, reversible migrations, event system, and migration tracking
- **hectororm/pagination**: New package — framework-agnostic pagination supporting offset, cursor, and range strategies with encoders, navigators, request handling, and URI building
- **hectororm/connection**: Added `DriverInfo::getIdentifierQuote()` method to expose the driver-specific identifier quoting character
- **hectororm/connection**: Added `DriverCapabilities::hasRenameColumn()` to detect support for `RENAME COLUMN` syntax (false on MySQL < 8.0)
- **hectororm/datatypes**: `RamseyUuidType`: throw `LogicException` with install hint when `ramsey/uuid` is not installed
- **hectororm/orm**: Driver-aware identifier quoting in `AbstractMapper`, `Builder`, `Conditions`, and all Relationship classes using `Statement\Quoted` and `Statement\Expression`
- **hectororm/orm**: `Builder::withPivotColumn()` now accepts `StatementInterface|string` (was `string` only)
- **hectororm/orm**: Method `Builder::paginate()` for built-in pagination support (offset, cursor, range)
- **hectororm/orm**: Parameter `optimized` on `Builder::paginate()` for 2-step primary key pagination (prevents JOIN row duplication)
- **hectororm/orm**: Method `Builder::getEntityClass()` to access the entity class name
- **hectororm/orm**: Namespace `Hector\Orm\Pagination` with `BuilderOffsetPaginator`, `BuilderCursorPaginator`, `BuilderRangePaginator`
- **hectororm/orm**: Method `Builder::chunkPaginate()` to iterate through paginated results in chunks (with `$optimized` support), with callback `function (Collection<T> $items, PaginationInterface $pagination)`. Items are wrapped in an ORM `Collection`, allowing direct `->load([...])` calls in the callback for eager-loading relations. Honors the builder's `limit()` as a global bound across pages, consistent with `Builder::chunk()`
- **hectororm/query**: `Statement\Expression` for composing heterogeneous SQL fragments (`StatementInterface|string`) with deferred driver-aware resolution
- **hectororm/query**: `Statement\Quoted` for driver-aware deferred identifier quoting (supports composite `schema.table.column` and `*` wildcard)
- **hectororm/query**: `Statement\Encapsulated` wrapper class for explicit sub-expression parenthesization
- **hectororm/query**: `CompoundStatementInterface` marker interface for statements (queries, grouped conditions) that should be auto-encapsulated as sub-expressions
- **hectororm/query**: Tuple format `[column, value]` in `Assignments::assignments()` and `Conditions::equals()` to allow `StatementInterface` column names (e.g. `Quoted`)
- **hectororm/query**: Driver-aware identifier quoting via `DriverInfo` parameter on `StatementInterface::getStatement()`
- **hectororm/query**: `Helper::quote()` and `Helper::trim()` now accept a `$quote` parameter for driver-specific quote character
- **hectororm/query**: `Helper::quote()` now escapes embedded quote characters by doubling them
- **hectororm/query**: Method `Component\Order::getOrder()` to get defined order
- **hectororm/query**: Method `QueryBuilder::paginate()` for built-in pagination support (offset, cursor, range)
- **hectororm/query**: Namespace `Pagination` with `QueryOffsetPaginator`, `QueryCursorPaginator`, `QueryRangePaginator`
- **hectororm/query**: Namespace `Sort` with `SortInterface`, `Sort`, `MultiSort` and `SortConfig` for type-safe, composable sorting
- **hectororm/query**: Method `QueryBuilder::applySort(SortInterface)` to apply a sort object to the query builder
- **hectororm/query**: Cursor position validation in `QueryCursorPaginator` (columns match, scalar values only)
- **hectororm/query**: Method `QueryBuilder::chunkPaginate()` to iterate through all pages, with callback `function (mixed $items, PaginationInterface $pagination)`. Honors the builder's `limit()` as a global bound across pages by adjusting the next request via `PaginationRequestInterface::withPerPage()`
- **hectororm/schema**: Schema Plan system for declarative schema migrations (tables, indexes, foreign keys, views)

### Changed

- **hectororm/orm**: **BREAKING:** `Orm` is no longer serializable; `__serialize()` and `__unserialize()` now throw `OrmException`
- **hectororm/orm**: `AbstractMapper::quotedTuples()` replaces `quoteArrayKeys()`/`quoteArrayValues()` — builds `[Quoted, value]` tuples for driver-aware column quoting
- **hectororm/orm**: Relationship join conditions use `Expression` arrays (numeric-keyed) instead of `array_combine` (string-keyed) for driver-aware quoting
- **hectororm/orm**: ORM `Conditions::add()` regex accepts both backtick and double-quote styles for relationship detection
- **hectororm/query**: **BREAKING:** Removed `bool $encapsulate` parameter from `StatementInterface::getStatement()` — callers needing parentheses should use `Statement\Encapsulated` wrapper instead
- **hectororm/query**: `Statement\Row` now accepts `StatementInterface|string` values (was `string` only)
- **hectororm/query**: `Statement\Row::getStatement()` now always returns parenthesized format `(val1, val2)`
- **hectororm/query**: `Component\AbstractComponent::getSubStatement()` and `getSubStatementValue()` auto-encapsulate `CompoundStatementInterface` instances

### Deprecated

- **hectororm/schema**: The `$quoted` parameter on `Schema::getName()`, `Table::getName()`, `Table::getSchemaName()`, `Table::getFullName()`, `Table::getColumnsName()`, `Column::getName()`, `Column::getFullName()`, `Index::getColumnsName()`, `ForeignKey::getColumnsName()`, and `ForeignKey::getReferencedColumnsName()` is deprecated; use `Hector\Query\Statement\Quoted` for driver-aware identifier quoting instead

### Removed

- **hectororm/query**: `Component\EncapsulateHelperTrait` — replaced by `Statement\Encapsulated` and `CompoundStatementInterface`

### Fixed

- **hectororm/collection**: `Collection::first()` and `Collection::last()` now correctly return `false` and `0` values instead of `null`
- **hectororm/collection**: `Collection::__construct()` now properly handles `Closure` arguments (invokes the closure to produce an iterable)
- **hectororm/collection**: `Collection::rand()` no longer crashes on empty collections
- **hectororm/collection**: `LazyCollection::unique()` no longer uses `md5((string)$item)` which failed on non-string items; now compares items directly like `array_unique()`
- **hectororm/connection**: Use `PDO::PARAM_NULL` for `null` values in `BindParam::findDataType()` instead of `PDO::PARAM_STR`
- **hectororm/datatypes**: Fix missing `throw` in `EnumType::fromSchema()` when expected type does not match configured enum class
- **hectororm/datatypes**: Fix inverted type check in `RamseyUuidType::fromSchema()` that rejected valid `UuidInterface` properties
- **hectororm/datatypes**: Fix `DefaultType::toSchema()` return type from `string` to `mixed` to match interface and actual behavior
- **hectororm/datatypes**: Fix `JsonType::equals()` comparing decoded entity data with JSON string, causing unnecessary UPDATE queries
- **hectororm/datatypes**: Fix typo in `TypeSet`: `longblog` renamed to `longblob`
- **hectororm/datatypes**: Fix `SetType::equals()` crashing with `TypeError` when entity data is an array
- **hectororm/orm**: Fix `Related::save()` crash when a related value is `null`
- **hectororm/query**: Escape LIKE wildcard characters (`%`, `_`, `\`) in `whereContains`, `whereStartsWith`, `whereEndsWith` and their Having equivalents
- **hectororm/schema**: Sanitize identifiers in SQLite schema generator to prevent SQL injection via PRAGMA statements
- **hectororm/schema**: PHPUnit deprecation warnings in tests (Generator passed as `$haystack`)
- **hectororm/schema**: Table charset detection on MariaDB 11.4.5+ by joining `information_schema.collation_character_set_applicability` on `FULL_COLLATION_NAME`

## [1.2.2] - 2026-02-05

### Fixed

- **hectororm/query**: Closure binding issue in `Conditions::getStatement()` by removing unnecessary reference in foreach loop

## [1.2.1] - 2026-01-13

### Fixed

- **hectororm/orm**: Use of the deprecated method ReflectionProperty::setAccessible() with PHP > 8.0

## [1.2.0] - 2026-01-13

### Added

- **hectororm/collection**: Method `CollectionInterface::join()` to join items with a glue string and optional final glue
- **hectororm/collection**: Method `CollectionInterface::groupBy()` to group items by a key or callback result

### Removed

- **hectororm/orm**: Remove unnecessary PhpDoc template

### Fixed

- **hectororm/datatypes**: Argument `$type` renamed to `$numericType` in `NumericType` constructor
- **hectororm/orm**: `Builder::chunk()` now respects pre-defined `limit` and `offset` constraints

## [1.1.0] - 2025-11-21

### Added

- Tests with MySQL 9.5 and MariaDB 12.1 on GitHub workflows
- **hectororm/orm**: Parameter `$cascade` to method `Entity::save()` (default to false) to persist related entities

### Changed

- **hectororm/collection**: Improve PHPDoc to enable IDE type inference for concrete entity classes
- **hectororm/collection**: Performed code cleanup and refactoring using Rector
- **hectororm/connection**: Performed code cleanup and refactoring using Rector
- **hectororm/datatypes**: Performed code cleanup and refactoring using Rector
- **hectororm/orm**: `*Many` relationships also accept an `array` instead of just `Collection`
- **hectororm/orm**: Improve PHPDoc to enable IDE type inference for concrete entity classes
- **hectororm/orm**: Performed code cleanup and refactoring using Rector
- **hectororm/query**: Perf: replace a loop with foreach to avoid repeated count()
- **hectororm/query**: Performed code cleanup and refactoring using Rector
- **hectororm/schema**: Performed code cleanup and refactoring using Rector

## [1.0.0] - 2025-07-02

### 🚀 First Monorepo Release

This is the first official release of HectorORM as a monorepo.

All core components are now developed, maintained, and versioned together in a single repository:

- `hectororm/collection`
- `hectororm/connection`
- `hectororm/data-types`
- `hectororm/orm`
- `hectororm/query`
- `hectororm/schema`

#### Migration Notice

Previous component versions and their individual changelogs are now unified.  
Future changes, bug fixes, and improvements will be tracked **here, in the main monorepo changelog**.

See the commit history for all legacy changes.
