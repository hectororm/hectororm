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

namespace Hector\Orm\Relationship;

use Hector\Orm\Collection\Collection;
use Hector\Orm\Entity\Entity;
use Hector\Orm\Entity\PivotData;
use Hector\Orm\Entity\ReflectionEntity;
use Hector\Orm\Entity\Related;
use Hector\Orm\Exception\OrmException;
use Hector\Orm\Exception\RelationException;
use Hector\Orm\Orm;
use Hector\Orm\Query\Builder;
use Hector\Query\Component\Conditions;
use Hector\Query\Helper;
use Hector\Query\QueryBuilder;
use Hector\Query\Statement\Expression;
use Hector\Query\Statement\Quoted;
use Hector\Query\Statement\Row;
use Hector\Schema\Exception\SchemaException;
use Hector\Schema\Table;

class ManyToMany extends Relationship
{
    use ValidToManyTrait;

    protected string $pivotTable;
    protected array $pivotTargetColumns;
    protected array $pivotSourceColumns;
    /** @var array<string, int|string> */
    protected array $pivotDiscriminator = [];

    /**
     * ManyToMany constructor.
     *
     * @param string $name
     * @param string $sourceEntity
     * @param string $targetEntity
     * @param string|null $pivotTable
     * @param array|null $columnsFrom
     * @param array|null $columnsTo
     *
     * @throws OrmException
     */
    public function __construct(
        string $name,
        string $sourceEntity,
        string $targetEntity,
        ?string $pivotTable = null,
        ?array $columnsFrom = null,
        ?array $columnsTo = null
    ) {
        parent::__construct($name, $sourceEntity, $targetEntity);

        // Resolve pivot table name
        $pivotTable = $this->resolvePivotTable($pivotTable);
        $this->pivotTable = $pivotTable->getName();

        // Deduct default columns
        if (null === $columnsFrom) {
            $this->sourceColumns = $this->sourceEntity->getPrimaryIndex()?->getColumnsName();
            $this->pivotTargetColumns = $this->sourceColumns ?? [];
        }
        if (null === $columnsTo) {
            $this->pivotSourceColumns = $this->targetEntity->getPrimaryIndex()?->getColumnsName();
            $this->targetColumns = $this->pivotSourceColumns ?? [];
        }

        // Defined columns
        if (null !== $columnsFrom) {
            $this->sourceColumns = array_keys($columnsFrom);
            $this->pivotTargetColumns = array_values($columnsFrom);
        }
        if (null !== $columnsTo) {
            $this->pivotSourceColumns = array_keys($columnsTo);
            $this->targetColumns = array_values($columnsTo);
        }
    }

    /**
     * Resolve pivot table name.
     *
     * @param string|null $table
     *
     * @return Table
     * @throws OrmException
     */
    private function resolvePivotTable(?string $table): Table
    {
        $table ??= sprintf('%s_%s', $this->sourceEntity->table, $this->targetEntity->table);

        try {
            return $this->sourceEntity->getTable()->getSchema()->getTable($table);
        } catch (SchemaException $exception) {
            throw new OrmException(
                sprintf('Unable to resolve pivot table of relation "%s" of table "%s"', $this->name, $table),
                previous: $exception
            );
        }
    }

    /**
     * Get pivot table.
     *
     * @return string
     */
    public function getPivotTable(): string
    {
        return $this->pivotTable;
    }

    /**
     * Get second source columns.
     *
     * @return array
     */
    public function getPivotSourceColumns(): array
    {
        return $this->pivotSourceColumns;
    }

    /**
     * Get second target columns.
     *
     * @return array
     */
    public function getPivotTargetColumns(): array
    {
        return $this->pivotTargetColumns;
    }

    /**
     * Get the fixed pivot column values identifying the rows of this relationship in a shared pivot table.
     *
     * Empty unless the relationship is polymorphic.
     *
     * @return array<string, int|string>
     */
    public function getPivotDiscriminator(): array
    {
        return $this->pivotDiscriminator;
    }

