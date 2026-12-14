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
use Hector\DataTypes\Type\UuidType;
use Hector\Orm\Attributes as OrmAttribute;
use Hector\Orm\Entity\MagicEntity;
use Hector\Orm\Orm;
use Hector\Pagination\Request\CursorPaginationRequest;
use Hector\Query\Statement\Raw;
use Hector\Schema\Generator\MySQL;
use Hector\Schema\Generator\Sqlite;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Binary UUID keys through the predicates and writes the ORM builds itself.
 *
 * Storage classes only exist on SQLite: MySQL compares a BINARY(16) column to the bound bytes either way.
 */
class UuidBindingTest extends TestCase
{
    private const A = 'a1b40c5c-e2a4-4b5c-990b-5feacdbdbe61';
    private const B = 'b2184128-7427-48e0-b37d-f7d4891012c6';
    private const C = 'c3f3c0de-0b1d-4e6f-8a9b-0c1d2e3f4a5b';
    private const TABLES = ['uuid_parent_role', 'uuid_child', 'uuid_role', 'uuid_parent'];
    private const BINARY_COLUMNS = [
        'uuid_parent' => 'id',
        'uuid_child' => 'parent_id',
        'uuid_parent_role' => 'parent_id',
    ];

    private ?Connection $connection = null;
    private ?Orm $previousOrm;

