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
use Hector\Orm\Entity\ReflectionEntity;
use Hector\Orm\Exception\OrmException;
use Hector\Orm\Exception\RelationException;
use Hector\Orm\Orm;
use Hector\Orm\Query\Builder;
use Hector\Query\Component\Conditions;
use Hector\Query\Statement\Expression;
use Hector\Query\Statement\Quoted;
use Hector\Query\Statement\Row;
use Hector\Schema\Exception\SchemaException;

abstract class RegularRelationship extends Relationship
{
    /**
     * AbstractRegularRelationship constructor.
     *
     * @param string $name
     * @param string $sourceEntity
     * @param string $targetEntity
     * @param array|null $columns
     *
     * @throws OrmException
     */
    public function __construct(
        string $name,
        string $sourceEntity,
        string $targetEntity,
        ?array $columns = null
    ) {
        parent::__construct($name, $sourceEntity, $targetEntity);

        if (!empty($columns)) {
            $this->sourceColumns = array_keys($columns);
            $this->targetColumns = array_values($columns);
        }
    }

    /**
     * Prefer a same-name foreign key, then a unique mapping. Fall back to primary names without a match.
     */
    protected function inferForeignColumns(
        ReflectionEntity $dependent,
        ReflectionEntity $principal,
        array $primary,
    ): array {
        if ($dependent->connection !== $principal->connection) {
            return $primary;
        }

        $sqlite = 'sqlite' === Orm::get()->getConnection($principal->connection)->getDriverInfo()->getDriver();
        $normalize = static fn(string $name): string => $sqlite ? strtolower($name) : $name;
        $table = $principal->getTable();
        $normalizedPrimary = array_map($normalize, $primary);
        $columns = null;
        $sameName = null;
        $ambiguous = false;
        foreach ($dependent->getTable()->getForeignKeys() as $key) {
            if (
                $normalize($key->getReferencedTableName()) !== $normalize($table->getName())
                || $normalize($key->getReferencedSchemaName()) !== $normalize($table->getSchemaName())
            ) {
                continue;
            }

            $references = $key->getReferencedColumnsName();

            // SQLite shorthand references the physical primary key in database order, even with #[Primary].
            $shorthand = $sqlite && $references === array_fill(0, count($references), null);
            if ($shorthand) {
                $references = $table->getPrimaryIndex()?->getColumnsName() ?? [];
            }

            $references = array_map($normalize, $references);
            if (
                count($references) !== count($key->getColumnsName())
                || count($references) !== count($primary)
                || !empty(array_diff($normalizedPrimary, $references))
            ) {
                if ($shorthand) {
                    throw new RelationException(sprintf(
                        'Relationship "%s" cannot match the table primary key and requires explicit columns',
                        $this->name,
                    ));
                }

                continue;
            }

            $mapping = array_combine($references, $key->getColumnsName());
            $candidate = array_map(static fn(string $column): string => $mapping[$column], $normalizedPrimary);
            if (array_map($normalize, $candidate) === $normalizedPrimary) {
                $sameName = $candidate;
            } elseif (null !== $columns && $columns !== $candidate) {
                $ambiguous = true;
            }

            $columns = $candidate;
        }

        if (null !== $sameName) {
            return $sameName;
        }

        if ($ambiguous) {
            throw new RelationException(sprintf(
                'Relationship "%s" matches multiple foreign keys and requires explicit columns',
                $this->name,
            ));
        }

        return $columns ?? $primary;
    }

    /**
     * @inheritDoc
     */
    public function getBuilder(Entity ...$entities): Builder
    {
        $entityValues = $this->getEntityValues($this->sourceEntity, $this->sourceColumns, ...$entities);

        // No source key value to filter on: returning an unfiltered builder avoids
        // generating an invalid "IN ( )" clause.
        if (empty($entityValues)) {
            return $this->newBuilder();
        }

        return $this->newBuilder()->whereIn(
            new Row(...$this->targetColumns),
            $entityValues
        );
    }

    /**
     * @inheritDoc
     */
    public function get(Entity ...$entities): Collection
    {
        $foreigners = new Collection();

        if (!empty($filteredEntities = $this->filterEntities(...$entities))) {
            $entityValues = $this->getEntityValues($this->sourceEntity, $this->sourceColumns, ...$filteredEntities);

            if (!empty($entityValues)) {
                $foreigners = $this->getBuilder(...$filteredEntities)->all();
            }
        }

        $this->switchIntoEntities($foreigners, ...$entities);

        return $foreigners;
    }

    /**
     * @inheritDoc
     * @throws SchemaException
     */
    public function addJoinToBuilder(
        Builder $builder,
        string $alias,
        ?string $initialAlias = null,
    ): string {
        $sourceTable = $this->sourceEntity->getTable();
        $targetTable = $this->targetEntity->getTable();
        $tableName = new Quoted($targetTable->getFullName());
        $sourceColumns = $this->getSourceColumns();
        $targetColumns = $this->getTargetColumns();

        if (false === $builder->join->hasAlias($alias)) {
//            $alias = $this->getName() . ++Orm::$alias;
            $conditions = array_map(
                fn(string $src, string $tgt): Expression => new Expression(
                    new Quoted($sourceTable->getColumn($src)->getName(tableAlias: $initialAlias)),
                    ' = ',
                    new Quoted($targetTable->getColumn($tgt)->getName(tableAlias: $alias)),
                ),
                $sourceColumns,
                $targetColumns,
            );

            if ([] !== ($discriminator = $this->getDiscriminator())) {
                $morphConditions = new Conditions();
                foreach ($discriminator as $column => $value) {
                    $morphConditions->equal(
                        new Quoted($targetTable->getColumn($column)->getName(tableAlias: $alias)),
                        $value,
                    );
                }

                $conditions[] = $morphConditions;
            }

            $builder->leftJoin($tableName, $conditions, $alias);
            $builder->rememberRelationshipJoin($alias, $this);
        }

        return $alias;
    }

    /**
     * Switch into entities.
     *
     * @param Collection $foreigners
     * @param Entity ...$entities
     *
     * @throws OrmException
     */
    abstract protected function switchIntoEntities(Collection $foreigners, Entity ...$entities);

//    /**
//     * Is attached entities?
//     *
//     * @param Entity $entity
//     * @param Entity $foreign
//     *
//     * @return bool
//     * @throws OrmException
//     */
//    protected function isAttached(Entity $entity, Entity $foreign)
//    {
//        if (!is_a($entity, $this->sourceEntity, true)) {
//            return false;
//        }
//        if (!is_a($foreign, $this->targetEntity, true)) {
//            return false;
//        }
//
//        $sourceValues = $this->sourceEntity::getMapper()->collectEntity($entity, $this->getSourceColumns());
//        $foreignValues = $foreign::getMapper()->collectEntity($foreign, $this->getTargetColumns());
//
//        // Keep only values, because column name can be different
//        $sourceValues = array_values($sourceValues);
//        $foreignValues = array_values($foreignValues);
//
//        return $sourceValues == $foreignValues;
//    }
}