    /**
     * Get the join conditions restricting a pivot alias to the rows of this relationship.
     *
     * @return list<Conditions>
     * @throws SchemaException
     */
    private function getPivotDiscriminatorConditions(Table $pivotTable, string $aliasPivot): array
    {
        if ([] === $this->pivotDiscriminator) {
            return [];
        }

        $conditions = new Conditions();
        foreach ($this->pivotDiscriminator as $column => $value) {
            $conditions->equal(new Quoted($pivotTable->getColumn($column)->getName(tableAlias: $aliasPivot)), $value);
        }

        return [$conditions];
    }

    /**
     * @inheritDoc
     * @throws OrmException
     */
    protected function newBuilder(): Builder
    {
        $builder = parent::newBuilder();
        $pivotTable = $this->resolvePivotTable($this->pivotTable);
        $aliasPivot = 'p' . ++Orm::$alias;
        $builder->pivotAlias = $aliasPivot;

        try {
            // Define join
            $targetTable = $this->targetEntity->getTable();
            $builder->innerJoin(
                new Quoted($pivotTable->getFullName()),
                [
                    ...array_map(
                        fn(string $src, string $tgt): Expression => new Expression(
                            new Quoted($pivotTable->getColumn($src)->getName(tableAlias: $aliasPivot)),
                            ' = ',
                            new Quoted($targetTable->getColumn($tgt)->getName(tableAlias: Builder::FROM_ALIAS)),
                        ),
                        $this->pivotSourceColumns,
                        $this->targetColumns,
                    ),
                    ...$this->getPivotDiscriminatorConditions($pivotTable, $aliasPivot),
                ],
                $aliasPivot
            );

            // Add pivot columns
            foreach ($this->getPivotTargetColumns() as $pivotColumnName) {
                $pivotColumn = $pivotTable->getColumn($pivotColumnName);

                $builder->withPivotColumn(
                    new Quoted($pivotColumn->getName(tableAlias: $aliasPivot)),
                    PivotData::PIVOT_KEY_PREFIX . $pivotColumn->getName()
                );
            }

            // The other columns identify and describe a single pivot row
            $keyColumns = array_flip($this->pivotSourceColumns) + $this->pivotDiscriminator;
            foreach ($pivotTable->getColumns() as $pivotColumn) {
                $name = $pivotColumn->getName();
                $prefix = isset($keyColumns[$name]) ? PivotData::PIVOT_KEY_PREFIX : PivotData::PIVOT_DATA_PREFIX;

                // Already selected, or named like a target column the pivot value would overwrite once fetched.
                if (in_array($name, $this->pivotTargetColumns, true) || $targetTable->hasColumn($prefix . $name)) {
                    continue;
                }

                // Quoted beforehand: a dot in the column name is not a path separator.
                $builder->withPivotRowColumn(new Quoted($aliasPivot . '.' . Helper::quote($name)), $prefix . $name);
            }
        } catch (SchemaException $exception) {
            throw new OrmException(
                sprintf(
                    'Unable to resolve schema to add join for relationship "%s" of entity "%s"',
                    $this->name,
                    $this->getSourceEntity()
                ),
                previous: $exception
            );
        }

        return $builder;
    }

    /**
     * @inheritDoc
     */
    public function addJoinToBuilder(Builder $builder, string $alias, ?string $initialAlias = null): string
    {
        $sourceTable = $this->sourceEntity->getTable();
        $pivotTable = $this->resolvePivotTable($this->pivotTable);
        $targetTable = $this->targetEntity->getTable();
        $tableName = new Quoted($targetTable->getFullName());

        if (false === $builder->join->hasAlias($alias)) {
            $aliasPivot = 'pivot' . ++Orm::$alias;
            $sourceColumns = $this->getSourceColumns();
            $pivotTargetColumns = $this->getPivotTargetColumns();
            $pivotSourceColumns = $this->getPivotSourceColumns();
            $targetColumns = $this->getTargetColumns();

            try {
                $builder->leftJoin(
                    new Quoted($pivotTable->getFullName()),
                    [
                        ...array_map(
                            fn(string $src, string $tgt): Expression => new Expression(
                                new Quoted($sourceTable->getColumn($src)->getName(tableAlias: $initialAlias)),
                                ' = ',
                                new Quoted($pivotTable->getColumn($tgt)->getName(tableAlias: $aliasPivot)),
                            ),
                            $sourceColumns,
                            $pivotTargetColumns,
                        ),
                        ...$this->getPivotDiscriminatorConditions($pivotTable, $aliasPivot),
                    ],
                    $aliasPivot
                )->leftJoin(
                    $tableName,
                    array_map(
                        fn(string $src, string $tgt): Expression => new Expression(
                            new Quoted($pivotTable->getColumn($src)->getName(tableAlias: $aliasPivot)),
                            ' = ',
                            new Quoted($targetTable->getColumn($tgt)->getName(tableAlias: $alias)),
                        ),
                        $pivotSourceColumns,
                        $targetColumns,
                    ),
                    $alias
                );
                $builder->rememberRelationshipJoin($alias, $this);
            } catch (SchemaException $exception) {
                throw new OrmException(
                    sprintf(
                        'Unable to resolve schema to add join for relationship "%s" of entity "%s"',
                        $this->name,
                        $this->getSourceEntity()
                    ),
                    previous: $exception
                );
            }
        }

        return $alias;
    }

