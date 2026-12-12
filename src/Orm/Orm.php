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

namespace Hector\Orm;

use Hector\Connection\Connection;
use Hector\Connection\ConnectionSet;
use Hector\Connection\Exception\NotFoundException;
use Hector\DataTypes\TypeSet;
use Hector\Orm\Entity\Entity;
use Hector\Orm\Entity\ReflectionEntity;
use Hector\Orm\Event\EntityAfterDeleteEvent;
use Hector\Orm\Event\EntityAfterSaveEvent;
use Hector\Orm\Event\EntityBeforeDeleteEvent;
use Hector\Orm\Event\EntityBeforeSaveEvent;
use Hector\Orm\Event\NullEventDispatcher;
use Hector\Orm\Exception\OptimisticLockException;
use Hector\Orm\Exception\OrmException;
use Hector\Orm\Mapper\Mapper;
use Hector\Orm\Query\Builder;
use Hector\Orm\Storage\EntityStorage;
use Hector\Query\QueryBuilder;
use Hector\Schema\SchemaContainer;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;

class Orm
{
    public static ?Orm $instance = null;
    public static int $alias = 0;
    protected ConnectionSet $connections;
    protected TypeSet $types;
    protected EventDispatcherInterface $eventDispatcher;
    protected EntityStorage $storage;
    private array $reflections = [];
    private array $mappers = [];
    private ?Lifecycle $lifecycle = null;
    private array $persisting = [];

    /**
     * Orm constructor.
     *
     * @param Connection|ConnectionSet $connection
     * @param SchemaContainer $schemaContainer
     * @param EventDispatcherInterface|null $eventDispatcher
     *
     * @throws OrmException
     */
    public function __construct(
        Connection|ConnectionSet $connection,
        protected SchemaContainer $schemaContainer,
        ?EventDispatcherInterface $eventDispatcher = null
    ) {
        if ($connection instanceof Connection) {
            $connection = new ConnectionSet($connection);
        }
        $this->connections = $connection;
        $this->eventDispatcher = $eventDispatcher ?? new NullEventDispatcher();
        $this->types = new TypeSet();
        $this->storage = new EntityStorage();

        if (null !== self::$instance) {
            throw new OrmException('ORM already initialized');
        }
        self::$instance = $this;
    }

    /**
     * Get Orm instance.
     *
     * @return Orm
     * @throws OrmException
     */
    public static function get(): Orm
    {
        return self::$instance ?? throw new OrmException('ORM not initialized');
    }

    /**
     * PHP serialize method.
     *
     * @throws OrmException
     */
    public function __serialize(): array
    {
        throw new OrmException('Orm is not serializable');
    }

    /**
     * PHP unserialize method.
     *
     * @throws OrmException
     */
    public function __unserialize(array $data): void
    {
        throw new OrmException('Orm is not serializable');
    }

    /**
     * Get the relationship lifecycle service associated with this ORM instance.
     */
    public function lifecycle(): Lifecycle
    {
        return $this->lifecycle ??= new Lifecycle($this, $this->storage);
    }

    /**
     * Get event dispatcher.
     *
     * @return EventDispatcherInterface
     */
    public function getEventDispatcher(): EventDispatcherInterface
    {
        return $this->eventDispatcher;
    }

    /**
     * Set event dispatcher.
     *
     * @param EventDispatcherInterface $eventDispatcher
     */
    public function setEventDispatcher(EventDispatcherInterface $eventDispatcher)
    {
        $this->eventDispatcher = $eventDispatcher;
    }

    /**
     * Get connection.
     *
     * @param string $connectionName
     *
     * @return Connection
     * @throws OrmException
     */
    public function getConnection(string $connectionName = Connection::DEFAULT_NAME): Connection
    {
        try {
            return $this->connections->getConnection($connectionName);
        } catch (NotFoundException) {
            throw new OrmException(sprintf('Connection named "%s" does not exists', $connectionName));
        }
    }

    /**
     * Get connections.
     *
     * @return ConnectionSet
     */
    public function getConnections(): ConnectionSet
    {
        return $this->connections;
    }

    /**
     * Execute a unit of work inside a transaction on every connection.
     *
     * Database writes are rolled back on failure, but the in-memory state of
     * entities is not restored. When retrying, load or create entities inside
     * the callback so that each attempt starts from fresh state.
     *
     * @template T
     *
     * @param callable(Orm): T $work
     * @param int $attempts Maximum number of attempts on transient concurrency failures, at least 1
     *
     * @return T
     * @throws Throwable
     * @see ConnectionSet::transaction()
     */
    public function transaction(callable $work, int $attempts = 1): mixed
    {
        return $this->connections->transaction(fn(): mixed => $work($this), $attempts);
    }

