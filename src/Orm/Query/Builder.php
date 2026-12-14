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

namespace Hector\Orm\Query;

use Hector\Connection\Bind\BindParamList;
use Hector\Orm\Collection\Collection;
use Hector\Orm\Collection\LazyCollection;
use Hector\Orm\Entity\Entity;
use Hector\Orm\Entity\ReflectionEntity;
use Hector\Orm\Exception\MapperException;
use Hector\Orm\Exception\NotFoundException;
use Hector\Orm\Exception\OrmException;
use Hector\Orm\Orm;
use Hector\Orm\Pagination\BuilderCursorPaginator;
use Hector\Orm\Pagination\BuilderOffsetPaginator;
use Hector\Orm\Pagination\BuilderRangePaginator;
use Hector\Orm\Query\Component\Conditions;
use Hector\Orm\Query\Component\DefaultOrder;
use Hector\Orm\Query\Component\SelectOrder;
use Hector\Pagination\PaginationInterface;
use Hector\Pagination\Request\CursorPaginationRequest;
use Hector\Pagination\Request\OffsetPaginationRequest;
use Hector\Pagination\Request\PaginationRequestInterface;
use Hector\Pagination\Request\RangePaginationRequest;
use Hector\Query\Component\Order;
use Hector\Query\QueryBuilder;
use Hector\Query\Select;
use Hector\Query\Statement\Quoted;
use Hector\Query\Statement\Row;
use Hector\Query\Statement\SqlFunction;
use Hector\Query\StatementInterface;
use Hector\Schema\Column;
use InvalidArgumentException;

/**
 * Query builder for a specific entity.
 *
 * @template T of Entity
 * @extends QueryBuilder<T>
 */
class Builder extends QueryBuilder
{
    public const FROM_ALIAS = 'main';

    /** @var ReflectionEntity<T> Reflection of the target entity. */
    private ReflectionEntity $entityReflection;
    /** @var array<string,mixed> Relations to eager‑load. */
    public array $with = [];
    /** Whether the select list still holds the entity columns (other columns may have been added). */
    private bool $entityColumns = false;

    /**
     * EntityQuery constructor.
     *
     * @param class-string<T> $entityClass Fully qualified entity class name.
     *
     * @throws OrmException
     */
    public function __construct(private string $entityClass)
    {
        $this->entityReflection = ReflectionEntity::get($this->entityClass);
        parent::__construct(Orm::get()->getConnection($this->entityReflection->connection));
    }

    /**
     * Get the entity class name.
     *
     * @return class-string<T>
     */
    public function getEntityClass(): string
    {
        return $this->entityClass;
    }

    protected function makeSelect(): Select
    {
        $select = parent::makeSelect();
        // The components belong to the clone made by the parent, on which closures are rendered.
        $select->order = new SelectOrder($select->order->builder);

        return $select;
    }

    /**
     * Order of a SELECT: the explicit order, else the default order of the entity, which only applies as long as
     * the query still selects the entity columns and is not grouped.
     *
     * A default order already evaluated is returned as is, even empty.
     *
     * @internal
     */
    public function getSelectOrder(): Order
    {
        if (0 !== count($this->order) || $this->order instanceof DefaultOrder) {
            return $this->order;
        }

        $order = new DefaultOrder($this);
        if (false === $this->entityColumns || 0 !== count($this->group)) {
            return $order;
        }

        foreach ($this->entityReflection->getOrderBy() as [$column, $direction]) {
            $order->orderBy(new Quoted(static::FROM_ALIAS . '.' . $column), $direction);
        }

        return $order;
    }

    /**
     * @inheritDoc
     * @throws OrmException
     */
    public function reset(): static
    {
        parent::reset();
        $this->resetEntityColumns();

        return $this;
    }

