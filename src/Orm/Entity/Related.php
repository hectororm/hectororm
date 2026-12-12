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

namespace Hector\Orm\Entity;

use Countable;
use Hector\Orm\Collection\Collection;
use Hector\Orm\Exception\OrmException;
use Hector\Orm\Orm;
use Hector\Orm\Query\Builder;
use Hector\Orm\Relationship\MorphTo;
use Hector\Orm\Relationship\Relationship;
use Hector\Orm\Relationship\Relationships;
use Hector\Orm\Storage\LifecycleSnapshotInterface;
use InvalidArgumentException;
use SplObjectStorage;

class Related implements Countable, LifecycleSnapshotInterface
{
    private array $related = [];
    private array $assignments = [];

    /**
     * Related constructor.
     *
     * @param Entity $entity
     */
    public function __construct(private Entity $entity)
    {
    }

    public function __serialize(): array
    {
        return [
            'related' => $this->related,
        ];
    }

    public function __unserialize(array $data): void
    {
        $this->related = $data['related'];
        $this->assignments = [];
    }

    /**
     * @inheritDoc
     */
    public function lifecycleSnapshot(): array
    {
        return [
            'related' => $this->related,
            'assignments' => $this->assignments,
        ];
    }

    /**
     * @inheritDoc
     */
    public function restoreLifecycleSnapshot(array $snapshot): void
    {
        $this->related = $snapshot['related'];
        $this->assignments = $snapshot['assignments'];
    }

    /**
     * Expose materialized graph references without exposing the snapshot format.
     * Removed scalar values still need their entity state restored on rollback.
     *
     * @return iterable<Entity|Collection>
     * @internal
     */
    public function getLifecycleReferences(): iterable
    {
        foreach ($this->related as $value) {
            if ($value instanceof Entity || $value instanceof Collection) {
                yield $value;
            }
        }

        foreach ($this->assignments as $assignment) {
            yield from $assignment['removed'];
        }
    }

    /**
     * PHP magic method.
     *
     * @return array
     */
    public function __debugInfo(): array
    {
        return $this->related;
    }

    public function restore(Entity $entity): void
    {
        $this->entity = $entity;
    }

    /**
     * @inheritDoc
     */
    public function count(): int
    {
        return count($this->related);
    }

    /**
     * Get relationships.
     *
     * @return Relationships
     * @throws OrmException
     */
    private function getRelationships(): Relationships
    {
        return Orm::get()->getMapper($this->entity)->getRelationships();
    }

    /**
     * Get builder.
     *
     * @param string $name
     *
     * @return Builder
     * @throws OrmException
     */
    public function getBuilder(string $name): Builder
    {
        return $this->getRelationships()->get($name)->getBuilder($this->entity);
    }

    /**
     * Get related.
     *
     * @param string $name
     *
     * @return Collection<Entity>|Entity|null
     * @throws OrmException
     */
    public function get(string $name): Collection|Entity|null
    {
        if ($this->isset($name)) {
            return $this->related[$name];
        }

        // Get related
        $related = $this->getRelationships()->get($name);
        $related->get($this->entity);

        return $this->related[$name];
    }

    /**
     * __get() PHP magic method.
     *
     * @param string $name
     *
     * @return Collection<Entity>|Entity|null
     * @throws OrmException
     * @see Related::get()
     */
    public function __get(string $name): Collection|Entity|null
    {
        return $this->get($name);
    }

    /**
     * Set related.
     *
     * @param string $name
     * @param Entity|Collection|null $value
     *
     * @throws InvalidArgumentException
     * @throws OrmException
     * @todo Hydrate source entity if necessary
     */
    public function set(string $name, Collection|Entity|null $value): void
    {
        $relationship = $this->getRelationships()->get($name);

        if (false === $relationship->valid($value)) {
            throw new InvalidArgumentException(
                sprintf(
                    'Invalid value for related property "%s", excepted "%s" entity',
                    $name,
                    $relationship instanceof MorphTo
                        ? implode('|', $relationship->getTargetEntities())
                        : $relationship->getTargetEntity()
                )
            );
        }

        $previous = $this->related[$name] ?? null;
        $value = $relationship->prepareAssignment($previous, $value);
        if (true === $relationship->tracksAssignments()) {
            $this->assignments[$name] ??= [
                'loaded' => array_key_exists($name, $this->related),
                'previous' => $previous,
                'removed' => [],
            ];

            if ($previous instanceof Entity && $previous !== $value) {
                $this->assignments[$name]['removed'][] = $previous;
            }
        }

        $this->related[$name] = $value;

        if ($relationship instanceof MorphTo) {
            $this->invalidateSiblings($name, $relationship);
        }
    }

    /**
     * Drop cached polymorphic references superseded by an assignment on shared columns.
     *
     * @throws OrmException
     */
    private function invalidateSiblings(string $assigned, MorphTo $relationship): void
    {
        foreach (array_keys($this->related) as $name) {
            if ($name === $assigned) {
                continue;
            }

            $sibling = $this->getRelationships()->get($name);
            if ($sibling instanceof MorphTo && true === $sibling->sharesColumnsWith($relationship)) {
                unset($this->related[$name], $this->assignments[$name]);
            }
        }
    }

    /**
     * Get the baseline of an explicit scalar assignment without loading it.
     *
     * @return array{loaded: bool, previous: Entity|null, removed: Entity[]}|null
     * @internal
     */
    public function getAssignment(string $name): ?array
    {
        return $this->assignments[$name] ?? null;
    }

