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

namespace Hector\DataTypes\Type;

/**
 * Type asking the ORM to bind the values of the columns mapped to it with an explicit binding type.
 *
 * In 1.x, the ORM does not apply {@see TypeInterface::getBindingType()} alone: a type written before
 * this interface existed keeps the binding it always had. Implementing this interface is the opt-in.
 */
interface MappedBindingTypeInterface extends TypeInterface
{
    /**
     * Get the binding type of the schema values of a mapped column, in the queries the ORM builds from it.
     *
     * @return int|null A PDO::PARAM_* value, or null to bind the values according to their PHP type
     */
    public function getMappedBindingType(): ?int;
}
