<?php
/*
 * This file is part of Hector ORM.
 *
 * @license   https://opensource.org/licenses/MIT MIT License
 * @copyright 2021 Ronan GIRON
 * @author    Ronan GIRON <https://github.com/ElGigi>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code, to the root.
 */

declare(strict_types=1);

namespace Hector\Orm\Mapper;

use Hector\Orm\Attributes\RelationshipAttribute;
use Generator;
use Hector\Orm\Assert\EntityAssert;
use Hector\Orm\Attributes;
use Hector\Orm\Collection\Collection;
use Hector\Orm\Collection\LazyCollection;
use Hector\Orm\Entity\Entity;
use Hector\Orm\Entity\PivotData;
use Hector\Orm\Entity\ReflectionEntity;
use Hector\Orm\Exception\MapperException;
use Hector\Orm\Exception\OptimisticLockException;
use Hector\Orm\Exception\OrmException;
use Hector\Orm\Orm;
use Hector\Orm\Query\Builder;
use Hector\Orm\Query\Statement\BoundValue;
use Hector\Orm\Relationship\Relationships;
use Hector\Query\Statement\Increment;
use Hector\Query\Statement\Quoted;
use Hector\Orm\Storage\EntityStorage;
use ReflectionAttribute;

abstract class AbstractMapper implements Mapper
{
    use EntityAssert;

    private const INITIAL_VERSION = 1;
    private const EXPECTED_VERSION = 'expectedVersion';

    protected ReflectionEntity $reflection;
    protected ?Relationships $relationships = null;

    /**
     * Create mapper.
     *
     * @param string $entity
     * @param EntityStorage $storage
     *
     * @throws OrmException
     */
    public function __construct(
        string $entity,
        protected EntityStorage $storage
    ) {
        $this->reflection = ReflectionEntity::get($entity);
    }

    /**
     * PHP serialize method.
     *
     * @return array
     * @throws OrmException
     */
    public function __serialize(): array
    {
        throw new OrmException('Serialization of mapper is not allowed');
    }

    /**
     * @inheritDoc
     *
     * Attributes are constructed during discovery; relationships are constructed on registry lookup.
     */
    public function getRelationships(): Relationships
    {
        if (null !== $this->relationships) {
            return $this->relationships;
        }

        $relationships = new Relationships($this->reflection->class);

        $attributes =
            $this->reflection->getClass()
                ->getAttributes(
                    RelationshipAttribute::class,
                    ReflectionAttribute::IS_INSTANCEOF
                );

        foreach ($attributes as $attribute) {
            /** @var Attributes\RelationshipAttribute $attrRelationship */
            $attrRelationship = $attribute->newInstance();
            $relationships->addDeclaration($attrRelationship);
        }

        return $this->relationships = $relationships;
    }

    /**
     * Get primary value.
     *
     * @throws OrmException
     */
    public function getPrimaryValue(Entity $entity): ?array
    {
        $primaryIndex = $this->reflection->getPrimaryIndex();

        if (null === $primaryIndex) {
            return null;
        }

        $collected = $this->collectEntity($entity, $this->reflection->getPrimaryIndex()->getColumnsName());

        return $collected ?: null;
    }

    ///////////////
    /// VERSION ///
    ///////////////

    /**
     * Validate the version expected by the caller against the loaded version,
     * and condition the next write of the entity on it.
     *
     * @param Entity $entity
     * @param int $version
     *
     * @throws OptimisticLockException if the loaded version differs
     * @throws OrmException if the entity is not versioned or its loaded version is unavailable
     */
    public function expectVersion(Entity $entity, int $version): void
    {
        $this->assertEntityType($entity, $this->reflection->class);

        $column = $this->reflection->getVersionColumn() ??
            throw new MapperException(sprintf('Entity "%s" is not versioned', $this->reflection->class));

        if ($this->getLoadedVersion($entity, $column) !== $version) {
            throw new OptimisticLockException($entity, $version);
        }

        $this->reflection->getHectorData($entity)->set(self::EXPECTED_VERSION, $version);
    }

    /**
     * Get the version loaded from the database.
     *
     * @param Entity $entity
     * @param string $column
     *
     * @return int
     * @throws MapperException if the version was not loaded (new entity, partial hydration or NULL value)
     */
    private function getLoadedVersion(Entity $entity, string $column): int
    {
        $original = $this->reflection->getHectorData($entity)->get('original');

        if (null === $original || null === ($original[$column] ?? null)) {
            throw new MapperException(
                sprintf(
                    'Version column "%s" of "%s" entity is not loaded, optimistic locking cannot be enforced',
                    $column,
                    $this->reflection->class
                )
            );
        }

        return (int)$original[$column];
    }

