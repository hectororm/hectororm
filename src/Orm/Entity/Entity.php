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

use Generator;
use Hector\Orm\Attributes\Mapper;
use Hector\Orm\Collection\Collection;
use Hector\Orm\Exception\NotFoundException;
use Hector\Orm\Exception\OptimisticLockException;
use Hector\Orm\Exception\OrmException;
use Hector\Orm\Mapper\AbstractMapper;
use Hector\Orm\Mapper\GenericMapper;
use Hector\Orm\Orm;
use Hector\Orm\Query\Builder;

/**
 * Base class for all ORM entities.
 *
 * @template T of Entity
 */
#[Mapper(GenericMapper::class)]
abstract class Entity
{
    private EntityData $_hectorData;

    public function __serialize(): array
    {
        return [
            '_hectorData' => $this->_hectorData,
        ];
    }

    public function __unserialize(array $data): void
    {
        // Restore hector data
        if ($data['_hectorData']) {
            $this->_hectorData = $data['_hectorData'];
            $this->_hectorData->restore($this);
        }
    }

    public function __debugInfo(): array
    {
        return [];
    }

    /**
     * Get related.
     *
     * @return Related
     * @throws OrmException
     */
    final public function getRelated(): Related
    {
        return ReflectionEntity::get(static::class)->getHectorData($this)->getRelated();
    }

    /**
     * Get pivot.
     *
     * The pivot is the one of the many-to-many link the entity was loaded through: attaching the entity
     * to another owner does not change it, the new link is exposed once that relation is loaded again.
     *
     * @return PivotData|null
     * @throws OrmException
     */
    final public function getPivot(): ?PivotData
    {
        return ReflectionEntity::get(static::class)->getHectorData($this)->getPivot();
    }

    /**
     * Compare entity with another one with primary values.
     *
     * @param Entity $entity
     *
     * @return bool
     * @throws OrmException
     */
    final public function isEqualTo(Entity $entity): bool
    {
        if (!($entity instanceof $this)) {
            return false;
        }

        // Same object?
        if ($this === $entity) {
            return true;
        }

        $mapper = Orm::get()->getMapper($this);
        $myPrimaries = array_filter(
            $mapper->getPrimaryValue($this) ?? [],
            fn($value): bool => null !== $value,
        );

        if (empty($myPrimaries)) {
            return false;
        }

        $theirPrimaries = array_filter(
            $mapper->getPrimaryValue($entity) ?? [],
            fn($value): bool => null !== $value,
        );

        if ($myPrimaries == $theirPrimaries) {
            return self::isSamePivot($this->getPivot()?->getKeys(), $entity->getPivot()?->getKeys());
        }

        return false;
    }

    /**
     * A grouped or distinct read only carries the pivot keys of the source entity, where a plain read carries
     * all of them: the same link is then compared on the keys both hold.
     */
    private static function isSamePivot(?array $keys, ?array $otherKeys): bool
    {
        if (null === $keys || null === $otherKeys || count($keys) === count($otherKeys)) {
            return $keys === $otherKeys;
        }

        if (count($keys) > count($otherKeys)) {
            [$keys, $otherKeys] = [$otherKeys, $keys];
        }

        foreach ($keys as $column => $value) {
            if (false === array_key_exists($column, $otherKeys) || $otherKeys[$column] !== $value) {
                return false;
            }
        }

        return [] !== $keys;
    }

    /**
     * Is altered?
     *
     * @param string ...$column
     *
     * @return bool
     * @throws OrmException
     */
    public function isAltered(string ...$column): bool
    {
        return !empty(Orm::get()->getMapper($this)->getEntityAlteration($this, $column ?: null));
    }

    /**
     * Expect a version, typically the one submitted by a client from a previous request.
     *
     * Fails immediately if the loaded version differs. Otherwise, the next write of the
     * entity is conditioned on this version, even if the entity is refreshed in between.
     *
     * @param int $version
     *
     * @throws OptimisticLockException if the loaded version differs
     * @throws OrmException if the entity is not versioned or its version is not loaded
     */
    public function expectVersion(int $version): void
    {
        if (null === ReflectionEntity::get(static::class)->getVersionColumn()) {
            throw new OrmException(sprintf('Entity "%s" is not versioned', static::class));
        }

        $mapper = Orm::get()->getMapper($this);

        if (!$mapper instanceof AbstractMapper) {
            throw new OrmException(sprintf('Mapper of "%s" entity does not support optimistic locking', static::class));
        }

        $mapper->expectVersion($this, $version);
    }

    //////////////////////////////////
    /// ACTIONS ON ENTITY INSTANCE ///
    //////////////////////////////////