    /**
     * @inheritDoc
     * @throws OrmException
     */
    public function resetFrom(): static
    {
        parent::resetFrom();

        $table = $this->entityReflection->getTable();
        $this->from(new Quoted($table->getFullName()), static::FROM_ALIAS);

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function resetWhere(): static
    {
        $this->where = new Conditions($this, $this->entityReflection);

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function resetColumns(): static
    {
        $this->entityColumns = false;

        return parent::resetColumns();
    }

    /**
     * Reset entity columns (select list) to the default set.
     *
     * @return static
     * @throws OrmException
     */
    public function resetEntityColumns(): static
    {
        $this->resetColumns();
        $this->entityColumns = true;
        $table = $this->entityReflection->getTable();

        // Entity columns
        /** @var Column $column */
        foreach ($table->getColumns() as $column) {
            $type = $this->entityReflection->getType($column->getName());

            if (null !== ($sqlFunction = $type->fromSchemaFunction())) {
                $this->column(
                    new SqlFunction($sqlFunction, new Quoted(static::FROM_ALIAS . '.' . $column->getName())),
                    $column->getName()
                );
                continue;
            }

            $this->column(new Quoted(static::FROM_ALIAS . '.' . $column->getName()));
        }

        return $this;
    }

    /**
     * Define eager‑loaded relations.
     *
     * @param array<string,mixed> $with List of relations to load.
     *
     * @return static
     */
    public function with(array $with): static
    {
        $this->with = $with;

        return $this;
    }

    /**
     * Add a pivot column to the SELECT list.
     *
     * @param string $column Column name in the pivot table.
     * @param string $alias Alias to use for the column.
     *
     * @return static
     * @internal
     *
     */
    public function withPivotColumn(StatementInterface|string $column, string $alias): static
    {
        $this->column($column, $alias);

        return $this;
    }

    /**
     * Retrieve a single entity at the given offset.
     *
     * @param int $offset Zero‑based offset (default 0).
     *
     * @return T|null
     * @throws OrmException
     */
    public function get(int $offset = 0): ?Entity
    {
        $this->limit(1, $offset);

        return $this->entityReflection->getMapper()->fetchOneWithBuilder($this);
    }

    /**
     * Retrieve a single entity at the given offset or throw if none found.
     *
     * @param int $offset Zero‑based offset (default 0).
     *
     * @return T
     * @throws NotFoundException if no entity found
     * @throws OrmException
     */
    public function getOrFail(int $offset = 0): Entity
    {
        $entity = $this->get($offset);

        if (null === $entity) {
            throw new NotFoundException();
        }

        return $entity;
    }

    /**
     * Retrieve a single entity at the given offset or create a new one.
     *
     * @param int $offset Zero‑based offset (default 0).
     * @param array $initialData Optional data to hydrate the new entity.
     *
     * @return T
     * @throws OrmException
     */
    public function getOrNew(int $offset = 0, array $initialData = []): Entity
    {
        $entity = $this->get($offset);

        if (null === $entity) {
            $entity = $this->entityReflection->newInstance();
            $this->entityReflection->getMapper()->hydrateEntity($entity, $initialData);
        }

        return $entity;
    }

    /**
     * Build the WHERE clause for a primary‑key lookup.
     *
     * @param mixed ...$primaryValues Primary key values (single or composite).
     *
     * @return void
     * @throws MapperException If the entity has no primary key or the supplied
     *                         values do not match the key definition.
     */
    private function findQuery(mixed ...$primaryValues): void
    {
        $table = $this->entityReflection->getTable();
        $primaryIndex = $this->entityReflection->getPrimaryIndex();
        if (null === $primaryIndex) {
            throw new MapperException(sprintf('No primary key on "%s" table', $table->getFullName()));
        }

        $primaryColumns = array_map(
            fn(string $name): Quoted => new Quoted(static::FROM_ALIAS . '.' . $name),
            $primaryIndex->getColumnsName()
        );
        $nbColumns = count($primaryColumns);

        foreach ($primaryValues as &$primaryValue) {
            $primaryValue = (array)$primaryValue;

            if ($nbColumns !== ($nbCurrent = count($primaryValue))) {
                throw new MapperException(
                    sprintf(
                        'Primary key for "%s" entity contains %d column(s), %d given',
                        $this->entityReflection->class,
                        $nbColumns,
                        $nbCurrent
                    )
                );
            }
        }

        $this->whereIn(new Row(...$primaryColumns), $primaryValues);
    }

    /**
     * Find one or many entities by primary key.
     *
     * @param mixed ...$primaryValues Primary key values.
     *
     * @return T|Collection<T>|null
     * @throws OrmException
     */
    public function find(mixed ...$primaryValues): Entity|Collection|null
    {
        $this->findQuery(...$primaryValues);

        if (count($primaryValues) === 1) {
            return $this->get();
        }

        return $this->all();
    }

    /**
     * Find a collection of entities by primary key(s).
     *
     * @param mixed ...$primaryValues Primary key values.
     *
     * @return Collection<T>
     * @throws OrmException
     */
    public function findAll(mixed ...$primaryValues): Collection
    {
        $this->findQuery(...$primaryValues);

        return $this->all();
    }

    /**
     * Find one or many entities by primary key, throwing if none found.
     *
     * @param mixed ...$primaryValues Primary key values.
     *
     * @return T|Collection<T>
     * @throws OrmException
     */
    public function findOrFail(mixed ...$primaryValues): Entity|Collection
    {
        $result = $this->find(...$primaryValues);

        // `find()` returns null (nothing found), an Entity, or a Collection.
        // `empty()` cannot detect an empty Collection (always false on an object),
        // so the count is checked explicitly.
        $found = match (true) {
            null === $result => false,
            $result instanceof Collection => false === $result->isEmpty(),
            default => true,
        };

        if (false === $found) {
            throw new NotFoundException();
        }

        return $result;
    }

    /**
     * Find an entity by primary key or create a new one if none exists.
     *
     * @param mixed $primaryValue Primary key value.
     * @param array $initialData Optional data for the new entity.
     *
     * @return T
     * @throws OrmException
     */
    public function findOrNew(mixed $primaryValue, array $initialData = []): Entity
    {
        $entity = $this->find($primaryValue);

        if (null === $entity) {
            $entity = $this->entityReflection->newInstance();
            $this->entityReflection->getMapper()->hydrateEntity($entity, $initialData);
        }

        return $entity;
    }

    /**
     * Retrieve all matching entities.
     *
     * @return Collection<T>
     * @throws OrmException
     */
    public function all(): Collection
    {
        return $this->entityReflection->getMapper()->fetchAllWithBuilder($this);
    }

    /**
     * Iterate over the result set lazily.
     *
     * Rows are fetched as the iteration advances: the result stays active on the connection until the
     * collection is exhausted or released. Meanwhile, with unbuffered MySQL queries, any other query on
     * that connection fails; on SQLite, rows written through that connection may or may not be returned.
     * Use all() to read the whole result first.
     *
     * @return LazyCollection<T>
     * @throws OrmException
     */
    public function yield(): LazyCollection
    {
        return $this->entityReflection->getMapper()->yieldWithBuilder($this);
    }

    /**
     * Process results in chunks.
     *
     * In lazy mode, the callback runs while the result of yield() is active on the connection, with the
     * same constraints. With unbuffered MySQL queries, a callback that queries that connection (e.g. with
     * Collection::load()) fails: use lazy: false or chunkPaginate(), which read each chunk entirely
     * before calling the callback.
     *
     * @param int $limit Number of rows per chunk.
     * @param callable $callback Function to call for each chunk (receives a Collection<T>).
     * @param bool $lazy If true, use the lazy generator; otherwise fetch each chunk eagerly.
     *
     * @return void
     * @throws OrmException
     */
    public function chunk(int $limit, callable $callback, bool $lazy = true): void
    {
        if (true === $lazy) {
            foreach ($this->yield()->chunk($limit)->map($callback) as $item) {
            }
            return;
        }

        $initialOffset = $this->limit->getOffset() ?? 0;
        $maxRows = $this->limit->getLimit();

        $offset = 0;
        do {
            $chunkSize = $limit;
            if (null !== $maxRows) {
                $remaining = $maxRows - $offset;
                if ($remaining <= 0) {
                    break;
                }
                $chunkSize = min($limit, $remaining);
            }

            $this->limit($chunkSize, $initialOffset + $offset);
            $collection = $this->all();

            if (false === $collection->isEmpty()) {
                $callback($collection);
                $offset += $collection->count();
            }
        } while (false === $collection->isEmpty() && (null === $maxRows || $offset < $maxRows));
    }

    /**
     * Process paginated results in chunks.
     *
     * Iterates through all pages by calling `paginate()` repeatedly,
     * advancing via `$pagination->createNavigator()->getNextRequest()`.
     * The callback receives a `Collection<T>` of entities first, then the
     * full `PaginationInterface` (for access to `getTotal()` and friends).
     * Returning `false` stops iteration early.
     *
     * Each page is read entirely before the callback runs, so the callback can query the same
     * connection, including with unbuffered MySQL queries.
     *
     * The builder's `limit()` is honored as a global bound across pages
     * (see `QueryBuilder::doChunkPaginate()`).
     *
     * @param PaginationRequestInterface $request Initial pagination request.
     * @param callable $callback Callback `function (Collection<T> $items, PaginationInterface $pagination)`. Return false to stop.
     * @param bool $withTotal Whether to include total count in each page.
     * @param bool $optimized Use optimized subquery fetch to avoid JOIN row duplication.
     *
     * @return void
     * @throws OrmException
     */
    public function chunkPaginate(
        PaginationRequestInterface $request,
        callable $callback,
        bool $withTotal = false,
        bool $optimized = false,
    ): void {
        $this->doChunkPaginate(
            $request,
            $callback,
            fn(PaginationRequestInterface $r): PaginationInterface => $this->paginate($r, $withTotal, $optimized),
        );
    }

    /**
     * @inheritDoc
     *
     * Wraps the page items in a `Hector\Orm\Collection\Collection`,
     * giving the chunk callback access to ORM helpers such as `load()`.
     *
     * @return Collection<T>
     */
    protected function wrapPaginationItems(PaginationInterface $pagination): Collection
    {
        return new Collection($pagination->getArrayCopy());
    }

    /**
     * Order a SELECT of this builder is rendered with.
     *
     * It is only known once the WHERE clause is rendered, as a condition closure can still order the query.
     */
    private function renderSelectOrder(): Order
    {
        $select = $this->makeSelect();
        $select->getStatement(new BindParamList(), $this->connection->getDriverInfo());
        /** @var SelectOrder $order */
        $order = $select->order;

        return $order->resolve();
    }

    /**
     * Paginate results (auto-detection based on request type).
     *
     * When `$optimized` is true, pagination uses a subquery to select distinct
     * primary keys first, then loads full entities. This prevents row
     * duplication caused by JOINs from affecting the per-page count.
     *
     * @template P of PaginationInterface
     *
     * @param PaginationRequestInterface $request
     * @param bool $withTotal
     * @param bool $optimized
     *
     * @return P
     */
    public function paginate(
        PaginationRequestInterface $request,
        bool $withTotal = false,
        bool $optimized = false,
    ): PaginationInterface {
        $builder = $this;
        if (
            (true === $optimized || $request instanceof CursorPaginationRequest)
            && [] !== $this->entityReflection->getOrderBy()
        ) {
            // Both paths read the order before rendering the query: give them the order the SELECT really has.
            // Entities without a default order keep paginating the builder as is.
            $builder = clone $this;
            $builder->order = clone $this->renderSelectOrder();
            $builder->order->builder = $builder;
        }

        $queryPaginator = match (true) {
            $request instanceof CursorPaginationRequest => new BuilderCursorPaginator($builder, $withTotal, $optimized),
            $request instanceof RangePaginationRequest => new BuilderRangePaginator($builder, $withTotal, $optimized),
            $request instanceof OffsetPaginationRequest => new BuilderOffsetPaginator($builder, $withTotal, $optimized),
            default => throw new InvalidArgumentException(sprintf(
                'Unsupported pagination request type: %s',
                $request::class
            )),
        };

        return $queryPaginator->paginate($request);
    }
}
