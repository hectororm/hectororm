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

namespace Hector\Query\Statement;

use Hector\Connection\Bind\BindParamList;
use Hector\Connection\Driver\DriverInfo;
use Hector\Query\StatementInterface;
use Hector\Query\Statement\Encapsulated;

class Between implements StatementInterface
{
    protected const EXPRESSION = 'BETWEEN';

    /**
     * Between constructor.
     *
     * @param StatementInterface|string $column
     * @param mixed $value1
     * @param mixed $value2
     */
    public function __construct(
        protected StatementInterface|string $column,
        protected mixed $value1,
        protected mixed $value2
    ) {
    }

    /**
     * @internal Clone the statement with operands bound to another condition context.
     * @param callable(StatementInterface|string, mixed, mixed): array{StatementInterface|string, mixed, mixed} $map
     */
    public function mapOperands(callable $map): static
    {
        $statement = clone $this;
        [$statement->column, $statement->value1, $statement->value2] = $map($this->column, $this->value1, $this->value2);

        return $statement;
    }

    /**
     * @inheritDoc
     */
    public function getStatement(
        BindParamList $bindParams,
        ?DriverInfo $driverInfo = null,
    ): ?string {
        if ($this->column instanceof StatementInterface) {
            return sprintf(
                '%s %s :%s AND :%s',
                (new Encapsulated($this->column))->getStatement($bindParams, $driverInfo),
                static::EXPRESSION,
                $bindParams->add($this->value1)->getName(),
                $bindParams->add($this->value2)->getName(),
            );
        }

        return sprintf(
            '%s %s :%s AND :%s',
            $this->column,
            static::EXPRESSION,
            $bindParams->add($this->value1)->getName(),
            $bindParams->add($this->value2)->getName(),
        );
    }
}
