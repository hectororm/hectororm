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

namespace Hector\Orm\Query\Statement;

use Hector\Connection\Bind\BindParamList;
use Hector\Connection\Driver\DriverInfo;
use Hector\Query\StatementInterface;

/**
 * Let the query allocate a unique placeholder across assignments and conditions.
 *
 * @internal
 */
final class BoundValue implements StatementInterface
{
    public function __construct(private mixed $value, private int $type)
    {
    }

    /**
     * @inheritDoc
     */
    public function getStatement(BindParamList $bindParams, ?DriverInfo $driverInfo = null): string
    {
        return ':' . $bindParams->add($this->value, type: $this->type)->getName();
    }
}