    /**
     * Get the version the next write is conditioned on: the expected version if any, else the loaded one.
     *
     * @param Entity $entity
     * @param string $column
     *
     * @return int
     * @throws OrmException
     */
    private function getWriteVersion(Entity $entity, string $column): int
    {
        $loadedVersion = $this->getLoadedVersion($entity, $column);

        return $this->reflection->getHectorData($entity)->get(self::EXPECTED_VERSION) ?? $loadedVersion;
    }

    /**
     * Assert that the version column was not assigned outside the ORM.
     *
     * @param Entity $entity
     * @param string $column
     *
     * @throws OrmException
     */
    private function assertVersionUnchanged(Entity $entity, string $column): void
    {
        if ([] === $this->getEntityAlteration($entity, [$column])) {
            return;
        }

        throw new MapperException(
            sprintf(
                'Version column "%s" of "%s" entity is managed by the ORM and cannot be modified',
                $column,
                $this->reflection->class
            )
        );
    }

    /////////////
    /// FETCH ///
    /////////////

    /**
     * @inheritDoc
     */
    public function fetchOneWithBuilder(Builder $builder): ?Entity
    {
        $data = $builder->fetchOne();

        if (null === $data) {
            return null;
        }

        $entity = new $this->reflection->class();
        $this->hydrateEntity($entity, $data);
        $this->updateOriginalData($entity, $data, true);
        $this->updatePivotData($entity, $data);
        $this->storage->attach($entity);

        // With
        $entity->load($builder->with);

        return $entity;
    }

    /**
     * @inheritDoc
     */
    public function fetchAllWithBuilder(Builder $builder): Collection
    {
        // Collection
        $collection = new Collection($this->yieldWithBuilder($builder));

        // With
        $collection->load($builder->with);

        return $collection;
    }

    /**
     * @inheritDoc
     */
    public function yieldWithBuilder(Builder $builder): LazyCollection
    {
        $generator = function (Builder $builder): Generator {
            foreach ($builder->fetchAll() as $data) {
                $entity = new $this->reflection->class();
                $this->hydrateEntity($entity, $data);
                $this->updateOriginalData($entity, $data, true);
                $this->updatePivotData($entity, $data);
                $this->storage->attach($entity);

                yield $entity;
            }
        };

        return new LazyCollection($generator($builder));
    }

    ////////////////////////////////
    /// INSERT / UPDATE / DELETE ///
    ////////////////////////////////

    /**
     * @inheritDoc
     */
    public function insertEntity(Entity $entity): int
    {
        $versionColumn = $this->reflection->getVersionColumn();

        if (null !== $versionColumn && null !== $this->collectEntity($entity, [$versionColumn])[$versionColumn]) {
            throw new MapperException(
                sprintf(
                    'Version column "%s" of "%s" entity is initialized by the ORM and must not be set',
                    $versionColumn,
                    $this->reflection->class
                )
            );
        }

        $entity->getRelated()->linkForeign();

        // Collect data from entity and filter generated columns and NULL data
        $collected = $this->collectEntity($entity);
        $collected = array_filter(
            $collected,
            function ($value, $key) {
                $table = $this->reflection->getTable();

                if (!$table->hasColumn($key)) {
                    return false;
                }

                $column = $table->getColumn($key);

                if ($column->isGenerated()) {
                    return false;
                }

                if (null === $value) {
                    // Remove null value on auto increment column
                    if ($column->isAutoIncrement()) {
                        return false;
                    }

                    // Remove null value on column with default value
                    if (null !== $column->getDefault()) {
                        return false;
                    }
                }

                return true;
            },
            ARRAY_FILTER_USE_BOTH
        );

        // The entity is only updated once the row is written, by the refresh below
        if (null !== $versionColumn) {
            $collected[$versionColumn] = self::INITIAL_VERSION;
        }

        $nbAffected = $entity::query()->insert($this->quotedTuples($collected));

        if ($nbAffected === 1) {
            if (null !== ($autoIncrementColumn = $this->reflection->getTable()->getAutoIncrementColumn())) {
                $this->hydrateEntity(
                    $entity,
                    [
                        $autoIncrementColumn->getName() =>
                            (int)Orm::get()->getConnection($this->reflection->connection)->getLastInsertId()
                    ]
                );
            }
        }

        $entity->getRelated()->linkNative();

        $this->refreshEntity($entity);

        return $nbAffected;
    }

