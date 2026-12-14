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

namespace Hector\Query;

use Generator;
use Hector\Connection\Bind\BindParamList;
use Hector\Connection\Connection;
use Hector\Connection\Driver\DriverInfo;
use Hector\Pagination\CursorPagination;
use Hector\Pagination\OffsetPagination;
use Hector\Pagination\PaginationInterface;
use Hector\Pagination\RangePagination;
use Hector\Pagination\Request\CursorPaginationRequest;
use Hector\Pagination\Request\OffsetPaginationRequest;
use Hector\Pagination\Request\PaginationRequestInterface;
use Hector\Pagination\Request\RangePaginationRequest;
use Hector\Query\Clause\BindParams;
use Hector\Query\Clause\Columns;
use Hector\Query\Clause\From;
use Hector\Query\Clause\Group;
use Hector\Query\Clause\Having;
use Hector\Query\Clause\Join;
use Hector\Query\Clause\Limit;
use Hector\Query\Clause\Lock;
use Hector\Query\Clause\Order;
use Hector\Query\Clause\Where;
use Hector\Query\Pagination\QueryCursorPaginator;
use Hector\Query\Pagination\QueryOffsetPaginator;
use Hector\Query\Pagination\QueryRangePaginator;
use Hector\Query\Statement\Exists;
use InvalidArgumentException;
use RuntimeException;


class QueryBuilder implements CompoundStatementInterface
{
    use BindParams;
    use Columns;
    use From;
    use Join;
    use Where;
    use Group;
    use Having;
    use Order;
    use Limit;
    use Lock;

    protected bool $distinct = false;
    protected bool $ignore = false;

    /**
     * QueryBuilder constructor.
     *
     * @param Connection $connection
     */
    public function __construct(protected Connection $connection)
    {
        $this->reset();
    }

    /**
     * __clone() magic method.
     */
    public function __clone(): void
    {
        $this->binds = clone $this->binds;
        $this->columns = clone $this->columns;
        $this->from = clone $this->from;
        $this->join = clone $this->join;
        $this->where = clone $this->where;
        $this->group = clone $this->group;
        $this->having = clone $this->having;
        $this->order = clone $this->order;
        $this->limit = clone $this->limit;
        $this->lock = clone $this->lock;

        $this->columns->builder = $this;
        $this->from->builder = $this;
        $this->join->builder = $this;
        $this->where->builder = $this;
        $this->group->builder = $this;
        $this->having->builder = $this;
        $this->order->builder = $this;
        $this->limit->builder = $this;
        $this->lock->builder = $this;
    }

    /**
     * Reset.
     *
     * @return static
     */
    public function reset(): static
    {
        $this
            ->resetBindParams()
            ->resetColumns()
            ->resetFrom()
            ->resetJoin()
            ->resetWhere()
            ->resetGroup()
            ->resetHaving()
            ->resetOrder()
            ->resetLimit()
            ->resetLock();
        $this->distinct = false;
        $this->ignore = false;

        return $this;
    }

    /**
     * Distinct result.
     *
     * @param bool $distinct
     *
     * @return static
     */
    public function distinct(bool $distinct = true): static
    {
        $this->distinct = $distinct;

        return $this;
    }

    /**
     * Ignore duplicates.
     *
     * @param bool $ignore
     *
     * @return static
     */
    public function ignore(bool $ignore = true): static
    {
        $this->ignore = $ignore;

        return $this;
    }

    /**
     * Select table.
     *
     * @param StatementInterface|string $table
     * @param string|null $alias
     *
     * @return static
     */
    public function select(StatementInterface|string $table, ?string $alias = null): static
    {
        $this->from($table, $alias);

        return $this;
    }

    ///////////////////////
    /// STATEMENT MAKER ///
    ///////////////////////

    /**
     * Make select.
     *
     * @return Select
     */
    protected function makeSelect(): Select
    {
        $queryBuilder = clone $this;

        $select = new Select($this->getBindParams());
        $select->distinct(fn(): bool => $queryBuilder->distinct);
        $select->columns = $queryBuilder->columns;
        $select->from = $queryBuilder->from;
        $select->join = $queryBuilder->join;
        $select->where = $queryBuilder->where;
        $select->group = $queryBuilder->group;
        $select->having = $queryBuilder->having;
        $select->order = $queryBuilder->order;
        $select->limit = $queryBuilder->limit;

        return $select;
    }

    /**
     * Male count.
     *
     * @return Select
     */
    protected function makeCount(): Select
    {
        $select = $this->makeSelect();
        $count =
            (new Select())
                ->column('COUNT(*)', '`count`')
                ->from(
                    $select
                        ->resetLimit()
                        ->resetOrder(),
                    'countable'
                );

        if (count($this->having) == 0) {
            if (false === $this->distinct) {
                $select->resetColumns()->column('1');
            }
        }

        return $count;
    }

