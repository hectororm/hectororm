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

namespace Hector\Orm\Query\Component;

use Closure;
use Hector\Connection\Bind\BindParamList;
use Hector\Connection\Driver\DriverInfo;
use Hector\Orm\Query\Builder;
use Hector\Query\Component\Order;
use Hector\Query\StatementInterface;

/**
 * ORDER BY of an entity SELECT, read from its builder each time: the order is only known when the clause is
 * rendered, as a condition closure rendered before it can still order the builder.
 *
 * @internal
 */
final class SelectOrder extends Order
{
    public function __construct(Builder $builder)
    {
        parent::__construct($builder);
    }

    /**
     * Order of the SELECT as its builder stands now.
     */
    public function resolve(): Order
    {
        return $this->builder->getSelectOrder();
    }

    public function getOrder(): array
    {
        return $this->resolve()->getOrder();
    }

    public function count(): int
    {
        return count($this->resolve());
    }

    public function orderBy(Closure|StatementInterface|string $column, ?string $order = null): void
    {
        $this->builder->orderBy($column, $order);
    }

    public function getStatement(BindParamList $bindParams, ?DriverInfo $driverInfo = null): ?string
    {
        return $this->resolve()->getStatement($bindParams, $driverInfo);
    }
}
