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

namespace Hector\Orm\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Hector\Connection\Connection;
use Hector\DataTypes\Type\DateTimeType;
use Hector\DataTypes\Type\NumericType;
use Hector\DataTypes\Type\StringType;
use Hector\Orm\Attributes as OrmAttribute;
use Hector\Orm\Entity\MagicEntity;
use Hector\Orm\Entity\ReflectionEntity;
use Hector\Orm\Exception\OrmException;
use Hector\Orm\Orm;
use Hector\Orm\Storage\EntityStorage;
use Hector\Schema\Generator\Sqlite;
use Hector\Schema\SchemaContainer;
use PHPUnit\Framework\TestCase;

/**
 * The entity reflections are kept for the whole process: they must follow the current ORM.
 */
class OrmReinitializationTest extends TestCase
{
    private const ITEM = 'reinitialized_item (id INTEGER PRIMARY KEY, label TEXT NOT NULL)';
    private const PRICED_ITEM = 'reinitialized_priced_item (id INTEGER PRIMARY KEY, price MONEY NULL)';

    private ?Orm $previousOrm;
    private string $previousTimezone;

    protected function setUp(): void
    {
        $this->previousOrm = Orm::$instance;
        Orm::$instance = null;
        $this->previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');
    }

    protected function tearDown(): void
    {
        Orm::$instance = $this->previousOrm;
        date_default_timezone_set($this->previousTimezone);
    }

    private function newOrm(string $table, ?DateTimeZone $timezone = null): Orm
    {
        Orm::$instance = null;

        $connection = new Connection('sqlite::memory:', timezone: $timezone);
        $connection->execute('CREATE TABLE ' . $table);

        return new Orm(
            $connection,
            new SchemaContainer([...(new Sqlite($connection))->generateSchemas('main')]),
        );
    }

    public function testReflectionUsesTheMapperOfTheCurrentOrm(): void
    {
        $firstOrm = $this->newOrm(self::ITEM);
        $firstMapper = ReflectionEntity::get(ReinitializedItem::class)->getMapper();

        $secondOrm = $this->newOrm(self::ITEM);
        $secondMapper = ReflectionEntity::get(ReinitializedItem::class)->getMapper();

        $this->assertSame($firstOrm->getMapper(ReinitializedItem::class), $firstMapper);
        $this->assertSame($secondOrm->getMapper(ReinitializedItem::class), $secondMapper);
        $this->assertNotSame($firstMapper, $secondMapper);
    }

    public function testSaveUpdatesAnEntityLoadedAfterReinitialization(): void
    {
        foreach (['first', 'second'] as $label) {
            $orm = $this->newOrm(self::ITEM);
            $orm->getConnection()->execute("INSERT INTO reinitialized_item VALUES (1, 'initial')");

            $item = ReinitializedItem::find(1);
            $this->assertSame(EntityStorage::STATUS_NONE, $orm->getStatus($item));

            $item->label = $label;
            $item->save();

            $this->assertSame(
                [$label],
                $orm->getConnection()->fetchColumn('SELECT label FROM reinitialized_item'),
            );
        }
    }

    public function testReflectionUsesTheTableOfTheCurrentOrm(): void
    {
        $reflection = ReflectionEntity::get(ReinitializedItem::class);

        $this->newOrm(self::ITEM);
        $this->assertSame(['id', 'label'], $reflection->getTable()->getColumnsName());

        $orm = $this->newOrm('reinitialized_item (id INTEGER PRIMARY KEY, label TEXT NOT NULL, extra TEXT NULL)');
        $orm->getConnection()->execute("INSERT INTO reinitialized_item VALUES (1, 'initial', NULL)");

        $this->assertSame($orm->getSchemaContainer()->getTable('reinitialized_item'), $reflection->getTable());

        $item = ReinitializedItem::find(1);
        $item->extra = 'added';
        $item->save();

        $this->assertSame(['added'], $orm->getConnection()->fetchColumn('SELECT extra FROM reinitialized_item'));
    }

    public function testVersionColumnIsCheckedAgainstTheSchemaOfTheCurrentOrm(): void
    {
        $reflection = ReflectionEntity::get(ReinitializedVersionedItem::class);

        $this->newOrm('reinitialized_versioned_item (id INTEGER PRIMARY KEY, version INTEGER NOT NULL)');
        $this->assertSame('version', $reflection->getVersionColumn());

        $this->newOrm('reinitialized_versioned_item (id INTEGER PRIMARY KEY, version TEXT NOT NULL)');

        $this->expectException(OrmException::class);
        $this->expectExceptionMessage('must be an integer column');

        $reflection->getVersionColumn();
    }

    public function testStorageTypeFollowsTheColumnOfTheCurrentOrm(): void
    {
        // Same timezone object and same #[Type] for both ORMs: only the column differs.
        $utc = new DateTimeZone('UTC');
        $reflection = ReflectionEntity::get(ReinitializedDatedItem::class);
        $date = new DateTimeImmutable('2026-01-15 00:30:00');

        $this->newOrm('reinitialized_dated_item (id INTEGER PRIMARY KEY, happened DATETIME NULL)', $utc);
        $this->assertSame('2026-01-14 23:30:00', $reflection->getType('happened')->toSchema($date));

        // A DATE column is not converted to the storage timezone.
        $this->newOrm('reinitialized_dated_item (id INTEGER PRIMARY KEY, happened DATE NULL)', $utc);
        $this->assertSame('2026-01-15 00:30:00', $reflection->getType('happened')->toSchema($date));
    }

    public function testTypeDeclaredByTheCurrentOrmReplacesTheStringFallback(): void
    {
        $reflection = ReflectionEntity::get(ReinitializedPricedItem::class);

        $this->newOrm(self::PRICED_ITEM);
        $this->assertInstanceOf(StringType::class, $reflection->getType('price'));

        $type = new NumericType();
        $this->newOrm(self::PRICED_ITEM)->getTypes()->add('money', $type);

        $this->assertSame($type, $reflection->getType('price'));
    }

    public function testTypeAddedAfterTheStringFallbackIsUsed(): void
    {
        $reflection = ReflectionEntity::get(ReinitializedPricedItem::class);

        $orm = $this->newOrm(self::PRICED_ITEM);
        $this->assertInstanceOf(StringType::class, $reflection->getType('price'));

        $type = new NumericType();
        $orm->getTypes()->add('money', $type);

        $this->assertSame($type, $reflection->getType('price'));
    }

    public function testStringFallbackIsNotSerializedAsADeclaredType(): void
    {
        $reflection = ReflectionEntity::get(ReinitializedPricedItem::class);

        $this->newOrm(self::PRICED_ITEM);
        $reflection->getType('price');

        $this->assertSame([], $reflection->__serialize()['types']);
    }
}

#[OrmAttribute\Table('reinitialized_item', 'main')]
class ReinitializedItem extends MagicEntity
{
}

#[OrmAttribute\Table('reinitialized_versioned_item', 'main')]
#[OrmAttribute\Version('version')]
class ReinitializedVersionedItem extends MagicEntity
{
}

#[OrmAttribute\Table('reinitialized_dated_item', 'main')]
#[OrmAttribute\Type('happened', DateTimeType::class)]
class ReinitializedDatedItem extends MagicEntity
{
}

#[OrmAttribute\Table('reinitialized_priced_item', 'main')]
class ReinitializedPricedItem extends MagicEntity
{
}