    /**
     * Make exists.
     *
     * @return Select
     */
    protected function makeExists(): Select
    {
        $select = new Select();
        $select->column(
            new Exists(
                $this
                    ->makeSelect()
                    ->resetColumns()
                    ->column('1')
            ),
            '`exists`'
        );

        return $select;
    }

    /**
     * Make insert.
     *
     * @return Insert
     */
    protected function makeInsert(): Insert
    {
        $queryBuilder = clone $this;

        $insert = new Insert($this->getBindParams());
        $insert->ignore(fn(): bool => $queryBuilder->ignore);
        $insert->from = clone $this->from;
        $insert->from->useAlias(false);

        return $insert;
    }

    /**
     * Make upsert.
     *
     * @return Upsert
     */
    protected function makeUpsert(): Upsert
    {
        $upsert = new Upsert($this->getBindParams());
        $upsert->from = clone $this->from;
        $upsert->from->useAlias(false);

        return $upsert;
    }

    /**
     * Make update.
     *
     * @return Update
     */
    protected function makeUpdate(): Update
    {
        $update = new Update($this->getBindParams());
        $update->from = clone $this->from;
        $update->where = clone $this->where;
        $update->order = clone $this->order;
        $update->limit = clone $this->limit;

        return $update;
    }

    /**
     * Make delete.
     *
     * @return Delete
     */
    protected function makeDelete(): Delete
    {
        $delete = new Delete($this->getBindParams());
        $delete->from = clone $this->from;
        $delete->from->useAlias(false);
        $delete->where = clone $this->where;
        $delete->order = clone $this->order;
        $delete->limit = clone $this->limit;

        return $delete;
    }

    //////////////////////////
    /// EXECUTE STATEMENTS ///
    //////////////////////////

    /**
     * Fetch one.
     *
     * Rows are locked when requested with forUpdate().
     *
     * @param bool $lock Deprecated, use forUpdate() instead: lock for update
     * @param bool|null $skipLocked Deprecated, use forUpdate() instead: skip rows already locked instead of waiting
     *                              for them (if supported by driver); null behaves as true
     *
     * @return array|null
     */
    public function fetchOne(bool $lock = false, ?bool $skipLocked = null): ?array
    {
        $select = $this->makeSelect();
        $driverInfo = $this->connection->getDriverInfo();

        $binds = new BindParamList();
        $statement = $this->applyLock($select->getStatement($binds, $driverInfo), $lock, $skipLocked);

        return $this->connection->fetchOne($statement, $binds->getArrayCopy());
    }

    /**
     * Yield rows as they are fetched from PDO.
     * With unbuffered MySQL queries, exhaust or release the generator before reusing the connection.
     * On SQLite, rows written through the same connection during the iteration may or may not be yielded.
     *
     * Rows are locked when requested with forUpdate().
     *
     * @param bool $lock Deprecated, use forUpdate() instead: lock for update
     * @param bool|null $skipLocked Deprecated, use forUpdate() instead: skip rows already locked instead of waiting
     *                              for them (if supported by driver); null behaves as true
     *
     * @return Generator<array>
     */
    public function fetchAll(bool $lock = false, ?bool $skipLocked = null): Generator
    {
        $select = $this->makeSelect();
        $driverInfo = $this->connection->getDriverInfo();

        $binds = new BindParamList();
        $statement = $this->applyLock($select->getStatement($binds, $driverInfo), $lock, $skipLocked);

        yield from $this->connection->yieldAll($statement, $binds);
    }

    /**
     * Yield the selected column as rows are fetched from PDO.
     * With unbuffered MySQL queries, exhaust or release the generator before reusing the connection.
     * On SQLite, rows written through the same connection during the iteration may or may not be yielded.
     *
     * Rows are locked when requested with forUpdate().
     *
     * @param int $column
     * @param bool $lock Deprecated, use forUpdate() instead: lock for update
     * @param bool|null $skipLocked Deprecated, use forUpdate() instead: skip rows already locked instead of waiting
     *                              for them (if supported by driver); null behaves as true
     *
     * @return Generator<mixed>
     */
    public function fetchColumn(int $column = 0, bool $lock = false, ?bool $skipLocked = null): Generator
    {
        $select = $this->makeSelect();
        $driverInfo = $this->connection->getDriverInfo();

        $binds = new BindParamList();
        $statement = $this->applyLock($select->getStatement($binds, $driverInfo), $lock, $skipLocked);

        yield from $this->connection->yieldColumn($statement, $binds, $column);
    }

