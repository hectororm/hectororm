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

namespace Hector\DataTypes;

use Hector\DataTypes\Type\TypeInterface;
use Hector\DataTypes\Type\StringType;
use Hector\DataTypes\Type\NumericType;
use Hector\DataTypes\Type\DateTimeType;
use Hector\DataTypes\Type\DecimalType;
use Hector\DataTypes\Type\SetType;
use Hector\DataTypes\Type\JsonType;
use Countable;
use UnexpectedValueException;

class TypeSet implements Countable
{
    private array $types = [];

    /**
     * TypeSet constructor.
     */
    public function __construct(array $types = [])
    {
        $this->reset();
        array_walk($types, fn(TypeInterface $object, string $type) => $this->add($type, $object));
    }

    /**
     * @inheritDoc
     */
    public function count(): int
    {
        return count($this->types);
    }

    /**
     * Reset.
     */
    public function reset(): void
    {
        $this->types = [];

        $stringType = new StringType();
        $intType = new NumericType('int');
        $floatType = new NumericType('float');
        $decimalType = new DecimalType();
        $dateTimeType = new DateTimeType();

        // String
        $this->add('char', $stringType);
        $this->add('varchar', $stringType);
        $this->add('tinytext', $stringType);
        $this->add('text', $stringType);
        $this->add('mediumtext', $stringType);
        $this->add('longtext', $stringType);
        // Binary / Blob
        $this->add('binary', $stringType);
        $this->add('varbinary', $stringType);
        $this->add('tinyblob', $stringType);
        $this->add('blob', $stringType);
        $this->add('mediumblob', $stringType);
        $this->add('longblob', $stringType);
        // Integer
        $this->add('tinyint', $intType);
        $this->add('smallint', $intType);
        $this->add('mediumint', $intType);
        $this->add('int', $intType);
        $this->add('bigint', $intType);
        $this->add('bit', $intType);
        // Decimal (exact, kept as string to avoid float precision loss)
        $this->add('decimal', $decimalType);
        $this->add('numeric', $decimalType);
        // Approximate floating-point types
        $this->add('float', $floatType);
        $this->add('double', $floatType);
        // Date
        $this->add('date', new DateTimeType('Y-m-d'));
        $this->add('datetime', $dateTimeType);
        $this->add('timestamp', $dateTimeType);
        $this->add('time', $stringType);
        $this->add('year', $intType);
        // List
        $this->add('enum', $stringType);
        $this->add('set', new SetType());
        // Json
        $this->add('json', new JsonType());
    }

    /**
     * Add type.
     *
     * @param string $type
     * @param Type\TypeInterface $object
     *
     * @return void
     */
    public function add(string $type, TypeInterface $object): void
    {
        $this->types[$type] = $object;
    }

    /**
     * Has type?
     *
     * @param string $type
     *
     * @return bool
     */
    public function has(string $type): bool
    {
        return array_key_exists($type, $this->types);
    }

    /**
     * Get type by name.
     *
     * @param string $type
     *
     * @return Type\TypeInterface
     */
    public function get(string $type): TypeInterface
    {
        if (!array_key_exists($type, $this->types)) {
            throw new UnexpectedValueException(sprintf('Type "%s" not declared in Hector', $type));
        }

        return $this->types[$type];
    }
}