    protected function setUp(): void
    {
        $this->previousOrm = Orm::$instance;
        Orm::$instance = null;
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            $this->connection?->execute('DROP TABLE IF EXISTS ' . $table);
        }
        $this->connection = null;
        Orm::$instance = $this->previousOrm;
    }

    public static function drivers(): array
    {
        return [
            'sqlite' => ['sqlite'],
            'mysql' => ['mysql'],
        ];
    }

    /** @dataProvider drivers */
    public function testDefaultBindingIsUnchanged(string $driver): void
    {
        $this->boot($driver);
        $this->seed(TextUuidParent::class, TextUuidChild::class);
        $this->assertStorage('text');

        $parent = TextUuidParent::find(self::bytes(self::A));
        $child = TextUuidChild::find(1);
        $this->assertSame('a', $parent->label);
        $this->assertSame(self::A, $child->parent->id);
        $this->assertSame([1], $this->ids($parent->children));
        $this->assertSame(['a', 'b', 'c'], $this->paginate(TextUuidParent::class));

        $child->label = 'edit';
        $child->save();
        $parent->label = 'edit';
        $parent->save();
        $this->assertSame(['edit', 'b', 'c'], $this->labels('uuid_parent'));
        $this->assertSame(['edit', 'y'], $this->labels('uuid_child'));
        $this->assertSame(2, $this->rowCount('uuid_child WHERE parent_id IS NOT NULL'));
        $this->assertStorage('text');

        $child->delete();
        $parent->delete();
        $this->assertSame(['b', 'c'], $this->labels('uuid_parent'));
        $this->assertSame(['y'], $this->labels('uuid_child'));
    }

    /** @dataProvider drivers */
    public function testParentIsKeptOnUnrelatedEdit(string $driver): void
    {
        $this->boot($driver);
        $this->seed();

        $lazy = UuidChild::find(1);
        $eager = UuidChild::query()->with(['parent'])->find(2);
        foreach ([[$lazy, self::A], [$eager, self::B]] as [$child, $parentId]) {
            $this->assertSame($parentId, $child->parent?->id);

            $child->label = 'edit';
            $child->save();
            $this->assertSame($parentId, $child->parent_id);
        }

        $this->assertSame(2, $this->rowCount('uuid_child WHERE parent_id IS NOT NULL'));
        $this->assertStorage('blob');
    }

    /** @dataProvider drivers */
    public function testChildrenAreFoundFromParent(string $driver): void
    {
        $this->boot($driver);
        $this->seed();

        $parent = UuidParent::query()->where('label', 'a')->get();
        $this->assertSame([1], $this->ids($parent->children));
        $this->assertSame(1, $parent->onlyChild?->id);

        $children = [];
        foreach (UuidParent::query()->with(['children'])->orderBy('label')->all() as $parent) {
            $children[] = $this->ids($parent->children);
        }
        $this->assertSame([[1], [2], []], $children);
    }

    /** @dataProvider drivers */
    public function testManyToManyAttachReloadDetach(string $driver): void
    {
        $this->boot($driver);
        $this->seed();

        $parent = UuidParent::query()->where('label', 'a')->get();
        $parent->roles[] = UuidRole::find(1);
        $parent->save();
        $this->assertSame(1, $this->rowCount('uuid_parent_role'));
        $this->assertStorage('blob');

        $parent = UuidParent::query()->where('label', 'a')->get();
        $this->assertSame([1], $this->ids($parent->roles));
        $this->assertSame([], $this->ids(UuidParent::query()->where('label', 'b')->get()->roles));
        $parent->save();
        $this->assertSame(1, $this->rowCount('uuid_parent_role'));

        unset($parent->roles[0]);
        $parent->save();
        $this->assertSame(0, $this->rowCount('uuid_parent_role'));
    }

    /** @dataProvider drivers */
    public function testFindByPrimaryKey(string $driver): void
    {
        $this->boot($driver);
        $this->seed();
        $link = new UuidParentRole();
        $link->parent_id = self::B;
        $link->role_id = 2;
        $link->save();

        $this->assertSame('a', UuidParent::find(self::bytes(self::A))?->label);
        $this->assertSame(
            ['a', 'c'],
            $this->sorted(UuidParent::find(self::bytes(self::A), self::bytes(self::C))->column('label')),
        );
        $this->assertSame(['b'], UuidParent::findAll(self::bytes(self::B))->column('label')->getArrayCopy());
        $this->assertSame(2, UuidParentRole::find([self::bytes(self::B), 2])?->role_id);
        $this->assertNull(UuidParentRole::find([self::bytes(self::A), 2]));
    }

    /** @dataProvider drivers */
    public function testCursorPagination(string $driver): void
    {
        $this->boot($driver);
        $this->seed();

        $this->assertSame(['a', 'b', 'c'], $this->paginate(UuidParent::class));

        $second = UuidParent::query()->orderBy('id')->paginate(
            new CursorPaginationRequest(1, ['id' => self::bytes(self::A)]),
        );
        $previous = UuidParent::query()->orderBy('id')->paginate(new CursorPaginationRequest(
            1,
            $second->getPreviousPosition(),
            CursorPaginationRequest::DIRECTION_BACKWARD,
        ));
        $this->assertSame(['a'], array_column($previous->getItems(), 'label'));
    }

    public function testCursorKeyOutsideTheTableIsBoundAsIs(): void
    {
        $this->boot('sqlite');
        $this->seed();

        $builder = UuidParent::query()->column(new Raw('upper(label)'), 'shout')->orderBy('shout');
        $page = $builder->paginate(new CursorPaginationRequest(2, ['shout' => 'A']));

        $this->assertSame(['b', 'c'], array_column($page->getItems(), 'label'));
    }

    public function testLegacyTextValuesAreConvertedBeforeOptingIn(): void
    {
        $this->boot('sqlite');
        $this->seed(TextUuidParent::class, TextUuidChild::class);
        $link = new TextUuidParentRole();
        $link->parent_id = self::A;
        $link->role_id = 1;
        $link->save();
        $this->assertStorage('text');

        $this->connection->transaction(function (): void {
            $this->connection->execute('PRAGMA defer_foreign_keys = ON');
            foreach (self::BINARY_COLUMNS as $table => $column) {
                $this->connection->execute(
                    "UPDATE $table SET $column = CAST($column AS BLOB) WHERE typeof($column) = 'text'",
                );
            }
        });
        $this->assertStorage('blob');
        $this->assertSame([], $this->connection->fetchAll('PRAGMA foreign_key_check'));

        $parent = UuidParent::find(self::bytes(self::B));
        $parent->label = 'edit';
        $parent->save();
        $this->assertSame(['a', 'edit', 'c'], $this->labels('uuid_parent'));
        $this->assertSame([1], $this->ids(UuidParent::find(self::bytes(self::A))->roles));
        $this->assertSame(self::A, UuidChild::find(1)->parent?->id);

        UuidParent::find(self::bytes(self::C))->delete();
        $this->assertSame(['a', 'edit'], $this->labels('uuid_parent'));
    }

    public function testConversionFailsWithoutChangeWhenBlobTwinExists(): void
    {
        $this->boot('sqlite');
        $this->seed(TextUuidParent::class, TextUuidChild::class);
        // Rows a and b are converted before the statement reaches the duplicate of c.
        $twin = new UuidParent();
        $twin->id = self::C;
        $twin->label = 'twin';
        $twin->save();
        $before = $this->connection->fetchAll('SELECT typeof(id) AS storage, label FROM uuid_parent ORDER BY label');
        $this->assertSame(['text', 'text', 'text', 'blob'], array_column($before, 'storage'));

        try {
            $this->connection->execute("UPDATE uuid_parent SET id = CAST(id AS BLOB) WHERE typeof(id) = 'text'");
            $this->fail('Conversion must fail on a duplicated key');
        } catch (PDOException $exception) {
            $this->assertStringContainsString('UNIQUE constraint failed: uuid_parent.id', $exception->getMessage());
        }

        $this->assertSame(
            $before,
            $this->connection->fetchAll('SELECT typeof(id) AS storage, label FROM uuid_parent ORDER BY label'),
        );
    }

    private function boot(string $driver): void
    {
        $dsn = 'sqlite::memory:';
        if ('mysql' === $driver) {
            $dsn = getenv('MYSQL_DSN');
            if (false === $dsn || '' === $dsn) {
                $this->markTestSkipped('MYSQL_DSN is required');
            }
        }

        $this->connection = new Connection($dsn);
        $binary = 'BINARY(16)';
        $schema = 'main';
        $generator = new Sqlite($this->connection);
        if ('mysql' === $driver) {
            $schema = $this->connection->fetchOne('SELECT DATABASE() AS name')['name'];
            $generator = new MySQL($this->connection);
        }
        if ('sqlite' === $driver) {
            $binary = 'BLOB';
            $this->connection->execute('PRAGMA foreign_keys = ON');
        }

        foreach (self::TABLES as $table) {
            $this->connection->execute('DROP TABLE IF EXISTS ' . $table);
        }
        $this->connection->execute("CREATE TABLE uuid_parent (id $binary NOT NULL PRIMARY KEY, label VARCHAR(20))");
        $this->connection->execute(
            "CREATE TABLE uuid_child (id INTEGER NOT NULL PRIMARY KEY, parent_id $binary NULL, label VARCHAR(20), "
            . 'FOREIGN KEY (parent_id) REFERENCES uuid_parent (id))',
        );
        $this->connection->execute('CREATE TABLE uuid_role (id INTEGER NOT NULL PRIMARY KEY, name VARCHAR(20))');
        $this->connection->execute(
            "CREATE TABLE uuid_parent_role (parent_id $binary NOT NULL, role_id INTEGER NOT NULL, "
            . 'PRIMARY KEY (parent_id, role_id), FOREIGN KEY (parent_id) REFERENCES uuid_parent (id), '
            . 'FOREIGN KEY (role_id) REFERENCES uuid_role (id))',
        );
        $this->connection->execute("INSERT INTO uuid_role (id, name) VALUES (1, 'r1'), (2, 'r2')");

        new Orm($this->connection, $generator->generateSchemas($schema));
    }

    /**
     * Parents a, b and c; child 1 of a and child 2 of b.
     */
    private function seed(string $parentClass = UuidParent::class, string $childClass = UuidChild::class): void
    {
        foreach (['a' => self::A, 'b' => self::B, 'c' => self::C] as $label => $id) {
            $parent = new $parentClass();
            $parent->id = $id;
            $parent->label = $label;
            $parent->save();
        }

        foreach ([1 => self::A, 2 => self::B] as $id => $parentId) {
            $child = new $childClass();
            $child->id = $id;
            $child->parent_id = $parentId;
            $child->label = 1 === $id ? 'x' : 'y';
            $child->save();
        }
    }

    private function paginate(string $class): array
    {
        $labels = [];
        $position = null;
        do {
            $page = $class::query()->orderBy('id')->paginate(new CursorPaginationRequest(1, $position));
            array_push($labels, ...array_column($page->getItems(), 'label'));
            $position = $page->getNextPosition();
        } while (null !== $position && count($labels) < 5);

        return $labels;
    }

    private function assertStorage(string $expected): void
    {
        if ('sqlite' !== $this->connection->getDriverName()) {
            return;
        }

        foreach (self::BINARY_COLUMNS as $table => $column) {
            $storages = $this->connection->fetchAll("SELECT DISTINCT typeof($column) AS storage FROM $table");
            $this->assertSame([], array_diff(array_column($storages, 'storage'), [$expected]), $table);
        }
    }

    private function rowCount(string $from): int
    {
        return (int)$this->connection->fetchOne('SELECT COUNT(*) AS nb FROM ' . $from)['nb'];
    }

    private function labels(string $table): array
    {
        return array_column($this->connection->fetchAll("SELECT label FROM $table ORDER BY id"), 'label');
    }

    private function ids(iterable $entities): array
    {
        return $this->sorted(array_map(fn($entity): int => (int)$entity->id, [...$entities]));
    }

    private function sorted(iterable $values): array
    {
        $values = [...$values];
        sort($values);

        return $values;
    }

    private static function bytes(string $uuid): string
    {
        return hex2bin(str_replace('-', '', $uuid));
    }
}