    /**
     * Get schema container.
     *
     * @return SchemaContainer
     */
    public function getSchemaContainer(): SchemaContainer
    {
        return $this->schemaContainer;
    }

    /**
     * Get query builder.
     *
     * @param string $connectionName
     *
     * @return QueryBuilder
     * @throws OrmException
     */
    public function getQueryBuilder(string $connectionName = Connection::DEFAULT_NAME): QueryBuilder
    {
        return new QueryBuilder($this->getConnection($connectionName));
    }

    /**
     * Get mapper of entity.
     *
     * @param Entity|string $entity
     *
     * @return Mapper
     * @throws OrmException
     * @internal
     */
    public function getMapper(Entity|string $entity): Mapper
    {
        if (!is_string($entity)) {
            $entity = $entity::class;
        }

        return
            $this->mappers[$entity] ??
            $this->mappers[$entity] = ReflectionEntity::get($entity)->newInstanceOfMapper($this->storage);
    }

    /**
     * Get data types.
     *
     * @return TypeSet
     */
    public function getTypes(): TypeSet
    {
        return $this->types;
    }

    /**
     * Get builder for entity.
     *
     * @param string $entity
     *
     * @return Builder
     * @throws OrmException
     */
    public function getBuilder(string $entity): Builder
    {
        return new Builder($entity);
    }

    /**
     * Get entity storage status.
     *
     * @param Entity $entity
     *
     * @return int|null
     */
    public function getStatus(Entity $entity): ?int
    {
        if (!$this->storage->contains($entity)) {
            return null;
        }

        return $this->storage[$entity];
    }

    /**
     * Whether an entity is already being written in the current graph traversal.
     *
     * @internal
     */
    public function isPersisting(Entity $entity): bool
    {
        return isset($this->persisting[spl_object_id($entity)]);
    }

    /**
     * Save entity.
     *
     * @param Entity $entity
     * @param bool $persist Persist entity immediately
     *
     * @throws OrmException
     */
    public function save(Entity $entity, bool $persist = false): void
    {
        if ($persist && false === $this->lifecycle()->isActive() && $entity->getRelated()->hasLifecyclePolicy()) {
            $this->lifecycle()->transaction($entity, fn() => $this->save($entity, true));
            return;
        }
        $this->lifecycle()->track($entity);
        $status = EntityStorage::STATUS_TO_INSERT;
        if ($this->storage->contains($entity)) {
            // Already in storage for an action?
            if ($this->storage[$entity] !== EntityStorage::STATUS_NONE) {
                // A scheduled child still needs to be written before its parent
                // lifecycle completes. An actively saving parent must not recurse.
                if (
                    $persist && $this->lifecycle()->isActive()
                    && !isset($this->persisting[spl_object_id($entity)])
                    && in_array(
                        $this->storage[$entity],
                        [EntityStorage::STATUS_TO_INSERT, EntityStorage::STATUS_TO_UPDATE],
                        true,
                    )
                ) {
                    $this->persistEntity($entity);
                }
                return;
            }

            $status = EntityStorage::STATUS_TO_UPDATE;
        }

        $this->storage->attach($entity, $status);

        if ($persist) {
            $this->persistImmediately($entity);
        }
    }

    /**
     * Delete entity.
     *
     * @param Entity $entity
     * @param bool $persist Persist entity immediately
     *
     * @throws OrmException
     */
    public function delete(Entity $entity, bool $persist = false): void
    {
        $this->lifecycle()->track($entity);
        if (!$this->storage->contains($entity)) {
            throw new OrmException('Entity does not exists in storage');
        }

        // Already in storage
        if ($this->storage[$entity] !== EntityStorage::STATUS_NONE) {
            // Explicit orphan removal supersedes a pending (not active) update.
            if (
                false === $this->lifecycle()->isActive()
                || EntityStorage::STATUS_TO_UPDATE !== $this->storage[$entity]
                || isset($this->persisting[spl_object_id($entity)])
            ) {
                return;
            }
        }

        $this->storage->attach($entity, EntityStorage::STATUS_TO_DELETE);

        if ($persist) {
            $this->persistImmediately($entity);
        }
    }

