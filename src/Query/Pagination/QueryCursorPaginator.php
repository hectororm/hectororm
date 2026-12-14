<?php

/*
 * This file is part of Hector ORM.
 *
 * @license   https://opensource.org/licenses/MIT MIT License
 * @copyright 2026 Ronan GIRON
 * @author    Ronan GIRON <https://github.com/ElGigi>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code, to the root.
 */

declare(strict_types=1);

namespace Hector\Query\Pagination;

use Hector\Pagination\CursorPagination;
use Hector\Pagination\Request\CursorPaginationRequest;
use Hector\Pagination\Request\PaginationRequestInterface;
use Hector\Query\QueryBuilder;
use Hector\Query\Statement\Quoted;
use InvalidArgumentException;

/**
 * Keyset (cursor) pagination.
 *
 * Pages are seeked with `WHERE` conditions built from the query's `ORDER BY`
 * columns instead of an SQL `OFFSET`, which is efficient on large, indexed
 * data sets.
 *
 * Requirements and limitations:
 * - The query MUST have an `ORDER BY` clause, and it must define a TOTAL order:
 *   the columns must be unique together (e.g. a unique column, or a non-unique
 *   column followed by the primary key as a tie-breaker). Ordering by a
 *   non-unique column alone silently skips or duplicates rows across pages.
 * - Ordered columns must not contain NULL values.
 * - Columns whose sort order differs from their bound-parameter comparison are
 *   NOT supported. The most common case is a MySQL `ENUM`: `ORDER BY enum_col`
 *   sorts by the ENUM's declaration index, while `WHERE enum_col > :value`
 *   (bound as a string) compares lexicographically, so the two disagree and
 *   rows are skipped. Order by a plain unique column (e.g. the primary key)
 *   instead.
 * - Ordering expressions are not supported as cursor keys; only plain column
 *   references are usable (see {@see self::extractOrderColumns()}).
 *
 * @template T of array
 * @extends AbstractQueryPaginator<T>
 */
class QueryCursorPaginator extends AbstractQueryPaginator
{
    /**
     * @inheritDoc
     */
    public function paginate(PaginationRequestInterface $request): CursorPagination
    {
        if (!$request instanceof CursorPaginationRequest) {
            throw new InvalidArgumentException(
                sprintf('Expected %s, got %s', CursorPaginationRequest::class, $request::class)
            );
        }

        return $this->cursorPaginate($request);
    }

    /**
     * @return CursorPagination<T>
     */
    protected function cursorPaginate(CursorPaginationRequest $request): CursorPagination
    {
        $orderColumns = $this->extractOrderColumns();

        if (empty($orderColumns)) {
            throw new InvalidArgumentException(
                'Cursor pagination requires at least one ORDER BY clause'
            );
        }

        // Read user-defined bounds before cloning
        $bounds = $this->getBuilderBounds();

        $countBuilder = $this->withTotal ? $this->cloneBuilder() : null;
        $builder = $this->cloneBuilder();
        $position = $request->getPosition();
        $isBackward = $request->isBackward();

        if (null !== $position && !$this->isPositionValid($orderColumns, $position)) {
            $position = null;
        }

        // For backward navigation without a valid position, fallback to forward first page
        if ($isBackward && null === $position) {
            $isBackward = false;
        }

        if (null !== $position) {
            if ($isBackward) {
                // Backward: reverse operators to seek in opposite direction
                $this->applyCursorConditions($builder, $orderColumns, $position, reverse: true);
                // Reverse ORDER BY to get nearest items before cursor
                $this->reverseOrderBy($builder, $orderColumns);
            } else {
                $this->applyCursorConditions($builder, $orderColumns, $position);
            }
        }

        // Apply user-defined offset only on the first page (no cursor position).
        // Once a cursor position is set, WHERE conditions handle navigation
        // and adding an SQL OFFSET would skip results incorrectly.
        // When a position is set, explicitly reset offset to 0 to clear
        // any inherited offset from the cloned builder.
        $items = $this->fetchItems(
            $builder->limit(
                $request->getLimit() + 1,
                null === $position ? $bounds->getOffset() : 0,
            )
        );

        $hasMore = count($items) > $request->getLimit();
        if ($hasMore) {
            array_pop($items);
        }

        // For backward navigation, re-sort items in original order
        if ($isBackward) {
            $items = array_reverse($items);
        }

        $nextPosition = null;
        $previousPosition = null;

        if (!empty($items)) {
            if ($isBackward) {
                // Going backward: there are always more items forward (we came from there)
                $nextPosition = $this->extractCursorPosition(end($items), $orderColumns);
                // There is a previous page only if we got more items than requested
                if ($hasMore) {
                    $previousPosition = $this->extractCursorPosition(reset($items), $orderColumns);
                }
            } else {
                if ($hasMore) {
                    $nextPosition = $this->extractCursorPosition(end($items), $orderColumns);
                }
                if (null !== $position) {
                    $previousPosition = $this->extractCursorPosition(reset($items), $orderColumns);
                }
            }
        }

        return new CursorPagination(
            items: $items,
            perPage: $request->getLimit(),
            nextPosition: $nextPosition,
            previousPosition: $previousPosition,
            total: $this->withTotal
                ? fn(): int => $this->boundTotal($this->fetchTotal($countBuilder), $bounds)
                : null,
        );
    }