#[OrmAttribute\Table('uuid_parent')]
#[OrmAttribute\Type('id', UuidType::class, storage: 'binary', bindAsBlob: true)]
#[OrmAttribute\HasMany(UuidChild::class, 'children', ['id' => 'parent_id'])]
#[OrmAttribute\HasOneChild(UuidChild::class, 'onlyChild', ['id' => 'parent_id'])]
#[OrmAttribute\BelongsToMany(UuidRole::class, 'roles', 'uuid_parent_role', ['id' => 'parent_id'], ['role_id' => 'id'])]
class UuidParent extends MagicEntity
{
}

#[OrmAttribute\Table('uuid_child')]
#[OrmAttribute\Type('parent_id', UuidType::class, storage: 'binary', bindAsBlob: true)]
#[OrmAttribute\HasOne(UuidParent::class, 'parent', ['parent_id' => 'id'])]
class UuidChild extends MagicEntity
{
}

#[OrmAttribute\Table('uuid_role')]
class UuidRole extends MagicEntity
{
}

#[OrmAttribute\Table('uuid_parent_role')]
#[OrmAttribute\Type('parent_id', UuidType::class, storage: 'binary', bindAsBlob: true)]
class UuidParentRole extends MagicEntity
{
}

#[OrmAttribute\Table('uuid_parent')]
#[OrmAttribute\Type('id', UuidType::class, storage: 'binary')]
#[OrmAttribute\HasMany(TextUuidChild::class, 'children', ['id' => 'parent_id'])]
class TextUuidParent extends MagicEntity
{
}

#[OrmAttribute\Table('uuid_child')]
#[OrmAttribute\Type('parent_id', UuidType::class, storage: 'binary')]
#[OrmAttribute\HasOne(TextUuidParent::class, 'parent', ['parent_id' => 'id'])]
class TextUuidChild extends MagicEntity
{
}

#[OrmAttribute\Table('uuid_parent_role')]
#[OrmAttribute\Type('parent_id', UuidType::class, storage: 'binary')]
class TextUuidParentRole extends MagicEntity
{
}
