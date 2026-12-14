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

use Hector\Connection\Bind\BindParamList;
use Hector\Connection\Driver\DriverInfo;
use Hector\Query\Statement\AssignmentValueInterface;
use Hector\Query\StatementInterface;
use InvalidArgumentException;

class Assignments extends AbstractComponent
{
    protected array|StatementInterface $assignments = [];

    public static function createFromAssignments(Assignments $assignments, mixed $builder = null): static
    {
        $component = new static($builder);
        $component->assignments = $assignments->assignments;

        return $component;
    }

    /**
     * Is statement assignment.
     *
     * @return bool
     */
    public function isStatement(): bool
    {
        return !is_array($this->assignments);
    }

    /**
     * Assignment.
     *
     * @param StatementInterface|string $column
     * @param mixed $value
     * @param int|null $type PDO::PARAM_*
     */
    public function assignment(StatementInterface|string $column, mixed $value, ?int $type = null): void
    {
        if (!is_array($this->assignments)) {
            $this->assignments = [];
        }

        $this->assignments[] = [
            'column' => $column,
            'value' => $value,
            'type' => $type,
        ];
    }

    /**
     * Assignments.
     *
     * @param array|StatementInterface $values
     */
    public function assignments(array|StatementInterface $values): void
    {
        if ($values instanceof StatementInterface) {
            $this->assignments = $values;
            return;
        }

        foreach ($values as $column => $value) {
            if (is_int($column)) {
                if (is_array($value)) {
                    $this->assignment(
                        array_shift($value),
                        array_shift($value),
                        array_shift($value),
                    );
                    continue;
                }

                $this->assignments[] = ['column' => $value];
                continue;
            }
            $this->assignment($column, $value);
        }
    }

    /** @inheritDoc */
    protected function getSubStatementValue(
        mixed $value,
        BindParamList $bindParams,
        ?DriverInfo $driverInfo = null,
    ): ?string {
        if (is_iterable($value) && !$value instanceof StatementInterface && !$value instanceof AssignmentValueInterface) {
            throw new InvalidArgumentException('An iterable cannot be used as an assignment value');
        }

        return parent::getSubStatementValue($value, $bindParams, $driverInfo);
    }

    /**
     * @inheritDoc
     */
    public function getStatement(
        BindParamList $bindParams,
        ?DriverInfo $driverInfo = null,
    ): ?string {
        return null;
    }
}