    /**
     * @inheritDoc
     */
    public function updateEntity(Entity $entity): int
    {
        $versionColumn = $this->reflection->getVersionColumn();

        if (null !== $versionColumn) {
            $writeVersion = $this->getWriteVersion($entity, $versionColumn);
            $this->assertVersionUnchanged($entity, $versionColumn);
        }

        $entity->getRelated()->linkForeign();

        $values = $this->collectEntity($entity, $this->getEntityAlteration($entity));
        $noPrimary = false;
        if (null === ($primaryValue = $this->getPrimaryValue($entity))) {
            $primaryValue = $this->reflection->getHectorData($entity)->get('original');
            $noPrimary = true;
        }

        // The primary key of a loaded entity must not be mutated: the UPDATE would
        // target the new (non-existent) key and the change would be silently lost.
        if (false === $noPrimary) {
            $original = $this->reflection->getHectorData($entity)->get('original');

            if (null !== $original) {
                $originalPrimary = array_intersect_key($original, $primaryValue);

                if ($primaryValue != $originalPrimary) {
                    throw new MapperException(
                        sprintf(
                            'The primary key of a loaded "%s" entity cannot be modified',
                            $this->reflection->class
                        )
                    );
                }
            }
        }

        // Generated columns are readable but must never appear in the SET clause.
        $values = array_filter(
            $values,
            fn(string $column): bool => false === $this->reflection->getTable()->getColumn($column)->isGenerated(),
            ARRAY_FILTER_USE_KEY,
        );

        // Separate values of primary value
        if (false === $noPrimary) {
            $values = array_diff_key($values, array_fill_keys(array_keys($primaryValue), null));
        }

        if (count($values) > 0) {
            $conditions = $primaryValue;

            // Atomically compare and increment the version
            if (null !== $versionColumn) {
                $values[$versionColumn] = new Increment();
                $conditions[$versionColumn] = $writeVersion;
            }

            $nbAffected =
                $entity::query()
                    ->whereEquals($this->quotedTuples($conditions))
                    ->update($this->quotedTuples($values));

            if (0 === $nbAffected && null !== $versionColumn) {
                throw new OptimisticLockException($entity, $writeVersion);
            }
        }

        $entity->getRelated()->linkNative();

        if (null === $versionColumn) {
            $this->refreshEntity($entity);

            return $nbAffected ?? 0;
        }

        // Nothing written: the row must still exist with the expected version
        $data = $this->fetchEntityRow($entity);

        if (null === $data && 0 === count($values)) {
            throw new OptimisticLockException($entity, $writeVersion);
        }

        $this->refreshEntityWithRow(
            $entity,
            $data ?? throw new MapperException('Unable to refresh a non-existing entity'),
        );

        if (0 === count($values) && $writeVersion !== $this->getLoadedVersion($entity, $versionColumn)) {
            throw new OptimisticLockException($entity, $writeVersion);
        }

        $this->reflection->getHectorData($entity)->set(self::EXPECTED_VERSION, null);

        return $nbAffected ?? 0;
    }

    /**
     * @inheritDoc
     */
    public function deleteEntity(Entity $entity): int
    {
        $values = $this->reflection->getHectorData($entity)->get('original') ?? $this->collectEntity($entity);
        $conditions = $this->extractPrimaryValue($values) ?: $values;

        if (empty($conditions)) {
            throw new MapperException('Unable to delete entity');
        }

        if (null !== ($versionColumn = $this->reflection->getVersionColumn())) {
            $writeVersion = $this->getWriteVersion($entity, $versionColumn);
            $conditions[$versionColumn] = $writeVersion;
        }

        $affected = $entity::query()->whereEquals($this->quotedTuples($conditions))->delete();

        if (0 === $affected && null !== $versionColumn) {
            throw new OptimisticLockException($entity, $writeVersion);
        }

        if ($affected !== 0) {
            $this->updateOriginalData($entity, [], true);
            $this->reflection->getHectorData($entity)->unsetPivot();
            $this->reflection->getHectorData($entity)->set(self::EXPECTED_VERSION, null);
        }

        return $affected;
    }

    /**
     * @inheritDoc
     */
    public function refreshEntity(Entity $entity): void
    {
        $data = $this->fetchEntityRow($entity);

        if (null === $data) {
            throw new MapperException('Unable to refresh a non-existing entity');
        }

        $this->refreshEntityWithRow($entity, $data);
    }