    private function persistImmediately(Entity $entity): void
    {
        try {
            $this->persistEntity($entity);
        } catch (OptimisticLockException $exception) {
            // A failed immediate write must not look queued on retry. Lifecycle rollback restores its own state.
            if (
                $entity === $exception->getEntity()
                && false === $this->lifecycle()->isActive()
                && in_array(
                    $this->getStatus($entity),
                    [EntityStorage::STATUS_TO_UPDATE, EntityStorage::STATUS_TO_DELETE],
                    true,
                )
            ) {
                $this->storage->attach($entity, EntityStorage::STATUS_NONE);
            }

            throw $exception;
        }
    }

    /**
     * Refresh entity.
     *
     * @param Entity $entity
     *
     * @throws OrmException
     */
    public function refresh(Entity $entity): void
    {
        $this->getMapper($entity)->refreshEntity($entity);
        $this->storage->attach($entity, EntityStorage::STATUS_NONE);
    }

    /**
     * Persist all waiting entity in storage.
     *
     * @throws OrmException
     * @throws Throwable
     */
    public function persist(): void
    {
        try {
            $this->persistPendingEntities();
        } catch (OrmException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new OrmException('Error while persisting entities', previous: $exception);
        }
    }

    /**
     * Select the batch transaction scope before executing pending writes.
     */
    private function persistPendingEntities(): void
    {
        $persistEntity = fn(Entity $entity) => $this->persistEntity($entity);
        if (true === $this->lifecycle()->isActive()) {
            $this->lifecycle()->persistBatch($persistEntity);

            return;
        }

        // Keep snapshots until the complete batch succeeds, not merely until an
        // individual relationship releases its savepoint.
        foreach ($this->storage as $entity) {
            if (EntityStorage::STATUS_NONE === $this->getStatus($entity)) {
                continue;
            }

            if (true === $entity->getRelated()->hasLifecyclePolicy()) {
                $this->lifecycle()->transaction(
                    $entity,
                    fn() => $this->lifecycle()->persistBatch($persistEntity),
                );

                return;
            }
        }

        $this->connections->transaction(function (): void {
            /** @var Entity $entity */
            foreach ($this->storage as $entity) {
                $this->persistEntity($entity);
            }
        });
    }

    /**
     * Persist an entity.
     *
     * @param Entity $entity
     *
     * @throws OrmException
     */
    private function persistEntity(Entity $entity): void
    {
        if (false === $this->storage->contains($entity)) {
            return;
        }
        $id = spl_object_id($entity);
        if (isset($this->persisting[$id])) {
            return;
        }
        $this->persisting[$id] = true;
        try {
            $this->doPersistEntity($entity);
        } finally {
            unset($this->persisting[$id]);
        }
    }

    private function doPersistEntity(Entity $entity): void
    {
        $status = $this->storage[$entity];

        // Nothing to do
        if ($status === EntityStorage::STATUS_NONE) {
            return;
        }

        // Get mapper of entity
        $mapper = $this->getMapper($entity);

        switch ($status) {
            case EntityStorage::STATUS_TO_DELETE:
                /** @var Event\EntityBeforeDeleteEvent $event */
                $event = $this->eventDispatcher->dispatch(new EntityBeforeDeleteEvent($entity));

                if (!$event->isPropagationStopped()) {
                    $mapper->deleteEntity($entity);

                    $this->storage->detach($entity);

                    $this->eventDispatcher->dispatch(new EntityAfterDeleteEvent($entity));
                }
                break;
            case EntityStorage::STATUS_TO_INSERT:
                /** @var Event\EntityBeforeDeleteEvent $event */
                $event = $this->eventDispatcher->dispatch(new EntityBeforeSaveEvent($entity));

                if (!$event->isPropagationStopped()) {
                    $mapper->insertEntity($entity);

                    $this->storage->attach($entity, EntityStorage::STATUS_NONE);

                    $this->eventDispatcher->dispatch(new EntityAfterSaveEvent($entity));
                }
                break;
            case EntityStorage::STATUS_TO_UPDATE:
                /** @var Event\EntityBeforeDeleteEvent $event */
                $event = $this->eventDispatcher->dispatch(new EntityBeforeSaveEvent($entity, true));

                if (!$event->isPropagationStopped()) {
                    $mapper->updateEntity($entity);

                    $this->storage->attach($entity, EntityStorage::STATUS_NONE);

                    $this->eventDispatcher->dispatch(new EntityAfterSaveEvent($entity, true));
                }
                break;
        }
    }
}
