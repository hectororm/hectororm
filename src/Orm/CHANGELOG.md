# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- BLOB binding of binary UUIDs: a column mapped with `#[Type(..., storage: 'binary', bindAsBlob: true)]` is bound with `PDO::PARAM_LOB` in every query the ORM builds from the mapped column (inserts, updates, deletes, refreshes, `find()`/`findAll()`, relationship keys, pivot keys and polymorphic discriminators, cursor pagination), so SQLite stores it as a BLOB and enforces uniqueness against existing BLOBs. With `bindAsBlob: false`, or without the argument, values are bound as before. Existing SQLite TEXT values must be converted before passing `true`, see the README (#248)
- These queries apply the binding type of any mapped type implementing `MappedBindingTypeInterface`; the other types are bound as before (#248)

### Changed

- `yield()` and the default lazy `chunk()` now read rows from the connection as the iteration advances instead of collecting the whole result in a PHP array first, so the loop body or the callback runs while the result is active on the connection. With unbuffered MySQL queries (`PDO::MYSQL_ATTR_USE_BUFFERED_QUERY` set to `false`), a callback querying that connection (e.g. `Collection::load()`) now throws a `PDOException` (error 2014): use `chunk(..., lazy: false)` or `chunkPaginate()`. On SQLite, rows written through that connection during the iteration may now be returned by it: collect the identifiers before writing when the input set must not change (#244)

### Deprecated

- Mapping a column with `#[Type]` to a type returning a binding type from `getBindingType()` without implementing `MappedBindingTypeInterface` triggers an `E_USER_DEPRECATED`: the binding type is currently ignored, and will be applied in 2.0 (#248)

### Fixed

- Infer implicit OneToMany and ManyToOne columns from foreign keys to the primary index, including SQLite shorthand references and mixed-case identifiers. Prefer a same-name mapping and require explicit columns if ambiguity remains or a SQLite shorthand reference conflicts with the entity primary key (#243)
- Preserve unmapped columns when saving a partially mapped entity with GenericMapper (#239)
- OrmFactory now uses the SQLite schema generator for SQLite connections and reports unsupported drivers explicitly (#231)
- Preserve the first letter of the default table name for entities in the global namespace (#242)

## [1.7.0] - 2026-12-13

### Added

- Opt-in optimistic locking with an integer version column declared with the `Version` attribute: updates increment the version atomically. Stale saves and deletions throw an `OptimisticLockException` even on repeated attempts (#191)
- `Entity::expectVersion()` to validate a version submitted by a previous request; the next write stays conditioned on it, even after a refresh (#191)
- `MorphMany` and `MorphOne` attributes, and `Relationships::morphMany()` / `morphOne()`, to declare the parent side of a polymorphic relationship with an explicit `discriminator` mapping columns to string or integer values (e.g. `['commentable_type' => 'article']`): it filters reads and joins even with `orWhere()` relationship filters, and is written on children together with the parent key (#196)
- `Relationship::getDiscriminator()` to expose the fixed target column values of a polymorphic relationship (#196)
- `MorphTo` attribute and `Relationships::morphTo()` to declare the child side of a polymorphic relationship: repeated under the same `name`, it resolves to the target named by the row's discriminator; under its own `name`, it resolves to that target or `null`. Saving an assignment writes the key and discriminator and invalidates cached relationships sharing those columns (#197)
- Conditions through a `MorphTo` relationship with a single target (e.g. `where('article.title', ...)`) join on the discriminator; a relationship with several targets cannot be joined (#197)
- `MorphToMany` attribute and `Relationships::morphToMany()` to declare a many-to-many relationship through a pivot table shared with other entities: an explicit `discriminator` mapping pivot columns to string or integer values (e.g. `['taggable_type' => 'article']`) filters reads and joins and is part of every pivot write. Additional pivot data must use exact schema column names and cannot override the foreign keys or discriminator (#200)
- `ManyToMany::getPivotDiscriminator()` to expose the fixed pivot column values of a polymorphic many-to-many relationship (#200)
- `datetime_format` and `timezone` option keys on `OrmFactory::connection()` (and so `OrmFactory::orm()`), forwarded to the connection to convert the date/time values bound to statements. `timezone` accepts a timezone name or a `DateTimeZone`; an invalid name throws an `OrmException` (#203)
- The date/time columns of an entity are read and written in the storage timezone of its connection, like the values bound to statements: `ReflectionEntity::getType()` gives it to the types implementing `StorageTimezoneAwareInterface`, whether they come from the `TypeSet` or from a `#[Type]` attribute. The timezone of a `DateTimeType` is then the timezone of the returned objects (`null`: the PHP default timezone). Each entity follows its own connection; `DATE` columns are not converted, and the entities of a connection without timezone are unchanged (#206)
- Entity queries honor `forUpdate()`: `Builder::get()`, `find()`, `findAll()`, `all()`, `yield()` and `chunk()` load locked entities in a single query (e.g. `User::query()->forUpdate()->find(1)`); relations loaded with `with()` and pagination queries are not locked (#217)
- Entity queries honor `forShare()` the same way (e.g. `User::query()->forShare()->find(1)`) (#219)

### Changed

- `Collection::load()` loads entities of different classes through their own mapper, so nested relations can be loaded on the mixed result of a `MorphTo` relationship; a relation missing on some of the classes is skipped for them (#197)

### Fixed

- Restrict additional pivot data to non-key column names to protect many-to-many keys on insert and update (#204)
- `ReflectionEntity::getMapper()` kept the mapper of the first ORM created in the process: after the ORM was created again (e.g. between tests), loaded entities were tracked by the previous ORM and `save()` tried to insert them. It now returns the mapper of the current ORM (#225)
- `ReflectionEntity` kept the table, the version column check and the date/time storage types resolved with the first ORM created in the process: an ORM created again with another schema still used the previous one. They are now resolved again for the current ORM (#227)
- `ReflectionEntity::getType()` stored the `StringType` fallback of a column whose type was not declared in the `TypeSet` among the declared types of the entity: a type added later, or declared by an ORM created again, was ignored, and the fallback was serialized with the reflection. The fallback is no longer stored (#229)

## [1.6.0] - 2026-10-18

### Added

- `Orm::transaction(callable $work)` to run a unit of work in a transaction on every connection; the in-memory state of entities is not restored on failure (#184)
- `$attempts` parameter on `Orm::transaction()` to retry the whole transaction on transient concurrency failures (#184)

### Changed

- `Orm::persist()` called inside an active transaction now uses a savepoint: on failure, only its own writes are rolled back instead of the whole caller transaction (#184)
- Relationship lifecycle transactions delegate database handling to `Connection::transaction()`; a failing rollback no longer replaces the original exception (#184)

## [1.5.1] - 2026-10-16

### Fixed

- Avoid PHP 8.6 deprecations by using non-nullable array return types for entity debug information.
- Avoid PHP 8.5 `SplObjectStorage` deprecations when traversing materialized relationship graphs for lifecycle operations.

## [1.5.0] - 2026-10-15

### Added

- `InverseOf` and programmatic `inverseOf()` declarations for structural inversion of an explicitly named relationship (#145)
- Independent query clauses and non-destructive parent-side defaults for `InverseOf`; lifecycle options are validated on the resulting relation (#145)
- `HasOneChild` and programmatic `hasOneChild()` / `oneToOne()` declarations for scalar child relations, with shared lifecycle policies and non-destructive `orphanRemoval: false` default (#135)
- Optional `isParent` on `OneToOne`: infer unambiguous FK direction/mappings, propagate parent keys after insertion, and invert resolved direction in `reverse()` while preserving the unresolved historical fallback until v2 (#135)
- Scalar assignment tracking for loaded and unloaded child replacement, atomic removal and retry after rollback; filtered-out children are never implicitly deleted (#135)
- Internal `LifecycleSnapshotInterface` shared by `Related`, ORM collections and `EntityData`; transaction snapshots retain pending scalar assignments independently of the existing PHP serialization format (#135)
- Added support for an `options` key in the `OrmFactory::connection()` configuration array, forwarded as the driver-specific PDO connection options to the created `Connection`
- Explicit `orphanRemoval` policy for `HasMany`, `Relationships::hasMany()` and `OneToMany`: detach nullable child links or delete removed children; omitted policy preserves historical deletion until v2 (#146)
- Shared child lifecycle operations and single-connection transactions with savepoint isolation and rollback restoration of mapped entity state, relation caches and collection removal tracking (#146)
- `Orm::lifecycle()` exposes a dedicated `Lifecycle` service for lifecycle transactions, child removal policies and internal change tracking (#146)
- Opt-in whole-collection replacement tracking limited to materialized members; query hydration and unseen rows never imply orphan removal (#146)

### Fixed

- Avoid preloading an opposite relationship from a collection when its cardinality, mapping or query clauses require its own lookup (#145)
- Exclude generated columns from entity INSERT and UPDATE statements while preserving hydration and refresh, including saves that only change generated values. `MagicEntity` rejects assignments to generated columns as read-only (#168)
- Discover relationship attributes before resolving individual relationships, so named inversions no longer depend on declaration order (#153)
- Report the dependency path when relationship inversions form a cycle without a concrete definition (#153)
- Keep failed relationship attribute initialization retryable and expose cached relations only after their options and clauses are applied (#153)
- Preserve target-mismatch and ambiguity diagnostics across unresolved declarations, and skip unrelated in-progress relationships in column-filtered lookups (#153)
- One-to-one bidirectional saves can start at either entity without reinserting an active parent or child; child key propagation is shared with collection relations through `Lifecycle::linkChild()` (#135)
- Keep cascading saves and nested `persist()` batches inside the active lifecycle transaction, restore queued entity state on rollback, and cancel removed transient children before queued writes regardless of scheduling order
- Reject lifecycle writes when an event listener restores a detached link or redirects an attached child to a different parent
- Track explicit collection offset replacement and cancel removals when an entity is reattached before saving; transient removed children no longer cause invalid deletes
- Release removed child links before persisting replacements, preserving unique constraints and restoring pending edits when persistence fails

### Changed

- Attribute-based relationship construction and dependency validation now happen on lookup; `getRelationships()` discovers declarations, while `exists()` and `count()` inspect them without constructing relationships. Programmatic declarations remain immediate (#153)
- Require internal `hectororm/*` packages with `self.version`, so each release depends on the exact same release of its sibling packages; prevents installing the ORM with `hectororm/connection` versions lacking the `options` constructor parameter used by `OrmFactory::connection()` (#170, #172)

### Deprecated

- `BelongsTo` resolving to collections or parent-side `OneToOne` relations: use `InverseOf` with an explicit `foreignName`; existing behavior is preserved before v2 and warnings are emitted once per relation registry/name (#145)
- The implicit `OneToMany` deletion policy: declare `orphanRemoval: true` to preserve it across v2, whose target default is non-destructive detachment

## [1.4.1] - 2026-07-31

_No changes in this release._

## [1.4.0] - 2026-06-30

### Changed

- `Entity\ReflectionEntity::getTable()` now caches the resolved `Table` (the `??=` assignment that was intended but missing), avoiding a repeated schema-container lookup on every query build, hydration, persist and relationship resolution. No behaviour change
- `Query\Component\Conditions` relationship detection now relies on the shared `Helper::isColumnReference()` and `Helper::explodePath()` helpers instead of a local regex and `explode('.')`, keeping the same behaviour for relation conditions (e.g. `where('relation.column', ...)`)

### Removed

- Removed unused `AbstractMapper::getPrimaryHash()` and `AbstractMapper::getDataHash()` (dead code, not part of the `Mapper` interface and never called); `getPrimaryHash()` additionally crashed on entities without a primary key
- Removed the unreachable loose `!=` fallback in `AbstractMapper::getEntityAlteration()`: `ReflectionEntity::getType()` always returns a `TypeInterface` (a mapped type, a `StringType` fallback, or it throws) and every `TypeInterface::equals()` returns a strict `bool`, so the column comparison now relies solely on the type's `equals()`

### Fixed

- Fix `OrmFactory::orm()` fataling with `Call to a member function set() on null` when called without a cache (the default): the cache write is now nullsafe (`$cache?->set(...)`), matching the already-nullsafe `$cache?->get(...)`, so the factory is usable without a PSR-16 cache
- Fix `#[Type]` precedence in `ReflectionEntity`: a `#[Type('col', ...)]` declared in a subclass was overwritten by the same column declared in a parent class (the hierarchy walk unconditionally reassigned the column key). The child now wins (first-write-wins), consistent with how `#[Mapper]` and `#[Table]` resolution already stop at the first match
- Fix `Entity::load()` fataling with `Call to a member function load() on null` when a nested relation is requested on a `ManyToOne`/`HasOne` that resolves to `null` (e.g. `$film->load(['original_language' => ['films']])` when `original_language_id` is `NULL`): the nested load is now nullsafe and is skipped when the relation is null
- Fix silently losing a modified primary key on `update`: changing a primary-key value on a loaded entity and saving it used to build the `UPDATE` `WHERE` clause from the new (non-existent) key while stripping the key from the `SET` clause, so no row was updated and the entity was silently reverted to its original key on refresh. `AbstractMapper::updateEntity()` now throws a `MapperException` when the primary key of a loaded entity has been mutated
- `Relationship\ManyToOne::valid()` now accepts a subclass of the target entity (`instanceof`) instead of requiring the exact class, so a related entity that extends the target is no longer rejected
- `Mapper\AbstractMapper::refreshEntity()` no longer falls back to a condition built from all the entity's columns (or an unconditioned `SELECT`) when no primary value is available: it now throws a clear `MapperException` instead of risking hydrating an arbitrary row. The not-found message typo ("unexciting") is fixed to "non-existing"
- Fix `OneToMany::linkNative()` not clearing detached entities: after deleting the detached children it now calls `$foreign->clearDetached()` (as `ManyToMany::linkNative()` already does). Previously a second save of the parent re-iterated the already-deleted children and threw `OrmException('Entity does not exists in storage')`
- Fix `Entity::isEqualTo()` and `OneToMany::linkNative()` dropping falsy primary-/foreign-key values (`0`, `'0'`): `array_filter()` is now called with a `null`-only callback so an entity (or relation) whose key is `0` is no longer treated as having no key. `isEqualTo()` now filters both compared primary-key arrays identically (previously only the left side was filtered, breaking comparison of composite keys containing a falsy value). This also fixes `Collection::contains()` for such entities
- Fix `ManyToMany::linkNative()` doubling the in-memory related collection on every `save()`: when the relation was already loaded, `Related::get()` returned the very same collection instance that was passed in as `$foreign`, so appending it onto itself duplicated its content (and triggered a redundant pivot `EXISTS`/`UPDATE` per duplicate). The append loop is now skipped when the two are the same instance, and otherwise only adds entities not already contained
- Fix `ManyToMany::linkNative()` losing pivot foreign keys and never persisting pivot data: pivot keys (foreign keys, from `getPivotData()`) and additional pivot data (`getPivot()->getData()`) are now handled separately. Previously, when the foreign entity carried a `PivotData`, the resolved foreign keys were overwritten by the (possibly empty) extra data — causing an unjustified `RelationException` when re-attaching an already-loaded entity (empty `getData()`), an `INSERT` without the foreign-key columns when the extra data was non-empty, and an `UPDATE` that rewrote the keys to themselves and never persisted pivot-data changes. The `INSERT` now merges keys and extra data, and the `UPDATE` writes only the additional data (skipped when there is none)
- Fix `RegularRelationship::getBuilder()` and `ManyToMany::getBuilder()` emitting an invalid `IN (  )` clause when the source key-set is empty (e.g. an entity whose foreign key is `NULL`, such as `film.original_language_id`): both now check the resolved key values and return an unfiltered builder when there are none, instead of guarding only on the entity count. `RegularRelationship::get()` now also computes its emptiness guard on the filtered entities (consistent with the builder it then calls)
- Fix loose `==`/`!=` key-tuple comparison during eager-loading association (`ManyToOne`, `OneToOne`, `OneToMany`, `ManyToMany`): a new normalized per-key comparison keeps the int/string tolerance (e.g. `5` and `"5"`) but no longer coerces numeric-looking strings (`"01"` vs `"1"`, `"1e2"` vs `"100"`) nor conflates `null` with `0`, preventing wrong associations on string-typed numeric keys
- Fix `Orm::persist()` failing on any pending entity: `EntityStorage::getIterator()` wrapped the underlying `WeakMap` in an `IteratorIterator`, which yields the statuses (map values) instead of the entities, so `persist()` passed integers to `persistEntity()` and always threw `OrmException('Error while persisting entities')`. Iteration now yields the `Entity` instances.
- Fix `Orm::persist()` calling `beginTransaction()`/`commit()`/`rollBack()` on `ConnectionSet`, which did not implement them (fatal `Error`); the transaction now spans every connection of the set
- Fix `SQLSTATE[HY000] 3065` in optimized pagination (`Builder::paginate(..., optimized: true)`) when ordering by a non-primary-key column: ORDER BY column references are now added to the `SELECT DISTINCT` id subquery (SQL-standard, portable across MySQL/MariaDB/PostgreSQL/SQLite). SQL expressions such as `RAND()` are intentionally not mirrored, to preserve de-duplication.
- Fix inflated total in optimized pagination (`Builder::paginate(..., optimized: true, withTotal: true)`) when the query has a duplicating JOIN: the total now counts distinct primary keys (via the same `SELECT DISTINCT` subquery used to fetch items) instead of the JOIN-inflated row count
- Fix `Undefined array key` warning in `AbstractMapper::getEntityAlteration()` when the entity's stored original data does not contain all checked columns (e.g. after a partial-column fetch): missing columns are now reported as altered instead of emitting a warning
- Fix `Builder::findOrFail()` not throwing `NotFoundException` when called with several primary keys that all match nothing: `find()` returns an empty `Collection` in that case, and `empty()` is always false on an object, so the emptiness is now checked explicitly
- Fix `MagicEntity` magic accessors blocking `#[Hidden]` columns: `__isset()` no longer hides them, so reading, writing and `isset()` work again (hidden becomes an output filter only, aligned with Eloquent/Doctrine)

### Security

- `MagicEntity::jsonSerialize()` and `MagicEntity::__debugInfo()` no longer expose columns declared with `#[Hidden]`, preventing leakage of secrets (passwords, tokens) through `json_encode()` or dumps

## [1.3.0] - 2026-05-12

### Added

- Driver-aware identifier quoting in `AbstractMapper`, `Builder`, `Conditions`, and all Relationship classes using `Statement\Quoted` and `Statement\Expression`
- `Builder::withPivotColumn()` now accepts `StatementInterface|string` (was `string` only)
- Method `Builder::paginate()` for built-in pagination support (offset, cursor, range)
- Parameter `optimized` on `Builder::paginate()` for 2-step primary key pagination (prevents JOIN row duplication)
- Method `Builder::getEntityClass()` to access the entity class name
- Namespace `Hector\Orm\Pagination` with `BuilderOffsetPaginator`, `BuilderCursorPaginator`, `BuilderRangePaginator`
- Method `Builder::chunkPaginate()` to iterate through paginated results in chunks (with `$optimized` support), with callback `function (Collection<T> $items, PaginationInterface $pagination)`. Items are wrapped in an ORM `Collection`, allowing direct `->load([...])` calls in the callback for eager-loading relations. Honors the builder's `limit()` as a global bound across pages, consistent with `Builder::chunk()`

### Changed

- **BREAKING:** `Orm` is no longer serializable; `__serialize()` and `__unserialize()` now throw `OrmException`
- `AbstractMapper::quotedTuples()` replaces `quoteArrayKeys()`/`quoteArrayValues()` — builds `[Quoted, value]` tuples for driver-aware column quoting
- Relationship join conditions use `Expression` arrays (numeric-keyed) instead of `array_combine` (string-keyed) for driver-aware quoting
- ORM `Conditions::add()` regex accepts both backtick and double-quote styles for relationship detection

### Fixed

- Fix `Related::save()` crash when a related value is `null`

## [1.2.2] - 2026-02-05

_No changes in this release._

## [1.2.1] - 2026-01-13

### Fixed

- Use of the deprecated method ReflectionProperty::setAccessible() with PHP > 8.0

## [1.2.0] - 2026-01-13

### Removed

- Remove unnecessary PhpDoc template

### Fixed

- `Builder::chunk()` now respects pre-defined `limit` and `offset` constraints

## [1.1.0] - 2025-11-21

### Added

- Parameter `$cascade` to method `Entity::save()` (default to false) to persist related entities

### Changed

- `*Many` relationships also accept an `array` instead of just `Collection`
- Improve PHPDoc to enable IDE type inference for concrete entity classes
- Performed code cleanup and refactoring using Rector

## [1.0.0] - 2025-07-02

Initial release.
