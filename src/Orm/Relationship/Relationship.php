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

use Hector\Orm\Assert\EntityAssert;
use Hector\Orm\Collection\Collection;
use Hector\Orm\Entity\Entity;
use Hector\Orm\Entity\ReflectionEntity;
use Hector\Orm\Exception\OrmException;
use Hector\Orm\Exception\RelationException;
use Hector\Orm\Orm;
use Hector\Orm\Query\Builder;
use Hector\Orm\Query\Component\Conditions;
use Hector\Orm\Storage\EntityStorage;
use Hector\Query\Clause\Group;
use Hector\Query\Clause\Having;
use Hector\Query\Clause\Limit;
use Hector\Query\Clause\Order;
use Hector\Query\Clause\Where;
use Hector\Query\Statement\Quoted;
use Hector\Query\StatementInterface;
use Hector\Schema\Exception\SchemaException;

abstract class Relationship
{
    use EntityAssert;
    use Where;
    use Group;
    use Having;
    use Order;
    use Limit;
    protected ReflectionEntity $sourceEntity;
    protected ReflectionEntity $targetEntity;
    protected array $sourceColumns;
    protected array $targetColumns;

    /**
     * OneToMany constructor.
     *
     * @param string $name
     * @param string $sourceEntity
     * @param string $targetEntity
     *
     * @throws OrmException
     */
    public function __construct(protected string $name, string $sourceEntity, string $targetEntity)
    {
        $this->sourceEntity = ReflectionEntity::get($sourceEntity);
        $this->targetEntity = ReflectionEntity::get($targetEntity);

        $this->resetWhere();
        $this->resetGroup();
        $this->resetHaving();
        $this->resetOrder();
        $this->resetLimit();
    }

    /**
     * Get name.
     *
     * @return string
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Get source entity.
     *
     * @return string
     */
    public function getSourceEntity(): string
    {
        return $this->sourceEntity->getName();
    }

    /**
     * Get target entity.
     *
     * @return string
     */
    public function getTargetEntity(): string
    {
        return $this->targetEntity->getName();
    }

    /**
     * Get source columns.
     *
     * @return string[]
     */
    public function getSourceColumns(): array
    {
        return $this->sourceColumns;
    }

    /**
     * Get target columns.
     *
     * @return string[]
     */
    public function getTargetColumns(): array
    {
        return $this->targetColumns;
    }

    /**
     * Get the fixed target column values identifying this relationship among others sharing the same keys.
     *
     * Empty unless the relationship is polymorphic.
     *
     * @return array<string, int|string>
     */
    public function getDiscriminator(): array
    {
        return [];
    }

    /**
     * Get builder for given entities.
     *
     * @param Entity ...$entities
     *
     * @return Builder
     * @throws OrmException
     */
    abstract public function getBuilder(Entity ...$entities): Builder;

    /**
     * Add join to builder.
     *
     * @param Builder $builder
     * @param string $alias
     * @param string|null $initialAlias
     *
     * @return string Alias of join
     * @throws OrmException
     */
    abstract public function addJoinToBuilder(
        Builder $builder,
        string $alias,
        ?string $initialAlias = null,
    ): string;

    /**
     * Add condition to builder.
     *
     * @param Builder $builder
     * @param string $joinAlias
     * @param string $link
     * @param string $column
     * @param string|StatementInterface|callback|null ...$condition
     *
     * @return void
     * @throws OrmException
     */
    public function addConditionToBuilder(
        Builder|\Hector\Orm\Query\Statement\Conditions $builder,
        string $joinAlias,
        string $link,
        string $column,
        ...$condition
    ): void {
        try {
            $targetTable = $this->targetEntity->getTable();
            $builder->{match ($link) {
                Conditions::LINK_OR => 'orWhere',
                default => 'where',
            }}(new Quoted($targetTable->getColumn($column)->getName(tableAlias: $joinAlias)), ...$condition);
        } catch (SchemaException $exception) {
            throw new OrmException(
                sprintf(
                    'Unable to resolve schema to add condition for relationship "%s" of entity "%s"',
                    $this->name,
                    $this->getSourceEntity()
                ),
                0,
                $exception
            );
        }
    }

    /**
     * Get result for given entities.
     *
     * @param Entity ...$entities
     *
     * @return Collection<Entity> Foreigners
     * @throws OrmException
     */
    abstract public function get(Entity ...$entities): Collection;

    /**
     * Link foreign entity to native entity.
     *
     * Call before entity saving.
     *
     * @param Entity $entity
     * @param Entity|Collection|null $foreign
     */
    public function linkForeign(Entity $entity, Entity|Collection|null $foreign): void
    {
    }

    /**
     * Link native entity to foreign entity.
     *
     * Call after entity saving.
     *
     * @param Entity $entity
     * @param Entity|Collection|null $foreign
     */
    public function linkNative(Entity $entity, Entity|Collection|null $foreign): void
    {
    }

    /**
     * Whether loaded instances of this relation need an atomic lifecycle operation.
     */
    public function hasLifecyclePolicy(): bool
    {
        return false;
    }

    /**
     * Whether explicit assignments require a persisted scalar baseline.
     */
    public function tracksAssignments(): bool
    {
        return false;
    }

    /**
     * Return materialized dependent children for lifecycle batch ordering.
     *
     * @return iterable<Entity>
     * @internal
     */
    public function getChildren(Entity|Collection|null $related): iterable
    {
        return [];
    }