    /**
     * @inheritDoc
     *
     * Entities carry the keys and the additional columns of their pivot row. Once the builder is grouped or
     * distinct, a row stands for several pivot rows: only the pivot keys of the source entity are then selected.
     * The same applies once its WHERE clause is reset, as relationship conditions can then make it distinct.
     */
    public function getBuilder(Entity ...$entities): Builder
    {
        $entities = $this->filterEntities(...$entities);

        if (empty($entities)) {
            return $this->newBuilder();
        }

        $entityValues = $this->getEntityValues($this->sourceEntity, $this->getSourceColumns(), ...$entities);

        // No source key value to filter on: returning an unfiltered builder avoids
        // generating an invalid "IN ( )" clause.
        if (empty($entityValues)) {
            return $this->newBuilder();
        }

        $builder = $this->newBuilder();
        $columns = $this->getPivotTargetColumns();

        // Qualified with the pivot join of this relationship: the target query may hold a column of the
        // same name, or already join the pivot table itself.
        if (null !== $builder->pivotAlias) {
            $columns = array_map(
                fn(string $name): Quoted => new Quoted($builder->pivotAlias . '.' . $name),
                $columns,
            );
        }

        return $builder->whereIn(new Row(...$columns), $entityValues);
    }

    /**
     * @inheritDoc
     */
    public function get(Entity ...$entities): Collection
    {
        if (empty($this->filterEntities(...$entities))) {
            array_walk(
                $entities,
                fn(Entity $entity) => $entity->getRelated()->setLoaded(
                    $this->name,
                    new Collection()
                )
            );

            return new Collection();
        }

        // Set default collections
        array_walk(
            $entities,
            fn(Entity $entity) => $entity->getRelated()->setLoaded(
                $this->name,
                new Collection([])
            )
        );

        $foreigners = $this->getBuilder(...$entities)->yield();
        $entities = $this->tidyEntities($this->sourceColumns, ...$entities);
        $foreignersCollection = new Collection();

        /** @var Entity $foreign */
        foreach ($foreigners as $foreign) {
            $foreignReflection = ReflectionEntity::get($foreign::class);
            $pivot = $foreignReflection->getHectorData($foreign)->getPivot();

            // Not a pivot
            if (null === $pivot) {
                continue;
            }

            $pivotKeys = $pivot->getKeys();
            $ownerKeys = [];
            foreach ($this->pivotTargetColumns as $column) {
                // A builder override may select the owner keys under other aliases: matched by position, as before.
                if (false === array_key_exists($column, $pivotKeys)) {
                    $ownerKeys = array_values($pivotKeys);
                    break;
                }

                $ownerKeys[] = $pivotKeys[$column];
            }

            foreach ($entities as $entity) {
                /** @var Related $entityRelated */
                $entityRelated = $entity['entity']->getRelated();

                if (false === self::keysMatch($entity['columns'], $ownerKeys)) {
                    continue;
                }

                $entityRelated->get($this->name)->append($foreign);
                $foreignersCollection->append($foreign);
            }
        }

        return $foreignersCollection;
    }

