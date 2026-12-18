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
use Hector\Query\Helper;
use Hector\Query\StatementInterface;

class Join extends AbstractComponent
{
    public const INNER_JOIN = 'INNER';
    public const LEFT_JOIN = 'LEFT';
    public const RIGHT_JOIN = 'RIGHT';

    private array $joins = [];
    /** @var array<string, object> */
    private array $aliasOrigins = [];

    /**
     * Join.
     *
     * @param string $join
     * @param StatementInterface|string $table
     * @param StatementInterface|string|iterable|null $condition
     * @param string|null $alias
     */
    public function join(
        string $join,
        StatementInterface|string $table,
        StatementInterface|string|iterable|null $condition = null,
        ?string $alias = null
    ): void {
        $this->joins[] = [
            'join' => $join,
            'table' => $table,
            'alias' => Helper::unquote($alias),
            'condition' => $condition,
        ];
    }

    /**
     * Has alias?
     *
     * @param string $alias
     *
     * @return bool
     */
    public function hasAlias(string $alias): bool
    {
        $alias = Helper::unquote($alias);

        foreach ($this->joins as $join) {
            if ($join['alias'] === $alias) {
                return true;
            }
        }

        return false;
    }

    /** @internal */
    public function setAliasOrigin(string $alias, object $origin): void
    {
        $this->aliasOrigins[Helper::unquote($alias)] = $origin;
    }

    /** @internal */
    public function getAliasOrigin(string $alias): ?object
    {
        return $this->aliasOrigins[Helper::unquote($alias)] ?? null;
    }

    /**
     * Get alias of jointure table.
     *
     * @param StatementInterface|string $table
     *
     * @return string|false Return false if it does not exist, the alias name if it has one or true.
     */
    public function getAlias(StatementInterface|string $table): string|false
    {
        foreach ($this->joins as $join) {
            if ($join['table'] == $table && $join['alias']) {
                return $join['alias'];
            }
        }

        return false;
    }

    /**
     * @inheritDoc
     */
    public function getStatement(
        BindParamList $bindParams,
        ?DriverInfo $driverInfo = null,
    ): ?string {
        $quote = $driverInfo?->getIdentifierQuote() ?? '`';

        $str = implode(
            ' ',
            array_map(
                function ($join) use (&$bindParams, $driverInfo, $quote) {
                    $str = sprintf('%s JOIN %s', $join['join'],
                        $this->getSubStatement($join['table'], $bindParams, $driverInfo));

                    if (null !== $join['alias']) {
                        $str .= sprintf(' AS %s', Helper::quote($join['alias'], $quote));
                    }

                    $joinCondition = $this->getJoinCondition($join['condition'], $bindParams, $driverInfo);
                    if (null !== $joinCondition) {
                        $str .= sprintf(' ON ( %s )', $joinCondition);
                    }

                    return $str;
                },
                $this->joins
            )
        );

        return $str ?: null;
    }

    /**
     * Get join condition.
     *
     * @param StatementInterface|string|iterable|null $condition
     * @param BindParamList $bindParams
     * @param DriverInfo|null $driverInfo
     *
     * @return string|null
     */
    private function getJoinCondition(
        StatementInterface|string|iterable|null $condition,
        BindParamList $bindParams,
        ?DriverInfo $driverInfo = null,
    ): ?string {
        if (null === $condition) {
            return null;
        }

        if (is_iterable($condition)) {
            $conditions = [];

            foreach ($condition as $key => $value) {
                if (is_numeric($key)) {
                    $conditions[] = $this->getSubStatement($value, $bindParams, $driverInfo);
                    continue;
                }

                $conditions[] = sprintf(
                    '%s = %s',
                    $this->getSubStatement($key, $bindParams, $driverInfo),
                    $this->getSubStatement($value, $bindParams, $driverInfo)
                );
            }

            return implode(' AND ', $conditions);
        }

        return $this->getSubStatement($condition, $bindParams, $driverInfo);
    }
}
