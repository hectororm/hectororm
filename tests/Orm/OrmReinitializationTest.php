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

use Hector\Connection\Connection;
use Hector\Orm\Attributes as OrmAttribute;
use Hector\Orm\Entity\MagicEntity;
use Hector\Orm\Entity\ReflectionEntity;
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
    private ?Orm $previousOrm;

    protected function setUp(): void
    {
        $this->previousOrm = Orm::$instance;
        Orm::$instance = null;
    }

    protected function tearDown(): void
    {
        Orm::$instance = $this->previousOrm;
    }

    private function newConnection(): Connection
    {
        $connection = new Connection('sqlite::memory:');
        $connection->execute('CREATE TABLE reinitialized_item (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');
        $connection->execute("INSERT INTO reinitialized_item VALUES (1, 'initial')");

        return $connection;
    }

    private function newOrm(Connection $connection): Orm
    {
        Orm::$instance = null;

        return new Orm(
            $connection,
            new SchemaContainer([...(new Sqlite($connection))->generateSchemas('main')]),
        );
    }

    public function testReflectionUsesTheMapperOfTheCurrentOrm(): void
    {
        $firstOrm = $this->newOrm($this->newConnection());
        $firstMapper = ReflectionEntity::get(ReinitializedItem::class)->getMapper();

        $secondOrm = $this->newOrm($this->newConnection());
        $secondMapper = ReflectionEntity::get(ReinitializedItem::class)->getMapper();

        $this->assertSame($firstOrm->getMapper(ReinitializedItem::class), $firstMapper);
        $this->assertSame($secondOrm->getMapper(ReinitializedItem::class), $secondMapper);
        $this->assertNotSame($firstMapper, $secondMapper);
    }

    public function testSaveUpdatesAnEntityLoadedAfterReinitialization(): void
    {
        foreach (['first', 'second'] as $label) {
            $connection = $this->newConnection();
            $orm = $this->newOrm($connection);

            $item = ReinitializedItem::find(1);
            $this->assertSame(EntityStorage::STATUS_NONE, $orm->getStatus($item));

            $item->label = $label;
            $item->save();

            $this->assertSame(
                [$label],
                $connection->fetchColumn('SELECT label FROM reinitialized_item'),
            );
        }
    }
}

#[OrmAttribute\Table('reinitialized_item', 'main')]
class ReinitializedItem extends MagicEntity
{
}