    /**
     * Append the lock clause to a fetch statement.
     *
     * The lock only applies to the top-level SELECT of fetch methods, never to count, exists or sub statements.
     * The deprecated $lock parameter of fetch methods takes precedence over the builder lock.
     *
     * @param string $statement
     * @param bool $lock
     * @param bool|null $skipLocked
     *
     * @return string
     */
    private function applyLock(string $statement, bool $lock, ?bool $skipLocked): string
    {
        if (true === $lock) {
            return $this->addLockForUpdate($statement, $skipLocked);
        }

        $clause = $this->lock->getStatement(new BindParamList(), $this->connection->getDriverInfo());

        if (null === $clause) {
            return $statement;
        }

        return $statement . ' ' . $clause;
    }

    /**
     * Add lock on statement.
     *
     * @param string $statement
     * @param bool|null $skipLocked Skip rows already locked instead of waiting for them (if supported by driver);
     *                             null behaves as true
     *
     * @return string
     * @deprecated since 1.7, use forUpdate() instead; will be removed in 2.0
     */
    protected function addLockForUpdate(string $statement, ?bool $skipLocked = null): string
    {
        trigger_error(
            'Locking rows with the $lock parameter of fetchOne()/fetchAll()/fetchColumn() is deprecated ' .
            'and will be removed in 2.0, use forUpdate() instead.',
            E_USER_DEPRECATED
        );

        $lock = new Component\Lock($this);
        $lock->setLock(Component\Lock::FOR_UPDATE, $skipLocked ?? true);
        $clause = $lock->getStatement(new BindParamList(), $this->connection->getDriverInfo());

        if (null === $clause) {
            return $statement;
        }

        return $statement . ' ' . $clause;
    }

    /**
     * Count.
     *
     * @return int
     */
    public function count(): int
    {
        $select = $this->makeCount();
        $driverInfo = $this->connection->getDriverInfo();

        $binds = new BindParamList();
        $statement = $select->getStatement($binds, $driverInfo);
        $result = $this->connection->fetchOne($statement, $binds->getArrayCopy());

        if (null === $result) {
            return 0;
        }

        return (int)$result['count'];
    }

    /**
     * Exists?
     *
     * @return bool
     */
    public function exists(): bool
    {
        $driverInfo = $this->connection->getDriverInfo();
        $binds = new BindParamList();
        $statement = $this->makeExists()->getStatement($binds, $driverInfo);

        $result = $this->connection->fetchOne($statement, $binds->getArrayCopy());

        if (null === $result) {
            return false;
        }

        return $result['exists'] == 1;
    }

    /**
     * Execute statement on connection.
     *
     * @param string $statement
     * @param BindParamList|array $input_parameters
     *
     * @return int
     */
    protected function execute(string $statement, BindParamList|array $input_parameters = []): int
    {
        return $this->connection->execute($statement, $input_parameters);
    }

    /**
     * Insert.
     *
     * @param array|StatementInterface $values
     *
     * @return int
     */
    public function insert(array|StatementInterface $values = []): int
    {
        $insert = $this->makeInsert();
        $insert->assigns($values);
        $driverInfo = $this->connection->getDriverInfo();

        $binds = new BindParamList();
        $statement = $insert->getStatement($binds, $driverInfo);

        return $this->execute($statement, $binds->getArrayCopy());
    }

    /**
     * Upsert: insert rows, and update the existing ones on a uniqueness conflict, in a single statement.
     *
     * The table must have a primary/unique index on the conflict columns. MySQL/MariaDB detect the
     * conflict on any primary/unique index of the table and do not honor the conflict columns.
     * The affected-row count is driver-specific and gives no portable inserted/updated breakdown.
     *
     * @param array $rows Rows (or a single row) of values indexed by column name, all with the same columns
     * @param string[] $uniqueBy Columns identifying a conflict
     * @param string[]|null $update Columns to update on conflict; null for all but the conflict ones,
     *                              an empty list leaves the existing rows untouched
     *
     * @return int
     * @throws InvalidArgumentException If rows or columns are invalid
     * @throws RuntimeException If the driver does not support a native upsert
     */
    public function upsert(array $rows, array $uniqueBy, ?array $update = null): int
    {
        $upsert = $this->makeUpsert();
        $upsert
            ->rows($rows)
            ->uniqueBy($uniqueBy)
            ->update($update);

        if ([] === $rows) {
            return 0;
        }

        $driverInfo = $this->connection->getDriverInfo();

        $binds = new BindParamList();
        $statement = $upsert->getStatement($binds, $driverInfo);

        return $this->execute($statement, $binds->getArrayCopy());
    }

    /**
     * Update.
     *
     * @param array $values
     *
     * @return int
     */
    public function update(array $values = []): int
    {
        $update = $this->makeUpdate();
        $update->assigns($values);
        $driverInfo = $this->connection->getDriverInfo();

        $binds = new BindParamList();
        $statement = $update->getStatement($binds, $driverInfo);

        return $this->execute($statement, $binds->getArrayCopy());
    }

