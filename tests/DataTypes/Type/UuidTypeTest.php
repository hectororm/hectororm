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
        $type = new UuidType('binary', bindAsBlob: false);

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
        $type = new UuidType('binary', bindAsBlob: true);
        $this->assertSame(PDO::PARAM_LOB, $type->getMappedBindingType());
        $this->assertSame(PDO::PARAM_LOB, $type->getBindingType());

        foreach ([['binary', false], ['hexadecimal', true], ['string', true], ['string', null]] as $arguments) {
            $type = new UuidType(...$arguments);
            $this->assertNull($type->getMappedBindingType());
            $this->assertNull($type->getBindingType());
        }
    }

    public function testBinaryStorageWithoutBindAsBlobIsDeprecatedAndStillBindsAsText(): void
    {
        $type = null;
        $deprecations = $this->collectDeprecations(function () use (&$type): void {
            $type = new UuidType('binary');
        });

        $this->assertCount(1, $deprecations);
        $this->assertStringContainsString('BLOB in 2.0', $deprecations[0]);
        $this->assertStringContainsString('bindAsBlob: false', $deprecations[0]);
        $this->assertNull($type->getMappedBindingType());
        $this->assertNull($type->getBindingType());
    }

    public static function notDeprecatedArguments(): array
    {
        return [
            'binary, true' => ['binary', true],
            'binary, false' => ['binary', false],
            'hexadecimal' => ['hexadecimal'],
            'string' => ['string'],
            'default' => [],
        ];
    }

    /** @dataProvider notDeprecatedArguments */
    public function testExplicitBindingAndOtherStoragesAreNotDeprecated(mixed ...$arguments): void
    {
        $this->assertSame([], $this->collectDeprecations(fn(): UuidType => new UuidType(...$arguments)));
    }

    public function testTypeSerializedBeforeBindAsBlobBindsAsText(): void
    {
        $type = null;
        $deprecations = $this->collectDeprecations(function () use (&$type): void {
            // new UuidType('binary') as serialized by 1.7.0.
            $type = unserialize(
                'O:30:"' . UuidType::class . '":1:{s:39:"' . "\0" . UuidType::class . "\0" . 'storage";s:6:"binary";}'
            );
        });

        $this->assertSame([], $deprecations);
        $this->assertNull($type->getMappedBindingType());
        $this->assertSame(
            hex2bin('a8184128742748e0b37df7d4891012c6'),
            $type->toSchema('a8184128-7427-48e0-b37d-f7d4891012c6')
        );
    }

    /**
     * @return string[]
     */
    private function collectDeprecations(callable $callback): array
    {
        $deprecations = [];
        set_error_handler(static function (int $severity, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, E_USER_DEPRECATED);

        try {
            $callback();
        } finally {
            restore_error_handler();
        }

        return $deprecations;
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

        $type = new UuidType('binary', bindAsBlob: false);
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