    /**
     * Save entity.
     *
     * @throws OrmException
     */
    public function save(bool $cascade = false): void
    {
        $orm = Orm::get();
        if (
            true === $cascade
            && false === $orm->lifecycle()->isActive()
            && true === $this->getRelated()->hasLifecyclePolicy()
        ) {
            $orm->lifecycle()->transaction($this, fn() => $this->save($cascade));

            return;
        }

        $orm->save($this, true);
        true === $cascade && $this->getRelated()->save();
    }

    /**
     * Delete entity.
     *
     * @throws OrmException
     */
    public function delete(): void
    {
        Orm::get()->delete($this, true);
    }

    /**
     * Refresh entity.
     *
     * @throws OrmException
     */
    public function refresh(): void
    {
        Orm::get()->refresh($this);
    }

    /**
     * Edge loading of relations.
     *
     * @param array $relations
     *
     * @throws OrmException
     */
    public function load(array $relations): void
    {
        foreach ($relations as $key => $value) {
            $relationName = $value;
            if (is_array($value)) {
                $relationName = $key;
            }

            $related = $this->getRelated()->get($relationName);

            // A scalar relation (ManyToOne/HasOne) may resolve to null when there is
            // no matching row; skip the nested load instead of fataling on null.
            if (is_array($value)) {
                $related?->load($value);
            }
        }
    }

    ///////////////
    /// BUILDER ///
    ///////////////

    /**
     * Query.
     *
     * @return Builder<static>
     */
    public static function query(): Builder
    {
        return new Builder(static::class);
    }

    /**
     * Get entity at offset.
     *
     * If many results from query, only offset given in parameter is returned (default first).
     *
     * @param int $offset
     *
     * @return static|null
     * @throws OrmException
     */
    public static function get(int $offset = 0): ?static
    {
        return static::query()->get($offset);
    }

    /**
     * Get entity at offset or fail if no result.
     *
     * If many results from query, only offset given in parameter is returned (default first).
     *
     * @param int $offset
     *
     * @return static
     * @throws NotFoundException if no entity found
     * @throws OrmException
     */
    public static function getOrFail(int $offset = 0): static
    {
        return static::query()->getOrFail($offset);
    }

    /**
     * Get entity at offset or new entity if no result.
     *
     * If many results from query, only offset given in parameter is returned (default first).
     *
     * @param int $offset
     * @param array $initialData
     *
     * @return static
     * @throws OrmException
     */
    public static function getOrNew(int $offset = 0, array $initialData = []): static
    {
        return static::query()->getOrNew($offset, $initialData);
    }

    /**
     * Find one or more entities by primary.
     *
     * If one primary value is given, an entity
     * is returned, else a collection is returned.
     *
     * @param mixed $primaryValues
     *
     * @return static|Collection<static>|null
     * @throws OrmException
     */
    public static function find(mixed ...$primaryValues): static|Collection|null
    {
        return static::query()->find(...$primaryValues);
    }

    /**
     * Find all entities by primary.
     *
     * @param mixed $primaryValues
     *
     * @return Collection<static>
     * @throws OrmException
     */
    public static function findAll(mixed ...$primaryValues): Collection
    {
        return static::query()->findAll(...$primaryValues);
    }

    /**
     * Find entities by primary or fail.
     *
     * If one primary value is given, an entity
     * is returned, else a collection is returned.
     *
     * @param mixed ...$primaryValues
     *
     * @return static|Collection<static>
     * @throws OrmException
     */
    public static function findOrFail(mixed ...$primaryValues): static|Collection
    {
        return static::query()->findOrFail(...$primaryValues);
    }

    /**
     * Find entity by primary or new entity if no result.
     *
     * Only one primary value is accepted.
     *
     * @param mixed $primaryValue
     * @param array $initialData
     *
     * @return static|Collection<static>
     * @throws OrmException
     */
    public static function findOrNew(mixed $primaryValue, array $initialData = []): static|Collection
    {
        return static::query()->findOrNew($primaryValue, $initialData);
    }

    /**
     * Get all entities.
     *
     * @return Collection<static>
     * @throws OrmException
     */
    public static function all(): Collection
    {
        return static::query()->all();
    }

    /**
     * Chunk results.
     *
     * @param int $limit
     * @param callable $callback
     *
     * @return void
     * @throws OrmException
     * @see Builder::chunk() For the constraints of the lazy mode used here
     */
    public static function chunk(int $limit, callable $callback): void
    {
        static::query()->chunk($limit, $callback);
    }

    /**
     * Iterate result with Generator.
     *
     * @return Generator<Entity>
     * @throws OrmException
     * @see Builder::yield() For the constraints of a result active on the connection
     */
    public static function yield(): Generator
    {
        yield from static::query()->yield();
    }

    /**
     * Count.
     *
     * @return int
     * @throws OrmException
     */
    public static function count(): int
    {
        return static::query()->count();
    }
}