    /**
     * @inheritDoc
     * @throws OrmException
     */
    public function linkNative(Entity $entity, Entity|Collection|null $foreign): void
    {
        if (!$foreign instanceof Collection) {
            throw new RelationException('Foreign must be a collection');
        }

        // Save foreign entity
        $foreign->save();

        // Link to entity if foreign is loaded
        if ($entity->getRelated()->isset($this->getName())) {
            $collection = $entity->getRelated()->get($this->getName());

            // The loaded relation collection is the very same instance as $foreign:
            // appending it onto itself would duplicate its content on every save.
            if ($collection !== $foreign) {
                foreach ($foreign as $foreignEntity) {
                    if (false === $collection->contains($foreignEntity)) {
                        $collection[] = $foreignEntity;
                    }
                }
            }
        }

        // Check if it has new relation
        /** @var Entity $foreignEntity */
        foreach ($foreign as $foreignEntity) {
            $pivotKeys = $this->getPivotData($entity, $foreignEntity);
            $pivotExtra = $foreignEntity->getPivot()?->getExplicitData() ?? [];

            if ([] !== $pivotExtra) {
                // Only exact, non-key column names are safe: integer keys are query builder assignments.
                $pivotTable ??= $this->resolvePivotTable($this->pivotTable);
                $pivotExtra = array_filter(
                    $pivotExtra,
                    static fn($name): bool => is_string($name)
                        && !array_key_exists($name, $pivotKeys)
                        && $pivotTable->hasColumn($name)
                        && false === $pivotTable->getColumn($name)->isGenerated(),
                    ARRAY_FILTER_USE_KEY,
                );
                // Quoted beforehand: a dot in the column name is not a path separator.
                $pivotExtra = array_map(
                    static fn(string $name, mixed $value): array => [new Quoted(Helper::quote($name)), $value],
                    array_keys($pivotExtra),
                    $pivotExtra,
                );
            }

            $queryBuilder = $this->newQueryBuilder();
            $queryBuilder->whereEquals($pivotKeys);

            if (!$queryBuilder->exists()) {
                if ($queryBuilder->insert(array_merge($pivotKeys, $pivotExtra)) !== 1) {
                    throw new RelationException(
                        sprintf(
                            'Error during creation of link between entities "%s" and "%s"',
                            $entity::class,
                            $foreignEntity::class
                        )
                    );
                }
                continue;
            }

            // The keys already match the WHERE clause; only the additional data may change.
            if ([] === $pivotExtra) {
                continue;
            }

            $queryBuilder->update($pivotExtra);
        }

        // Detached
        foreach ($foreign->detached() as $detachedEntity) {
            $queryBuilder = $this->newQueryBuilder();
            $queryBuilder->whereEquals($this->getPivotData($entity, $detachedEntity));
            $queryBuilder->delete();
        }
        $foreign->clearDetached();
    }

    /**
     * New query builder.
     *
     * @return QueryBuilder
     * @throws OrmException
     */
    private function newQueryBuilder(): QueryBuilder
    {
        $queryBuilder = new QueryBuilder(Orm::get()->getConnection($this->sourceEntity->connection));
        $queryBuilder->from($this->pivotTable);

        return $queryBuilder;
    }

    /**
     * Get pivot data for entities.
     *
     * @param Entity $entity
     * @param Entity $foreign
     *
     * @return array
     * @throws OrmException
     * @throws RelationException
     */
    private function getPivotData(Entity $entity, Entity $foreign): array
    {
        $sourceValues = $this->getEntityValues($this->sourceEntity, $this->getSourceColumns(), $entity);
        $sourceValues = reset($sourceValues);
        $targetValues = $this->getEntityValues($this->targetEntity, $this->getTargetColumns(), $foreign);
        $targetValues = reset($targetValues);

        return array_merge(
            array_combine($this->getPivotTargetColumns(), $sourceValues),
            array_combine($this->getPivotSourceColumns(), $targetValues),
            $this->pivotDiscriminator,
        );
    }

    /**
     * @inheritDoc
     */
    public function reverse(string $name): Relationship
    {
        return new ManyToMany(
            $name,
            $this->getTargetEntity(),
            $this->getSourceEntity(),
            $this->pivotTable,
            array_combine($this->getTargetColumns(), $this->getPivotSourceColumns()),
            array_combine($this->getPivotTargetColumns(), $this->getSourceColumns())
        );
    }
}
