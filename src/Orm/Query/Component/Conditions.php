<?php
/*
 * This file is part of Hector ORM.
 *
 * @license   https://opensource.org/licenses/MIT MIT License
 * @copyright 2023 Ronan GIRON
 * @author    Ronan GIRON <https://github.com/ElGigi>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code, to the root.
 */

declare(strict_types=1);

namespace Hector\Orm\Query\Component;

use Closure;
use DateTimeInterface;
use Hector\DataTypes\Type\DateTimeType;
use Hector\Orm\Entity\ReflectionEntity;
use Hector\Orm\Orm;
use Hector\Orm\Query\Builder;
use Hector\Orm\Relationship\Relationship;
use Hector\Query\Helper;
use Hector\Query\Statement\Between;
use Hector\Query\Statement\Quoted;
use Hector\Query\StatementInterface;

class Conditions extends \Hector\Query\Component\Conditions
{
    public function __construct(
        Builder $builder,
        private ReflectionEntity $entityReflection,
        private ?\Hector\Orm\Query\Statement\Conditions $conditions = null,
    ) {
        parent::__construct($builder);
    }

    public function add(
        Closure|string|StatementInterface $column,
        ?string $operator = null,
        mixed $value = null,
        string $link = \Hector\Query\Component\Conditions::LINK_AND
    ): void {
        if ($column instanceof Between) {
            $range = $column->mapOperands(
                fn(StatementInterface|string $name, mixed $lower, mixed $upper): array =>
                    $this->convertRange($name, $lower, $upper)
            );
            parent::add($range, $operator, $value, $link);
            return;
        }

        $columns = $this->getColumnPath($column);
        if ([] === $columns) {
            parent::add($column, $operator, $value, $link);
            return;
        }

        $name = array_pop($columns);
        if ([] === $columns || [Builder::FROM_ALIAS] === $columns) {
            $value = $this->convertValue($this->entityReflection, $name, $value, $operator);
            parent::add($column, $operator, $value, $link);
            return;
        }

        $alias = implode('#', $columns);
        $joined = $this->builder->join->hasAlias($alias);
        if (!$this->entityReflection->getMapper()->getRelationships()->exists($columns[0])) {
            parent::add($joined ? new Quoted($alias . '.' . $name) : $column, $operator, $value, $link);
            return;
        }

        [$relationship, $alias] = $this->resolveRelationship($columns, $joined);
        $entity = ReflectionEntity::get($relationship->getTargetEntity());
        $value = $this->convertValue($entity, $name, $value, $operator);
        if ($joined) {
            parent::add(new Quoted($alias . '.' . $name), $operator, $value, $link);
            return;
        }

        $relationship->addConditionToBuilder($this->conditions ?? $this->builder, $alias, $link, $name, $operator, $value);
        $this->builder->distinct(true);
    }

    /** @return list<string> */
    private function getColumnPath(Closure|string|StatementInterface $column): array
    {
        if (!is_string($column) || !Helper::isColumnReference($column)) {
            return [];
        }

        return array_map(static fn(string $name): string => Helper::unquote($name) ?? $name, Helper::explodePath($column));
    }

    /**
     * @param non-empty-list<string> $path
     * @return array{Relationship, string}
     */
    private function resolveRelationship(array $path, bool $joined): array
    {
        $entityClass = $this->entityReflection->class;
        $alias = $joined ? implode('#', $path) : Builder::FROM_ALIAS;
        foreach ($path as $depth => $name) {
            $relationship = Orm::get()->getMapper($entityClass)->getRelationships()->get($name);
            if (!$joined) {
                $joinPath = implode('#', array_slice($path, 0, $depth + 1));
                $alias = $relationship->addJoinToBuilder($this->builder, $joinPath, $alias);
            }
            $entityClass = $relationship->getTargetEntity();
        }

        return [$relationship, $alias];
    }

    private function convertValue(ReflectionEntity $entity, string $column, mixed $value, ?string $operator = null): mixed
    {
        $list = is_iterable($value) && in_array(strtoupper(trim($operator ?? '')), ['IN', 'NOT IN'], true);
        if (!$value instanceof DateTimeInterface && !$list) {
            return $value;
        }

        if (!$entity->getTable()->hasColumn($column) || !($type = $entity->getType($column)) instanceof DateTimeType) {
            return $value;
        }

        if (!$list) {
            return $type->toSchema($value);
        }

        $values = [];
        foreach ($value as $item) {
            $values[] = $item instanceof DateTimeInterface ? $type->toSchema($item) : $item;
        }

        return $values;
    }

    /** @return array{StatementInterface|string, mixed, mixed} */
    private function convertRange(StatementInterface|string $column, mixed $lower, mixed $upper): array
    {
        $path = $this->getColumnPath($column);
        if ([] === $path) {
            return [$column, $lower, $upper];
        }

        $name = array_pop($path);
        $entity = $this->entityReflection;
        if ([] !== $path && [Builder::FROM_ALIAS] !== $path) {
            if (!$entity->getMapper()->getRelationships()->exists($path[0])) {
                return [$column, $lower, $upper];
            }

            $joined = $this->builder->join->hasAlias(implode('#', $path));
            [$relationship, $alias] = $this->resolveRelationship($path, $joined);
            $entity = ReflectionEntity::get($relationship->getTargetEntity());
            $column = new Quoted($alias . '.' . $name);
            if (!$joined) {
                $this->builder->distinct(true);
            }
        }

        return [$column, $this->convertValue($entity, $name, $lower), $this->convertValue($entity, $name, $upper)];
    }

    /**
     * @inheritDoc
     */
    protected function getClosureArgs(): array
    {
        return [
            new \Hector\Orm\Query\Statement\Conditions($this->builder, $this->entityReflection),
        ];
    }
}