    /**
     * Prepare pending relationship work before a lifecycle batch writes any rows.
     *
     * @internal
     */
    public function prepareLifecycle(Entity $entity, Entity|Collection|null $foreign): void
    {
    }

    /**
     * Explicit user assignment, as opposed to loading a query result.
     *
     * @internal
     */
    public function prepareAssignment(
        Entity|Collection|null $previous,
        Entity|Collection|null $value,
    ): Entity|Collection|null {
        return $value;
    }

    /**
     * Whether this relationship references, through its own columns, the parent of the given relationship.
     * Its cached value is then stale once that parent links or detaches the child.
     *
     * @internal
     */
    public function referencesParentOf(Relationship $parentRelationship): bool
    {
        return $this->getTargetEntity() === $parentRelationship->getSourceEntity()
            && $this->getSourceColumns() === $parentRelationship->getTargetColumns()
            && $this->getTargetColumns() === $parentRelationship->getSourceColumns();
    }

    /**
     * Lifecycle options are deliberately unsupported unless a relation opts in.
     */
    public function setOrphanRemoval(?bool $orphanRemoval): void
    {
        if (null !== $orphanRemoval) {
            throw new RelationException(sprintf('Relationship "%s" does not support orphanRemoval', $this->name));
        }
    }

    /**
     * Valid related entity or collection.
     *
     * @param mixed &$related
     *
     * @return bool
     */
    abstract public function valid(mixed &$related): bool;

    /**
     * Get reverse relationship.
     *
     * @param string $name
     *
     * @return Relationship
     * @throws OrmException
     */
    abstract public function reverse(string $name): Relationship;

    /**
     * Get entity values, to give to a query.
     *
     * @param ReflectionEntity $entityReflection
     * @param array $columns
     * @param Entity ...$entities
     *
     * @return array
     * @throws OrmException
     * @throws RelationException
     */
    protected function getEntityValues(ReflectionEntity $entityReflection, array $columns, Entity ...$entities): array
    {
        $entitiesValues = [];
        $nbColumns = count($columns);

        foreach ($entities as $entity) {
            $this->assertEntityType($entity, $entityReflection->getName());
            $entityValue = $entityReflection->getMapper()->collectEntity($entity, $columns);

            if (count($entityValue) !== $nbColumns) {
                throw RelationException::notAttemptedColumns($this->name, $columns, $entity::class);
            }

            if (empty(array_filter($entityValue, fn($value): bool => null !== $value))) {
                continue;
            }

            foreach ($entityValue as $column => $value) {
                $entityValue[$column] = $entityReflection->bindValue($column, $value);
            }

            $entitiesValues[] = $entityValue;
        }

        return $entitiesValues;
    }

    /**
     * Has relation values?
     *
     * @param Entity $entity
     *
     * @return bool
     * @throws OrmException
     */
    protected function hasRelationValues(Entity $entity): bool
    {
        $values = Orm::get()->getMapper($entity)->collectEntity($entity, $this->getSourceColumns());
        $values = array_filter($values, fn($value): bool => null !== $value);

        return count($values) === count($this->getSourceColumns());
    }

    /**
     * Filter entities.
     *
     * @param Entity ...$entities
     *
     * @return array
     * @throws OrmException
     */
    protected function filterEntities(Entity ...$entities): array
    {
        return array_filter(
            $entities,
            function (Entity $entity) {
                $storageStatus = Orm::get()->getStatus($entity);

                if (null === $storageStatus) {
                    return $this->hasRelationValues($entity);
                }

                if ($storageStatus === EntityStorage::STATUS_TO_INSERT) {
                    return false;
                }

                return true;
            }
        );
    }

    /**
     * Tiny entities.
     *
     * @param array $columns
     * @param Entity ...$entities
     *
     * @return array
     * @throws OrmException
     */
    protected function tidyEntities(array $columns, Entity ...$entities): array
    {
        return array_map(
            function (Entity $entity) use ($columns) {
                $entityReflection = ReflectionEntity::get($entity::class);

                return [
                    'columns' => array_values($entityReflection->getMapper()->collectEntity($entity, $columns)),
                    'entity' => $entity,
                ];
            },
            $entities
        );
    }

    /**
     * Compare two key tuples for an eager-loading association.
     *
     * Uses a normalized, strict per-key comparison instead of a loose `==` on the
     * arrays: this keeps the cross-type tolerance between an int and its string
     * representation (e.g. 5 and "5") while avoiding PHP's numeric coercion of
     * numeric-looking strings (e.g. "01" == "1", "1e2" == "100") and the null/0
     * conflation. A null key never matches a non-null one.
     *
     * @param array $left
     * @param array $right
     *
     * @return bool
     */
    protected static function keysMatch(array $left, array $right): bool
    {
        if (count($left) !== count($right)) {
            return false;
        }

        $left = array_values($left);
        $right = array_values($right);

        foreach ($left as $index => $value) {
            $other = $right[$index];

            if (null === $value || null === $other) {
                if ($value !== $other) {
                    return false;
                }
                continue;
            }

            if ((string)$value !== (string)$other) {
                return false;
            }
        }

        return true;
    }

    /**
     * New builder.
     *
     * @return Builder
     */
    protected function newBuilder(): Builder
    {
        $builder = $this->targetEntity->getName()::query();
        $builder->where = clone $this->where;
        $builder->group = clone $this->group;
        $builder->having = clone $this->having;
        $builder->order = clone $this->order;
        $builder->limit = clone $this->limit;

        return $builder;
    }
}
