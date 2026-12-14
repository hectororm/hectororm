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

namespace Hector\Orm\Tests\Fake\Type;

use Hector\DataTypes\Type\MappedBindingTypeInterface;
use Hector\DataTypes\Type\StringType;
use PDO;

class BlobType extends StringType implements MappedBindingTypeInterface
{
    /**
     * @inheritDoc
     */
    public function getMappedBindingType(): ?int
    {
        return PDO::PARAM_LOB;
    }
}