    /**
     * Delete.
     *
     * @return int
     */
    public function delete(): int
    {
        $delete = $this->makeDelete();
        $driverInfo = $this->connection->getDriverInfo();

        $binds = new BindParamList();
        $statement = $delete->getStatement($binds, $driverInfo);

        return $this->execute($statement, $binds->getArrayCopy());
    }

    /**
     * @inheritDoc
     */
    public function getStatement(
        BindParamList $bindParams,
        ?DriverInfo $driverInfo = null,
    ): ?string {
        return $this->makeSelect()->getStatement($bindParams, $driverInfo);
    }

    /**
     * Process paginated results in chunks.
     *
     * Iterates through all pages by calling `paginate()` repeatedly,
     * advancing via `$pagination->createNavigator()->getNextRequest()`.
     * The callback receives the page items first, then the full
     * `PaginationInterface` (for access to `getTotal()` and friends).
     * Returning `false` from the callback stops iteration early.
     *
     * The builder's `limit()` is honored as a global bound across pages:
     * the loop tracks the cumulative fetched count and adjusts the per-page
     * size of the next request via `withPerPage()` so that no more rows
     * than `limit()` are fetched.
     *
     * @param PaginationRequestInterface $request Initial pagination request.
     * @param callable $callback Callback `function (mixed $items, PaginationInterface $pagination)`. Return false to stop.
     * @param bool $withTotal Whether to include total count in each page.
     *
     * @return void
     */
    public function chunkPaginate(
        PaginationRequestInterface $request,
        callable $callback,
        bool $withTotal = false,
    ): void {
        $this->doChunkPaginate(
            $request,
            $callback,
            fn(PaginationRequestInterface $r): PaginationInterface => $this->paginate($r, $withTotal),
        );
    }

    /**
     * Generic chunk-paginate loop shared by all builder variants.
     *
     * Subclasses pass a `$paginateFn` closure that calls their specific
     * `paginate()` method (with extra arguments such as `$optimized`)
     * and may override `wrapPaginationItems()` to customize the type of
     * `$items` passed to the callback (e.g. wrap in a Collection).
     *
     * @param PaginationRequestInterface $request
     * @param callable $callback `function (mixed $items, PaginationInterface $pagination): mixed`
     * @param callable $paginateFn `function (PaginationRequestInterface $request): PaginationInterface`
     */
    protected function doChunkPaginate(
        PaginationRequestInterface $request,
        callable $callback,
        callable $paginateFn,
    ): void {
        $maxRows = $this->limit->getLimit();
        $fetched = 0;

        do {
            if (null !== $maxRows) {
                $remaining = $maxRows - $fetched;
                if ($remaining <= 0) {
                    break;
                }
                if ($remaining < $request->getLimit()) {
                    $request = $request->withPerPage($remaining);
                }
            }

            $pagination = $paginateFn($request);

            if ($pagination->isEmpty()) {
                break;
            }

            $fetched += count($pagination);
            $items = $this->wrapPaginationItems($pagination);

            if (false === $callback($items, $pagination)) {
                break;
            }

            if (null !== $maxRows && $fetched >= $maxRows) {
                break;
            }

            $request = $pagination->createNavigator()->getNextRequest();
        } while (null !== $request);
    }

    /**
     * Wrap pagination items before passing them to the chunk callback.
     *
     * Default: returns the items as a plain array (rows). ORM builders
     * override this to return an entity Collection.
     *
     * @param PaginationInterface $pagination
     *
     * @return mixed
     */
    protected function wrapPaginationItems(PaginationInterface $pagination): mixed
    {
        return $pagination->getArrayCopy();
    }

    /**
     * Paginate results (auto-detection based on request type).
     *
     * @param PaginationRequestInterface $request
     * @param bool $withTotal
     *
     * @return PaginationInterface
     * @phpstan-return (
     *     $request is CursorPaginationRequest ? CursorPagination :
     *     ($request is RangePaginationRequest ? RangePagination : OffsetPagination)
     * )
     */
    public function paginate(PaginationRequestInterface $request, bool $withTotal = false): PaginationInterface
    {
        $queryPaginator = match (true) {
            $request instanceof CursorPaginationRequest => new QueryCursorPaginator($this, $withTotal),
            $request instanceof RangePaginationRequest => new QueryRangePaginator($this, $withTotal),
            $request instanceof OffsetPaginationRequest => new QueryOffsetPaginator($this, $withTotal),
            default => throw new InvalidArgumentException(sprintf(
                'Unsupported pagination request type: %s',
                $request::class
            )),
        };

        return $queryPaginator->paginate($request);
    }
}