    /**
     * Fetch the current row of an entity by its primary value.
     *
     * @param Entity $entity
     *
     * @return array|null Null if the row does not exist
     * @throws OrmException
     */
    private function fetchEntityRow(Entity $entity): ?array
    {
        $values = $this->reflection->getHectorData($entity)->get('original') ?? $this->collectEntity($entity);
        $conditions = $this->extractPrimaryValue($values);

        // Without a primary value the entity cannot be uniquely identified: refusing here
        // avoids falling back to a condition built from all columns (or an empty, unconditioned
        // SELECT), which would hydrate an arbitrary row.
        if ([] === $conditions) {
            throw new MapperException('Unable to refresh an entity without a primary value');
        }

        return $entity::query()->whereEquals($this->quotedTuples($conditions))->fetchOne();
    }

    /**
     * Hydrate an entity with its fetched row and track it as original data.
     *
     * @param Entity $entity
     * @param array $data
     *
     * @throws OrmException
     */
    private function refreshEntityWithRow(Entity $entity, array $data): void
    {
        $this->hydrateEntity($entity, $data);
        $this->updateOriginalData($entity, $data, true);
        $this->updatePivotData($entity, $data);
        $this->storage->attach($entity);
    }

    /**
     * @inheritDoc
     */
    public function getEntityAlteration(Entity $entity, ?array $columns = null): array
    {
        $columns ??= $this->reflection->getTable()->getColumnsName();
        $originalData = $this->reflection->getHectorData($entity)->get('original');
        $currentData = $this->collectEntity($entity, $columns);

        if (null === $originalData) {
            return $columns;
        }

        $diff = [];
        foreach ($columns as $column) {
            // Column absent from the original data (e.g. partial fetch): it cannot be
            // proven unchanged, so report it as altered.
            if (!array_key_exists($column, $originalData)) {
                $diff[] = $column;
                continue;
            }

            // getType() always returns a TypeInterface (a mapped type, a StringType
            // fallback, or it throws), so equals() always returns a strict bool.
            if (false === $this->reflection->getType($column)->equals($currentData[$column], $originalData[$column])) {
                $diff[] = $column;
            }
        }

        return $diff;
    }

    ///////////////
    /// HELPERS ///
    ///////////////

    /**
     * Update original data.
     *
     * @param Entity $entity
     * @param array $data
     * @param bool $erase
     */
    protected function updateOriginalData(Entity $entity, array $data, bool $erase = false): void
    {
        // Erase old data
        if (!$erase) {
            $data = array_replace($this->reflection->getHectorData($entity)->get('original', []), $data);
        }

        $this->reflection->getHectorData($entity)->set('original', $data);
    }

    /**
     * Update pivot data.
     *
     * @param Entity $entity
     * @param array $data
     */
    protected function updatePivotData(Entity $entity, array $data): void
    {
        $pivotKeys = PivotData::extractPrefixedData($data, PivotData::PIVOT_KEY_PREFIX);
        $pivotData = PivotData::extractPrefixedData($data, PivotData::PIVOT_DATA_PREFIX);

        // No pivot keys
        if (0 === count($pivotKeys)) {
            return;
        }

        $hectorData = $this->reflection->getHectorData($entity);
        $pivot = $hectorData->getPivot();

        // Not yet a pivot
        if (null === $pivot) {
            $hectorData->setPivot($pivot = new PivotData($pivotKeys));
        }

        $pivot->setData($pivotData);
    }

    /**
     * Extract primary value of entity values.
     *
     * @param array $values
     *
     * @return array
     * @throws OrmException
     */
    private function extractPrimaryValue(array $values): array
    {
        $values = array_filter($values, fn($value): bool => null !== $value);
        $primaryColumns = $this->reflection->getPrimaryIndex()?->getColumnsName();

        if (null === $primaryColumns) {
            return [];
        }

        $primary = array_intersect_key($values, array_flip($primaryColumns));

        if (count($primary) !== count($primaryColumns)) {
            $missing = array_diff_key(array_flip($primaryColumns), $primary);

            throw new MapperException(
                sprintf(
                    'Primary value of entity is not valid, missing column "%s"',
                    implode(', ', array_keys($missing))
                )
            );
        }

        return $primary;
    }

    /**
     * Apply column quoting and binding types only when building SQL, after change detection.
     *
     * @param array $values Associative array of column name => value
     *
     * @return array<array{Quoted, mixed}>
     * @throws OrmException
     */
    protected function quotedTuples(array $values): array
    {
        $tuples = [];
        foreach ($values as $column => $value) {
            $column = (string)$column;
            $bindingType = is_scalar($value) ? $this->reflection->getType($column)->getBindingType() : null;
            if (null !== $bindingType) {
                $value = new BoundValue($value, $bindingType);
            }

            $tuples[] = [new Quoted($column), $value];
        }

        return $tuples;
    }
}