    /**
     * Extract order columns from builder.
     *
     * Only string column references are usable as cursor keys (they must be
     * normalisable and materialised in the result set). Statement-based column
     * references (e.g. Quoted) and expressions are filtered out.
     *
     * @return array<array{column: string, order: string}>
     */
    protected function extractOrderColumns(): array
    {
        return array_values(array_filter(
            $this->extractColumnOrderItems($this->builder->order),
            fn(array $item): bool => is_string($item['column']),
        ));
    }

    /**
     * Apply cursor conditions to builder.
     *
     * @param array<array{column: string, order: string}> $orderColumns
     * @param array<string, mixed> $position
     * @param bool $reverse Reverse operators (for backward navigation)
     */
    protected function applyCursorConditions(
        QueryBuilder $builder,
        array $orderColumns,
        array $position,
        bool $reverse = false,
    ): void {
        $normalizeColumnKey = fn(Quoted|string $column): string => $this->getOrderColumnKey($column);
        $builder->where(function ($where) use ($normalizeColumnKey, $orderColumns, $position, $reverse): void {
            foreach ($orderColumns as $i => $orderItem) {
                $column = $orderItem['column'];
                $columnKey = $normalizeColumnKey($column);
                $isDesc = $orderItem['order'] === 'DESC';
                $operator = ($isDesc xor $reverse) ? '<' : '>';
                $value = $position[$columnKey];

                $where->orWhere(function ($w) use (
                    $normalizeColumnKey,
                    $orderColumns,
                    $position,
                    $i,
                    $column,
                    $operator,
                    $value
                ): void {
                    for ($j = 0; $j < $i; $j++) {
                        $prevKey = $normalizeColumnKey($orderColumns[$j]['column']);
                        $w->where($orderColumns[$j]['column'], '=', $position[$prevKey]);
                    }
                    $w->where($column, $operator, $value);
                });
            }
        });
    }

    /**
     * Reverse ORDER BY on builder for backward navigation.
     *
     * @param QueryBuilder $builder
     * @param array<array{column: string, order: string}> $orderColumns
     */
    protected function reverseOrderBy(QueryBuilder $builder, array $orderColumns): void
    {
        $builder->resetOrder();

        foreach ($orderColumns as $orderItem) {
            $builder->orderBy(
                $orderItem['column'],
                $orderItem['order'] === 'DESC' ? 'ASC' : 'DESC',
            );
        }
    }

    /**
     * Extract cursor position from item.
     *
     * @param array|object $item
     * @param array<array{column: string, order: string}> $orderColumns
     *
     * @return array<string, mixed>
     */
    protected function extractCursorPosition(array|object $item, array $orderColumns): array
    {
        $position = [];

        foreach ($orderColumns as $orderItem) {
            $key = $this->getOrderColumnKey($orderItem['column']);
            $position[$key] = is_array($item)
                ? ($item[$key] ?? null)
                : ($item->$key ?? null);
        }

        return $position;
    }

    /**
     * Validate cursor position against order columns.
     *
     * @param array<array{column: string, order: string}> $orderColumns
     * @param array<string, mixed> $position
     */
    protected function isPositionValid(array $orderColumns, array $position): bool
    {
        foreach ($orderColumns as $orderItem) {
            $key = $this->getOrderColumnKey($orderItem['column']);

            if (!array_key_exists($key, $position)) {
                return false;
            }

            $value = $position[$key];

            if (null !== $value && !is_scalar($value)) {
                return false;
            }
        }

        return true;
    }
}
