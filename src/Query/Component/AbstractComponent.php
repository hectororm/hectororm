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

namespace Hector\Query\Component;

use Closure;
use Hector\Connection\Bind\BindParamList;
use Hector\Connection\Driver\DriverInfo;
use Hector\Query\CompoundStatementInterface;
use Hector\Query\Statement\AssignmentValueInterface;
use Hector\Query\Statement\Encapsulated;
use Hector\Query\StatementInterface;
use InvalidArgumentException;
use ReflectionFunction;

abstract class AbstractComponent implements StatementInterface
{
    /**
     * AbstractComponent constructor.
     *
     * @param mixed $builder
     */
    public function __construct(public mixed $builder = null)
    {
    }

    /**
     * Get sub statement.
     *
     * @param Closure|StatementInterface|string|null $statement
     * @param BindParamList $bindParams
     * @param ?DriverInfo $driverInfo
     *
     * @return string|null
     */
    protected function getSubStatement(
        Closure|StatementInterface|string|null $statement,
        BindParamList $bindParams,
        ?DriverInfo $driverInfo = null,
    ): ?string {
        if (null === $statement) {
            return null;
        }

        // Compound statement: encapsulate automatically
        if ($statement instanceof CompoundStatementInterface) {
            return (new Encapsulated($statement))->getStatement($bindParams, $driverInfo);
        }

        // Simple statement
        if ($statement instanceof StatementInterface) {
            return $statement->getStatement($bindParams, $driverInfo);
        }

        // Callable statement
        if ($statement instanceof Closure) {
            $args = $this->getClosureArgs();
            $result = $this->invokeClosure($statement, $this->builder ?? $this, $args);

            $str = '';

            foreach ($args as $arg) {
                if ($arg instanceof CompoundStatementInterface) {
                    $str .= (new Encapsulated($arg))->getStatement($bindParams, $driverInfo);
                } elseif ($arg instanceof StatementInterface) {
                    $str .= $arg->getStatement($bindParams, $driverInfo);
                }
            }

            // A fluent arrow function can return the condition group already rendered above.
            if (null !== $result && !in_array($result, $args, true)) {
                $str .= $result;
            }

            return $str ?: null;
        }

        return $statement;
    }

    /**
     * Get sub statement value.
     *
     * @param mixed $value
     * @param BindParamList $bindParams
     * @param ?DriverInfo $driverInfo
     *
     * @return string|null
     */
    protected function getSubStatementValue(
        mixed $value,
        BindParamList $bindParams,
        ?DriverInfo $driverInfo = null,
    ): ?string {
        if ($value instanceof AssignmentValueInterface) {
            throw new InvalidArgumentException(
                sprintf('%s can only be used as an UPDATE assignment value', $value::class)
            );
        }

        // Compound statement value: encapsulate automatically
        if ($value instanceof CompoundStatementInterface) {
            return (new Encapsulated($value))->getStatement($bindParams, $driverInfo);
        }

        // Simple statement value
        if ($value instanceof StatementInterface) {
            return $value->getStatement($bindParams, $driverInfo);
        }

        // Callable statement value
        if ($value instanceof Closure) {
            return $this->getSubStatementValue($this->invokeClosure($value, $this), $bindParams, $driverInfo);
        }

        // Array statement value
        if (is_iterable($value)) {
            // A statement item renders itself, e.g. to bind its value with an explicit type.
            $item = fn(mixed $value): string => $value instanceof StatementInterface
                ? (string)$this->getSubStatementValue($value, $bindParams, $driverInfo)
                : ':' . $bindParams->add($value)->getName();

            $statementValues = [];
            foreach ($value as &$subValue) {
                if (is_array($subValue)) {
                    $statementValues[] = '(' . implode(', ', array_map($item, $subValue)) . ')';
                    continue;
                }

                $statementValues[] = $item($subValue);
            }

            return '( ' . implode(', ', $statementValues) . ' )';
        }

        return ':' . $bindParams->add($value)->getName();
    }

    private function invokeClosure(Closure $closure, object $scope, array $args = []): mixed
    {
        if (PHP_VERSION_ID < 80100) {
            // Before ReflectionFunction::isStatic(), binding a static closure warns and returns null.
            $bound = @$closure->bindTo($scope, $scope);

            return ($bound ?? $closure)(...$args);
        }

        if ((new ReflectionFunction($closure))->isStatic()) {
            return $closure(...$args);
        }

        return $closure->call($scope, ...$args);
    }

    /**
     * Get closure arguments.
     *
     * @return array
     */
    protected function getClosureArgs(): array
    {
        return [];
    }
}
