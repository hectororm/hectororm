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

use Hector\DataTypes\ExpectedType;
use Hector\DataTypes\Type\AbstractType;
use Hector\DataTypes\Type\MappedBindingTypeInterface;
use Hector\Orm\Tests\Fake\Enum\UuidKey;
use PDO;

/**
 * Its schema value is the enum itself: the connection binds the backing value.
 */
class EnumBlobType extends AbstractType implements MappedBindingTypeInterface
{
    /**
     * @inheritDoc
     */
    public function getMappedBindingType(): ?int
    {
        return PDO::PARAM_LOB;
    }

    /**
     * @inheritDoc
     */
    public function fromSchema(mixed $value, ?ExpectedType $expected = null): UuidKey
    {
        return UuidKey::from($value);
    }

    /**
     * @inheritDoc
     */
    public function toSchema(mixed $value, ?ExpectedType $expected = null): UuidKey
    {
        return $value;
    }
}
