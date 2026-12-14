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

namespace Hector\Orm\Tests\Mapper;

use Hector\Connection\Connection;
use Hector\DataTypes\Type\RamseyUuidType;
use Hector\DataTypes\Type\UuidType;
use Hector\Orm\Attributes\Table;
use Hector\Orm\Attributes\Type;
use Hector\Orm\Entity\MagicEntity;
use Hector\Orm\Entity\ReflectionEntity;
use Hector\Orm\Orm;
use Hector\Schema\Generator\Sqlite;
use PDOException;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

class UuidStorageTest extends TestCase
{
    private const UUID = 'b40c5c6a-e2a4-4b5c-990b-5feacdbdbe61';

    private Connection $connection;
    private ?Orm $previousOrm;

    protected function setUp(): void
    {
        $this->previousOrm = Orm::$instance;
        Orm::$instance = null;
        $this->connection = new Connection('sqlite::memory:');
        $this->connection->execute(
            'CREATE TABLE tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid BLOB NOT NULL UNIQUE, '
            . 'canonical TEXT, hexadecimal TEXT)'
        );
        $this->connection->execute('CREATE TABLE links (id BLOB PRIMARY KEY, "target-id" BLOB, label TEXT)');
        new Orm($this->connection, (new Sqlite($this->connection))->generateSchemas('main'));
    }

    protected function tearDown(): void
    {
        Orm::$instance = $this->previousOrm;
    }

    public static function uuidTypes(): array
    {
        return [
            'UuidType' => [UuidToken::class, self::UUID],
            'RamseyUuidType' => [RamseyUuidToken::class, Uuid::fromString(self::UUID)],
        ];
    }

    public static function textUuidTypes(): array
    {
        return [
            'UuidType, bindAsBlob omitted' => [DefaultUuidToken::class, self::UUID],
            'RamseyUuidType, bindAsBlob omitted' => [DefaultRamseyUuidToken::class, Uuid::fromString(self::UUID)],
            'UuidType, bindAsBlob false' => [TextUuidToken::class, self::UUID],
            'RamseyUuidType, bindAsBlob false' => [TextRamseyUuidToken::class, Uuid::fromString(self::UUID)],
        ];
    }

    /** @dataProvider textUuidTypes */
    public function testBinaryStorageIsBoundAsTextUnlessOptedIn(string $class, string|UuidInterface $uuid): void
    {
        // Omitting bindAsBlob is deprecated: the notice is tested with the type.
        set_error_handler(static fn(): bool => true, E_USER_DEPRECATED);
        try {
            ReflectionEntity::get($class);
        } finally {
            restore_error_handler();
        }

        $this->saveAndCheckStorage(new $class(), $uuid, 'text');
    }

    /** @dataProvider uuidTypes */
    public function testInsert(string $class, string|UuidInterface $uuid): void
    {
        $this->saveAndCheckStorage(new $class(), $uuid);
    }

    /** @dataProvider uuidTypes */
    public function testUpdate(string $class, string|UuidInterface $uuid): void
    {
        $this->connection->execute('INSERT INTO tokens (uuid) VALUES (zeroblob(16))');

        $this->saveAndCheckStorage($class::find(1), $uuid);
    }

    private function saveAndCheckStorage(
        MagicEntity $token,
        string|UuidInterface $uuid,
        string $storage = 'blob',
    ): void {
        $token->uuid = $uuid;
        $token->canonical = $uuid;
        $token->hexadecimal = $uuid;
        $token->save();

        $stored = $this->connection->fetchOne(
            'SELECT typeof(uuid) AS storage, length(CAST(uuid AS BLOB)) AS bytes, '
            . 'typeof(canonical) AS canonical, typeof(hexadecimal) AS hexadecimal FROM tokens WHERE id = 1'
        );
        $this->assertEquals($uuid, $token::find(1)->uuid);
        $this->assertSame('text', $stored['canonical']);
        $this->assertSame('text', $stored['hexadecimal']);
        $this->assertSame(16, (int)$stored['bytes']);
        $this->assertSame($storage, $stored['storage']);
    }

