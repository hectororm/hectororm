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
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Generator;
use Hector\DataTypes\Type\DateTimeType;
use Hector\Orm\Entity\ReflectionEntity;
use Hector\Orm\Orm;
use Hector\Orm\Query\Builder;
use Hector\Orm\Relationship\Relationship;
use Hector\Query\DeferredValue;
use Hector\Query\Helper;
use Hector\Query\Statement\Between;
use Hector\Query\Statement\Quoted;
use Hector\Query\StatementInterface;
use IteratorAggregate;
use WeakMap;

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
            $value = $this->deferValue($this->entityReflection, $name, $value, $operator);
            parent::add($column, $operator, $value, $link);
            return;
        }

        $alias = implode('#', $columns);
        if ($this->builder->join->hasAlias($alias)) {
            $relationship = $this->builder->getJoinedRelationship($alias);
            if (null !== $relationship) {
                $value = $this->deferValue($relationship, $name, $value, $operator);
            }

            parent::add(new Quoted($alias . '.' . $name), $operator, $value, $link);
            return;
        }

        if (!$this->entityReflection->getMapper()->getRelationships()->exists($columns[0])) {
            parent::add($column, $operator, $value, $link);
            return;
        }

        [$relationship, $alias] = $this->joinRelationship($columns);
        $value = $this->deferValue($relationship, $name, $value, $operator);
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
    private function joinRelationship(array $path): array
    {
        $entityClass = $this->entityReflection->class;
        $alias = Builder::FROM_ALIAS;
        $last = array_key_last($path);
        foreach ($path as $depth => $name) {
            $relationship = Orm::get()->getMapper($entityClass)->getRelationships()->get($name);
            $joinPath = implode('#', array_slice($path, 0, $depth + 1));
            $alias = $relationship->addJoinToBuilder($this->builder, $joinPath, $alias);
            if ($depth !== $last) {
                $entityClass = $relationship->getTargetEntity();
            }
        }

        return [$relationship, $alias];
    }

    private function deferValue(
        ReflectionEntity|Relationship $source,
        string $column,
        mixed $value,
        ?string $operator = null,
    ): mixed {
        $list = is_iterable($value) && in_array(strtoupper(trim($operator ?? '')), ['IN', 'NOT IN'], true);
        if (!$value instanceof DateTimeInterface && !$list) {
            return $value;
        }

        $entity = $source instanceof Relationship ? ReflectionEntity::get($source->getTargetEntity()) : $source;
        if (!$entity->getTable()->hasColumn($column) || !($type = $entity->getType($column)) instanceof DateTimeType) {
            return $value;
        }

        if (!$list) {
            return new DeferredValue(static fn(): mixed => $type->toSchema($value));
        }

        return new DeferredValue(static function () use ($type, $value): array {
            /** @var WeakMap<Generator, array{list<mixed>, array<int, DateTime>}>|null $generated */
            static $generated = null;

            $items = $value;
            while ($items instanceof IteratorAggregate) {
                $items = $items->getIterator();
            }

            if ($items instanceof Generator) {
                $generated ??= new WeakMap();
                if (!isset($generated[$items])) {
                    [$values] = $generated[$items] = self::collectGenerator($items, $type);

                    return $values;
                }

                [$values, $liveDates] = $generated[$items];
                foreach ($liveDates as $index => $date) {
                    $values[$index] = $type->toSchema($date);
                }

                return $values;
            }

            $values = [];
            foreach ($items as $item) {
                $values[] = $item instanceof DateTimeInterface ? $type->toSchema($item) : $item;
            }

            return $values;
        });
    }

    /** @return array{list<mixed>, array<int, DateTime>} */
    private static function collectGenerator(Generator $generator, DateTimeType $type): array
    {
        $values = [];
        $mutable = [];
        $lastMapped = [];
        foreach ($generator as $item) {
            $value = $item instanceof DateTimeInterface ? $type->toSchema($item) : $item;
            if ($item instanceof DateTime) {
                $state = DateTimeImmutable::createFromInterface($item)->format('U.u e');
                $mutable[count($values)] = [$item, $state];
                $lastMapped[spl_object_id($item)] = $value;
            }

            $values[] = $value;
        }

        // The mapper sees each original operand while it is yielded. Keep older results
        // fixed if the generator changed the date or produced a different mapped value.
        $liveDates = [];
        foreach ($mutable as $index => [$date, $state]) {
            $currentState = DateTimeImmutable::createFromInterface($date)->format('U.u e');
            if ($state === $currentState && $values[$index] === $lastMapped[spl_object_id($date)]) {
                $liveDates[$index] = $date;
            }
        }

        return [$values, $liveDates];
    }

    /** @return array{StatementInterface|string, mixed, mixed} */
    private function convertRange(StatementInterface|string $column, mixed $lower, mixed $upper): array
    {
        $path = $this->getColumnPath($column);
        if ([] === $path) {
            return [$column, $lower, $upper];
        }

        $name = array_pop($path);
        $source = $this->entityReflection;
        if ([] !== $path && [Builder::FROM_ALIAS] !== $path) {
            $alias = implode('#', $path);
            if ($this->builder->join->hasAlias($alias)) {
                $source = $this->builder->getJoinedRelationship($alias);
                if (null === $source) {
                    return [$column, $lower, $upper];
                }
            } else {
                if (!$source->getMapper()->getRelationships()->exists($path[0])) {
                    return [$column, $lower, $upper];
                }

                [$source, $alias] = $this->joinRelationship($path);
                $this->builder->distinct(true);
            }

            $column = new Quoted($alias . '.' . $name);
        }

        return [$column, $this->deferValue($source, $name, $lower), $this->deferValue($source, $name, $upper)];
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
