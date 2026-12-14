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

namespace Hector\Orm\Pagination;

use Closure;
use Hector\Orm\Entity\ReflectionEntity;
use Hector\Orm\Query\Builder;
use Hector\Orm\Query\Component\DefaultOrder;
use Hector\Query\Helper;
use Hector\Query\QueryBuilder;
use Hector\Query\Statement\Expression;
use Hector\Query\Statement\Quoted;
use Hector\Query\StatementInterface;

/**
 * Provides optimized pagination for ORM Builder paginators.
 *
 * When enabled, the paginator uses a derived table INNER JOIN to select
 * distinct primary keys with the original WHERE, JOINs, ORDER BY and LIMIT:
 *
 * ```sql
 * SELECT main.*
 * FROM entity AS main
 * INNER JOIN (
 *     SELECT DISTINCT main.pk FROM entity AS main
 *     JOIN … WHERE … ORDER BY … LIMIT …
 * ) AS pagination ON (main.pk = pagination.pk)
 * ORDER BY …
 * ```
 *
 * This prevents row duplication caused by JOINs from affecting the per-page count,
 * using a single SQL query.
 */
trait OptimizedFetchTrait
{
    private bool $optimized = false;

    /**
     * Fetch items using optimized derived-table pagination.
     *
     * @param QueryBuilder $builder The cloned builder with LIMIT/OFFSET/cursor already applied.
     *
     * @return array
     */
    protected function fetchItemsOptimized(QueryBuilder $builder): array
    {
        /** @var Builder $builder */
        $reflection = ReflectionEntity::get($builder->getEntityClass());
        $primaryIndex = $reflection->getPrimaryIndex();

        // No primary key: fallback to standard fetch
        if (null === $primaryIndex) {
            return $builder->all()->getArrayCopy();
        }

        $pkColumnNames = $primaryIndex->getColumnsName();

        // Both queries must share one order: evaluate the default order before the select list is replaced.
        $builder->order = $builder->getSelectOrder();

        $idsSubQuery = $this->buildDistinctIdsSubQuery($builder, $pkColumnNames);

        // Build the outer query: SELECT main.* FROM entity AS main
        // INNER JOIN (subquery) AS pagination ON (main.pk = pagination.pk)
        // ORDER BY ...
        $entityBuilder = new Builder($reflection->class);
        $entityBuilder->with = $builder->with;

        // Build ON condition: main.pk = pagination.pk (for each PK column)
        $onConditions = [];
        foreach ($pkColumnNames as $col) {
            $onConditions[] = new Expression(
                new Quoted(Builder::FROM_ALIAS . '.' . $col),
                ' = ',
                new Quoted('pagination.' . $col),
            );
        }

        $entityBuilder->innerJoin($idsSubQuery, $onConditions, 'pagination');

        // Copy ORDER BY from the original builder
        $entityBuilder->order = clone $builder->order;
        $entityBuilder->order->builder = $entityBuilder;

        // An evaluated default order is already qualified, and its class keeps the defaults from being added again.
        if (false === $builder->order instanceof DefaultOrder) {
            $entityBuilder->resetOrder();
            foreach ($builder->order->getOrder() as $item) {
                $entityBuilder->orderBy($this->qualifyEntityColumn($item['column'], $reflection), $item['order']);
            }
        }

        return $entityBuilder->all()->getArrayCopy();
    }

    /**
     * Qualify an unqualified entity column ordering the outer query.
     *
     * The pagination subquery exposes the order columns under the same names, so the reference would be ambiguous
     * although it can only mean the entity column. Anything else is returned as is: in particular a column of a
     * table joined by the subquery, which only the subquery exposes, and a column selected through a function,
     * whose unqualified name designates the select alias.
     */
    private function qualifyEntityColumn(
        Closure|StatementInterface|string $column,
        ReflectionEntity $reflection,
    ): Closure|StatementInterface|string {
        if (false === is_string($column) || 1 !== count(Helper::explodePath($column))) {
            return $column;
        }

        $name = (string)Helper::unquote($column);
        if (
            false === $reflection->getTable()->hasColumn($name)
            || null !== $reflection->getType($name)?->fromSchemaFunction()
        ) {
            return $column;
        }

        return new Quoted(Builder::FROM_ALIAS . '.' . $column);
    }

    /**
     * Count distinct primary keys for optimized pagination.
     *
     * JOINs (e.g. one-to-many) would otherwise inflate `COUNT(*)`. Counting the
     * `SELECT DISTINCT pk` subquery yields the real number of matching entities.
     * Falls back to the default row count when the entity has no primary key.
     *
     * @param QueryBuilder $builder
     *
     * @return int
     */
    protected function fetchTotal(QueryBuilder $builder): int
    {
        if (false === $this->optimized) {
            return parent::fetchTotal($builder);
        }

        /** @var Builder $builder */
        $primaryIndex = ReflectionEntity::get($builder->getEntityClass())->getPrimaryIndex();

        // No primary key: nothing to deduplicate on, keep the default count.
        if (null === $primaryIndex) {
            return parent::fetchTotal($builder);
        }

        // Count only distinct primary keys: do NOT add ORDER BY columns to the SELECT
        // list here, as they could make otherwise-identical PK rows distinct and
        // re-inflate the count.
        return $this->buildDistinctIdsSubQuery($builder, $primaryIndex->getColumnsName(), false)->count();
    }

    /**
     * Build the `SELECT DISTINCT main.<pk>[, order columns]` subquery used both to
     * fetch the page items and to count distinct matching entities.
     *
     * @param Builder $builder
     * @param string[] $pkColumnNames
     * @param bool $withOrderColumns Whether to add column ORDER BY items to the SELECT
     *                               list (required for the items fetch under
     *                               ONLY_FULL_GROUP_BY; must be false when counting).
     *
     * @return Builder
     */
    private function buildDistinctIdsSubQuery(
        QueryBuilder $builder,
        array $pkColumnNames,
        bool $withOrderColumns = true,
    ): Builder {
        /** @var Builder $builder */
        $idsSubQuery = clone $builder;
        $idsSubQuery->resetColumns()->distinct();

        foreach ($pkColumnNames as $col) {
            $idsSubQuery->column(new Quoted(Builder::FROM_ALIAS . '.' . $col));
        }

        if (false === $withOrderColumns) {
            return $idsSubQuery;
        }

        // Ensure ORDER BY columns appear in the DISTINCT SELECT list (SQL standard /
        // MySQL ONLY_FULL_GROUP_BY, same constraint on PostgreSQL/Oracle). The PK
        // already makes each row unique, so adding the (deterministic) sort columns
        // does not change which rows DISTINCT keeps. Read the order from the passed
        // builder (cursor backward navigation may have reversed it).
        foreach ($this->extractColumnOrderItems($builder->order) as $item) {
            $column = $item['column'];

            // Skip primary key column(s): already selected as main.<pk>.
            if (in_array($this->getOrderColumnKey($column), $pkColumnNames, true)) {
                continue;
            }

            $idsSubQuery->column($column);
        }

        return $idsSubQuery;
    }
}