    /** @dataProvider uuidTypes */
    public function testCopyingAnExistingBlobViolatesUniqueConstraint(string $class, string|UuidInterface $uuid): void
    {
        $this->connection->execute("INSERT INTO tokens (uuid) VALUES (X'B40C5C6AE2A44B5C990B5FEACDBDBE61')");
        $copy = new $class();
        $copy->uuid = $class::find(1)->uuid;
        $this->assertEquals($uuid, $copy->uuid);

        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('UNIQUE constraint failed: tokens.uuid');
        $copy->save();
    }

    public function testUpdateBindsBinaryKeyAndNullableAssignmentSeparately(): void
    {
        $link = new UuidLink();
        $link->id = self::UUID;
        $link->label = '0123456789abcdef';
        $link->save();

        $link->{'target-id'} = 'a8184128-7427-48e0-b37d-f7d4891012c6';
        $link->save();
        $this->assertSame('a8184128-7427-48e0-b37d-f7d4891012c6', $link->{'target-id'});
        $this->assertFalse($link->isAltered());
        $this->assertSame(
            ['target' => 'blob', 'label' => 'text'],
            $this->connection->fetchOne('SELECT typeof("target-id") AS target, typeof(label) AS label FROM links')
        );

        $link->{'target-id'} = null;
        $link->save();
        $this->assertNull($link->{'target-id'});
    }
}

#[Table('tokens', 'main')]
#[Type('uuid', UuidType::class, storage: 'binary', bindAsBlob: true)]
#[Type('canonical', UuidType::class, storage: 'string', bindAsBlob: true)]
#[Type('hexadecimal', UuidType::class, storage: 'hexadecimal', bindAsBlob: true)]
class UuidToken extends MagicEntity
{
}

#[Table('tokens', 'main')]
#[Type('uuid', RamseyUuidType::class, storage: 'binary', bindAsBlob: true)]
#[Type('canonical', RamseyUuidType::class, storage: 'string', bindAsBlob: true)]
#[Type('hexadecimal', RamseyUuidType::class, storage: 'hexadecimal', bindAsBlob: true)]
class RamseyUuidToken extends MagicEntity
{
}

#[Table('tokens', 'main')]
#[Type('uuid', UuidType::class, storage: 'binary')]
#[Type('canonical', UuidType::class, storage: 'string')]
#[Type('hexadecimal', UuidType::class, storage: 'hexadecimal')]
class DefaultUuidToken extends MagicEntity
{
}

#[Table('tokens', 'main')]
#[Type('uuid', RamseyUuidType::class, storage: 'binary')]
#[Type('canonical', RamseyUuidType::class, storage: 'string')]
#[Type('hexadecimal', RamseyUuidType::class, storage: 'hexadecimal')]
class DefaultRamseyUuidToken extends MagicEntity
{
}

#[Table('tokens', 'main')]
#[Type('uuid', UuidType::class, storage: 'binary', bindAsBlob: false)]
#[Type('canonical', UuidType::class, storage: 'string')]
#[Type('hexadecimal', UuidType::class, storage: 'hexadecimal')]
class TextUuidToken extends MagicEntity
{
}

#[Table('tokens', 'main')]
#[Type('uuid', RamseyUuidType::class, storage: 'binary', bindAsBlob: false)]
#[Type('canonical', RamseyUuidType::class, storage: 'string')]
#[Type('hexadecimal', RamseyUuidType::class, storage: 'hexadecimal')]
class TextRamseyUuidToken extends MagicEntity
{
}

#[Table('links', 'main')]
#[Type('id', UuidType::class, storage: 'binary', bindAsBlob: true)]
#[Type('target-id', UuidType::class, storage: 'binary', bindAsBlob: true)]
class UuidLink extends MagicEntity
{
}
