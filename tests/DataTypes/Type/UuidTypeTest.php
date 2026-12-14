<?php
/*
 * This file is part of Hector ORM.
 *
 * @license   https://opensource.org/licenses/MIT MIT License
 * @copyright 2025 Ronan GIRON
 * @author    Ronan GIRON <https://github.com/ElGigi>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code, to the root.
 */

namespace Hector\DataTypes\Tests\Type;

use Hector\DataTypes\Exception\ValueException;
use Hector\DataTypes\ExpectedType;
use Hector\DataTypes\Type\UuidType;
use PDO;
use PHPUnit\Framework\TestCase;

class UuidTypeTest extends TestCase
{
    public function testFromSchema(): void
    {
        $type = new UuidType();

        $this->assertEquals(
            'a8184128-7427-48e0-b37d-f7d4891012c6',
            $type->fromSchema(str_replace('-', '', 'a8184128-7427-48e0-b37d-f7d4891012c6'))
        );
        $this->assertEquals(
            'a8184128-7427-48e0-b37d-f7d4891012c6',
            $type->fromSchema('a8184128-7427-48e0-b37d-f7d4891012c6')
        );
        $this->assertEquals(
            'a8184128-7427-48e0-b37d-f7d4891012c6',
            $type->fromSchema(hex2bin(str_replace('-', '', 'a8184128-7427-48e0-b37d-f7d4891012c6')))
        );
    }

    public function testToSchemaWithStringFormat(): void
    {
        $type = new UuidType('string');

        $this->assertEquals(
            'a8184128-7427-48e0-b37d-f7d4891012c6',
            $type->toSchema(str_replace('-', '', 'a8184128-7427-48e0-b37d-f7d4891012c6'))
        );
        $this->assertEquals(
            'a8184128-7427-48e0-b37d-f7d4891012c6',
            $type->toSchema('a8184128-7427-48e0-b37d-f7d4891012c6')
        );
        $this->assertEquals(
            'a8184128-7427-48e0-b37d-f7d4891012c6',
            $type->toSchema(hex2bin(str_replace('-', '', 'a8184128-7427-48e0-b37d-f7d4891012c6')))
        );
    }

    public function testToSchemaWithHexadecimalFormat(): void
    {
        $type = new UuidType('hexadecimal');

        $this->assertEquals(
            'a8184128742748e0b37df7d4891012c6',
            $type->toSchema(str_replace('-', '', 'a8184128-7427-48e0-b37d-f7d4891012c6'))
        );
        $this->assertEquals(
            'a8184128742748e0b37df7d4891012c6',
            $type->toSchema('a8184128-7427-48e0-b37d-f7d4891012c6')
        );
        $this->assertEquals(
            'a8184128742748e0b37df7d4891012c6',
            $type->toSchema(hex2bin(str_replace('-', '', 'a8184128-7427-48e0-b37d-f7d4891012c6')))
        );
    }

    public function testToSchemaWithBinaryFormat(): void
    {
        $type = new UuidType('binary');

        $this->assertEquals(
            hex2bin('a8184128742748e0b37df7d4891012c6'),
            $type->toSchema(str_replace('-', '', 'a8184128-7427-48e0-b37d-f7d4891012c6'))
        );
        $this->assertEquals(
            hex2bin('a8184128742748e0b37df7d4891012c6'),
            $type->toSchema('a8184128-7427-48e0-b37d-f7d4891012c6')
        );
        $this->assertEquals(
            hex2bin('a8184128742748e0b37df7d4891012c6'),
            $type->toSchema(hex2bin(str_replace('-', '', 'a8184128-7427-48e0-b37d-f7d4891012c6')))
        );
    }

    public function testBindingTypeIsBlobOnlyForOptedInBinaryStorage(): void
    {
        $this->assertNull((new UuidType('binary'))->getBindingType());
        $this->assertSame(PDO::PARAM_LOB, (new UuidType('binary', bindAsBlob: true))->getBindingType());
        $this->assertNull((new UuidType('hexadecimal', bindAsBlob: true))->getBindingType());
        $this->assertNull((new UuidType('string', bindAsBlob: true))->getBindingType());
    }

    public function testFromSchemaWithMalformedValueThrows(): void
    {
        $this->expectException(ValueException::class);

        $type = new UuidType();
        $type->fromSchema('garbage');
    }

    public function testToSchemaBinaryWithNonHexValueThrows(): void
    {
        $this->expectException(ValueException::class);

        $type = new UuidType('binary');
        // Used to emit a hex2bin() warning and return false (silent corruption).
        $type->toSchema('not-a-uuid');
    }

    public function testToSchemaStringWithTooShortValueThrows(): void
    {
        $this->expectException(ValueException::class);

        $type = new UuidType('string');
        // Used to raise a raw "must contain 8 items" ValueError from vsprintf().
        $type->toSchema('short');
    }

    public function testToSchemaHexadecimalWithOddLengthThrows(): void
    {
        $this->expectException(ValueException::class);

        $type = new UuidType('hexadecimal');
        $type->toSchema('abc');
    }

    public function testFromSchemaNullWithoutExpected(): void
    {
        $type = new UuidType();

        $this->assertNull($type->fromSchema(null));
    }

    public function testFromSchemaNullWithNullableExpected(): void
    {
        $type = new UuidType();

        $this->assertNull($type->fromSchema(null, new ExpectedType('string', true, true)));
    }

    public function testFromSchemaNullWithNonNullableExpected(): void
    {
        $this->expectException(ValueException::class);

        $type = new UuidType();
        $type->fromSchema(null, new ExpectedType('string', false, true));
    }

    public function testToSchemaNull(): void
    {
        $type = new UuidType();

        $this->assertNull($type->toSchema(null));
    }
}
