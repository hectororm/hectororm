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

use stdClass;
use Hector\DataTypes\Exception\ValueException;
use Hector\DataTypes\ExpectedType;
use Hector\DataTypes\Type\RamseyUuidType;
use PDO;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

class RamseyUuidTypeTest extends TestCase
{
    public function testFromSchema(): void
    {
        $type = new RamseyUuidType();

        $this->assertInstanceOf(
            UuidInterface::class,
            $type->fromSchema(str_replace('-', '', 'a8184128-7427-48e0-b37d-f7d4891012c6'))
        );
        $this->assertEquals(
            Uuid::fromString('a8184128-7427-48e0-b37d-f7d4891012c6'),
            $type->fromSchema(str_replace('-', '', 'a8184128-7427-48e0-b37d-f7d4891012c6'))
        );
    }

    public function testFromSchemaWithUuidInterfaceExpected(): void
    {
        $type = new RamseyUuidType();
        $expected = ExpectedType::from(UuidInterface::class);

        $result = $type->fromSchema(
            str_replace('-', '', 'a8184128-7427-48e0-b37d-f7d4891012c6'),
            $expected,
        );

        $this->assertInstanceOf(UuidInterface::class, $result);
        $this->assertEquals(
            Uuid::fromString('a8184128-7427-48e0-b37d-f7d4891012c6'),
            $result,
        );
    }

    public function testFromSchemaWithBuiltinExpectedThrows(): void
    {
        $type = new RamseyUuidType();
        $expected = ExpectedType::from('string');

        $this->expectException(ValueException::class);

        $type->fromSchema(
            str_replace('-', '', 'a8184128-7427-48e0-b37d-f7d4891012c6'),
            $expected,
        );
    }

    public function testFromSchemaWithIncompatibleClassExpectedThrows(): void
    {
        $type = new RamseyUuidType();
        $expected = ExpectedType::from(stdClass::class);

        $this->expectException(ValueException::class);

        $type->fromSchema(
            str_replace('-', '', 'a8184128-7427-48e0-b37d-f7d4891012c6'),
            $expected,
        );
    }

    public function testToSchema(): void
    {
        $type = new RamseyUuidType();

        $this->assertEquals(
            'a8184128-7427-48e0-b37d-f7d4891012c6',
            $type->toSchema(Uuid::fromString('a8184128-7427-48e0-b37d-f7d4891012c6')),
        );
    }

    public function testBindingTypeIsBlobOnlyForOptedInBinaryStorage(): void
    {
        $this->assertSame(
            PDO::PARAM_LOB,
            (new RamseyUuidType('binary', bindAsBlob: true))->getMappedBindingType()
        );
        $this->assertNull((new RamseyUuidType('binary', bindAsBlob: false))->getMappedBindingType());
        $this->assertNull((new RamseyUuidType('string', bindAsBlob: true))->getMappedBindingType());
    }

    public function testBinaryStorageWithoutBindAsBlobIsDeprecated(): void
    {
        $deprecations = [];
        set_error_handler(static function (int $severity, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, E_USER_DEPRECATED);

        try {
            $type = new RamseyUuidType('binary');
        } finally {
            restore_error_handler();
        }

        $this->assertCount(1, $deprecations);
        $this->assertStringContainsString('bindAsBlob: false', $deprecations[0]);
        $this->assertNull($type->getMappedBindingType());
    }

    public function testFromSchemaNullWithoutExpected(): void
    {
        $type = new RamseyUuidType();

        $this->assertNull($type->fromSchema(null));
    }

    public function testFromSchemaNullWithNullableExpected(): void
    {
        $type = new RamseyUuidType();

        $this->assertNull($type->fromSchema(null, ExpectedType::from(UuidInterface::class, true)));
    }

    public function testFromSchemaNullWithNonNullableExpected(): void
    {
        $this->expectException(ValueException::class);

        $type = new RamseyUuidType();
        $type->fromSchema(null, ExpectedType::from(UuidInterface::class, false));
    }

    public function testToSchemaNull(): void
    {
        $type = new RamseyUuidType();

        $this->assertNull($type->toSchema(null));
    }
}
