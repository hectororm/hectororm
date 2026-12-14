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

use Hector\Query\Component\Order;

/**
 * Default order of an entity, once evaluated for a builder: empty when it does not apply.
 *
 * @internal
 */
final class DefaultOrder extends Order
{
}