    /**
     * Clear successfully persisted scalar changes (transaction snapshots retain them on failure).
     *
     * @internal
     */
    public function clearAssignment(string $name): void
    {
        unset($this->assignments[$name]);
    }

    /**
     * Hydration is not a user replacement and must never schedule orphan removal.
     *
     * @internal
     */
    public function setLoaded(string $name, Collection|Entity|null $value): void
    {
        if (array_key_exists($name, $this->assignments)) {
            return;
        }

        $relationship = $this->getRelationships()->get($name);
        if (false === $relationship->valid($value)) {
            throw new InvalidArgumentException(sprintf('Invalid loaded value for relationship "%s"', $name));
        }

        $this->related[$name] = $value;
    }

    /**
     * Invalidate inverse caches before an explicit child detachment.
     *
     * @param Relationship $parentRelationship
     * @internal
     */
    public function invalidateParent(Relationship $parentRelationship): void
    {
        foreach (array_keys($this->related) as $name) {
            $relation = $this->getRelationships()->get($name);
            if (false === $relation->referencesParentOf($parentRelationship)) {
                continue;
            }

            unset($this->related[$name]);

            // A pending polymorphic assignment would otherwise shadow the next load of the relation.
            if ($relation instanceof MorphTo) {
                unset($this->assignments[$name]);
            }
        }
    }

    /**
     * Does the materialized graph contain a lifecycle relation?
     *
     * @param SplObjectStorage<Entity, null>|null $visited
     * @return bool
     * @internal
     */
    public function hasLifecyclePolicy(?SplObjectStorage $visited = null): bool
    {
        $visited ??= new SplObjectStorage();
        if (true === $visited->offsetExists($this->entity)) {
            return false;
        }

        $visited->offsetSet($this->entity);

        foreach ($this->related as $name => $value) {
            if (true === $this->getRelationships()->get($name)->hasLifecyclePolicy()) {
                return true;
            }

            foreach ($value instanceof Collection ? $value : [$value] as $entity) {
                if ($entity instanceof Entity && $entity->getRelated()->hasLifecyclePolicy($visited)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Prepare loaded relationship graphs before a lifecycle batch is written.
     *
     * @param SplObjectStorage<Entity, null>|null $visited
     * @internal
     */
    public function prepareLifecycle(?SplObjectStorage $visited = null): void
    {
        $visited ??= new SplObjectStorage();
        if (true === $visited->offsetExists($this->entity)) {
            return;
        }

        $visited->offsetSet($this->entity);
        foreach ($this->related as $name => $value) {
            $this->getRelationships()->get($name)->prepareLifecycle($this->entity, $value);

            foreach ($value instanceof Collection ? $value : [$value] as $entity) {
                if ($entity instanceof Entity) {
                    $entity->getRelated()->prepareLifecycle($visited);
                }
            }
        }
    }

    /**
     * Get materialized children without loading new relationships.
     *
     * @return iterable<Entity>
     * @internal
     */
    public function getChildren(): iterable
    {
        foreach ($this->related as $name => $value) {
            yield from $this->getRelationships()->get($name)->getChildren($value);
        }
    }

    /**
     * __set() PHP magic method.
     *
     * @param string $name
     * @param Entity|Collection|null $value
     *
     * @throws OrmException
     * @see Related::set()
     */
    public function __set(string $name, Collection|Entity|null $value): void
    {
        $this->set($name, $value);
    }

    /**
     * Isset related?
     *
     * @param string $name
     *
     * @return bool
     */
    public function isset(string $name): bool
    {
        return array_key_exists($name, $this->related);
    }

    /**
     * __isset() PHP magic method.
     *
     * @param string $name
     *
     * @return bool
     * @see Related::isset()
     */
    public function __isset(string $name): bool
    {
        return $this->isset($name);
    }

    /**
     * Unset related.
     *
     * @param string $name
     */
    public function unset(string $name): void
    {
        if (!$this->isset($name)) {
            return;
        }

        unset($this->related[$name], $this->assignments[$name]);
    }

    /**
     * __unset() PHP magic method.
     *
     * @param string $name
     *
     * @see Related::unset()
     */
    public function __unset(string $name): void
    {
        $this->unset($name);
    }

    /**
     * Relation exists?
     *
     * @param string $name
     *
     * @return bool
     * @throws OrmException
     */
    public function exists(string $name): bool
    {
        return $this->getRelationships()->exists($name);
    }

    /**
     * Link foreign.
     *
     * Call before entity saving.
     *
     * @throws OrmException
     */
    public function linkForeign(): void
    {
        foreach ($this->related as $relationshipName => $value) {
            $relationship = $this->getRelationships()->get($relationshipName);
            $relationship->linkForeign($this->entity, $value);

            // Siblings read between assignment and save still reflect the previous columns.
            if ($relationship instanceof MorphTo && isset($this->assignments[$relationshipName])) {
                $this->invalidateSiblings($relationshipName, $relationship);
            }
        }
    }

    /**
     * Link native.
     *
     * Call after entity saving.
     *
     * @throws OrmException
     */
    public function linkNative(): void
    {
        foreach ($this->related as $relationshipName => $value) {
            $this->getRelationships()->get($relationshipName)->linkNative($this->entity, $value);
        }
    }

    /**
     * Save all related.
     *
     * @throws OrmException
     */
    public function save(bool $cascade = false): void
    {
        /** @var Collection|Entity|null $value */
        foreach ($this->related as $value) {
            $value?->save($cascade);
        }
    }
}
