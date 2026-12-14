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
use Hector\DataTypes\Type\StringType;
use Hector\DataTypes\Type\UuidType;
use Hector\Orm\Attributes as OrmAttribute;
use Hector\Orm\Entity\MagicEntity;
use Hector\Orm\Entity\ReflectionEntity;
use Hector\Orm\Mapper\MagicMapper;
use Hector\Orm\Orm;
use Hector\Orm\Tests\Fake\Enum\IntKey;
use Hector\Orm\Tests\Fake\Enum\UuidKey;
use Hector\Orm\Tests\Fake\Type\BlobType;
use Hector\Orm\Tests\Fake\Type\EnumBlobType;
use Hector\Pagination\Request\CursorPaginationRequest;
use Hector\Query\Statement\Raw;
use Hector\Schema\Generator\MySQL;
use Hector\Schema\Generator\Sqlite;
use PDO;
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
    public const KIND = "\xd1\x5c\x0d\xe0\x00\x00\x40\x00\x80\x00\x00\x00\x00\x00\x00\x01";
    private const TABLES = ['uuid_note', 'uuid_parent_role', 'uuid_child', 'uuid_role', 'uuid_parent'];
    // Referencing columns before the key they reference: the order of the documented conversion.
    private const BINARY_COLUMNS = [
        ['uuid_child', 'parent_id'],
        ['uuid_parent_role', 'parent_id'],
        ['uuid_note', 'owner_kind'],
        ['uuid_note', 'owner_id'],
        ['uuid_parent', 'id'],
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

    public static function textBindings(): array
    {
        return [
            'sqlite, bindAsBlob omitted' => ['sqlite', DefaultUuidParent::class, DefaultUuidChild::class],
            'sqlite, bindAsBlob false' => ['sqlite', TextUuidParent::class, TextUuidChild::class],
            'mysql, bindAsBlob omitted' => ['mysql', DefaultUuidParent::class, DefaultUuidChild::class],
            'mysql, bindAsBlob false' => ['mysql', TextUuidParent::class, TextUuidChild::class],
        ];
    }

    /** @dataProvider textBindings */
    public function testDefaultBindingIsUnchanged(string $driver, string $parentClass, string $childClass): void
    {
        $this->boot($driver);
        $this->ignoreDeprecationsOf($parentClass, $childClass);
        $this->seed($parentClass, $childClass);
        $this->assertStorage('text');

        $parent = $parentClass::find(self::bytes(self::A));
        $child = $childClass::find(1);
        $this->assertSame('a', $parent->label);
        $this->assertSame(self::A, $child->parent->id);
        $this->assertSame([1], $this->ids($parent->children));
        $this->assertSame(['a', 'b', 'c'], $this->paginate($parentClass));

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

    public function testTypeOnlyOverridingGetBindingTypeIsBoundAsBefore(): void
    {
        $this->boot('sqlite');
        $this->ignoreDeprecationsOf(
            DefaultUuidParent::class,
            DefaultUuidChild::class,
            LegacyUuidParent::class,
            LegacyUuidChild::class,
        );
        $this->seed(DefaultUuidParent::class, DefaultUuidChild::class);

        $child = LegacyUuidChild::find(1);
        $this->assertSame(self::A, $child->parent?->id);
        $child->label = 'edit';
        $child->save();
        $this->assertSame(2, $this->rowCount('uuid_child WHERE parent_id IS NOT NULL'));
        $this->assertStorage('text');

        $this->connection->execute(
            "INSERT INTO uuid_parent (id, label) VALUES (CAST(? AS BLOB), 'twin')",
            [self::bytes(self::B)],
        );
        $parent = LegacyUuidParent::query()->where('label', 'b')->get();
        $parent->label = 'edit';
        $parent->save();
        $this->assertSame(
            ['a' => 'text', 'c' => 'text', 'edit' => 'text', 'twin' => 'blob'],
            array_column(
                $this->connection->fetchAll('SELECT label, typeof(id) AS storage FROM uuid_parent ORDER BY label'),
                'storage',
                'label',
            ),
        );
    }

    public function testMetadataIsBuiltWithoutReadingGetBindingType(): void
    {
        // No ORM yet: a type may need it to answer getBindingType(), which the ORM never calls.
        new ReflectionEntity(OrmAwareUuidRole::class);

        $this->boot('sqlite');
        $role = new OrmAwareUuidRole();
        $role->id = 3;
        $role->name = 'r3';
        $role->save();

        $this->assertSame('r3', OrmAwareUuidRole::find(3)->name);
        $this->assertSame(3, $this->rowCount("uuid_role WHERE typeof(name) = 'text'"));
    }

    public function testCustomTypeOptsInWithMappedBindingType(): void
    {
        $this->boot('sqlite');

        $role = new BlobUuidRole();
        $role->id = 3;
        $role->name = 'r3';
        $role->save();

        $this->assertSame(
            ['r1' => 'text', 'r2' => 'text', 'r3' => 'blob'],
            array_column(
                $this->connection->fetchAll('SELECT name, typeof(name) AS storage FROM uuid_role ORDER BY id'),
                'storage',
                'name',
            ),
        );
        $this->assertSame('r3', BlobUuidRole::find(3)->name);
    }

    public function testBackedEnumIsBoundLikeItsValue(): void
    {
        if (PHP_VERSION_ID < 80100) {
            $this->markTestSkipped('Enum are not available on this PHP version.');
        }

        $this->boot('sqlite');
        $this->seed();
        $this->assertSame('a', UuidParent::find([UuidKey::A->value])?->label);
        $this->assertSame('a', UuidParent::find([UuidKey::A])?->label);
        $this->assertSame(['a'], [...UuidParent::findAll([UuidKey::A])->column('label')]);

        $copy = new EnumUuidParent();
        $copy->id = UuidKey::A;
        $copy->label = 'copy';
        try {
            $copy->save();
            $this->fail('An enum bound as TEXT duplicates the BLOB key');
        } catch (PDOException $exception) {
            $this->assertStringContainsString('UNIQUE constraint failed: uuid_parent.id', $exception->getMessage());
        }
        $this->assertSame(['a', 'b', 'c'], $this->labels('uuid_parent'));
    }

    public function testBackedEnumOfTypeWithoutOptInIsBoundAsBefore(): void
    {
        if (PHP_VERSION_ID < 80100) {
            $this->markTestSkipped('Enum are not available on this PHP version.');
        }

        $this->boot('sqlite');
        $this->ignoreDeprecationsOf(DefaultUuidParent::class, DefaultUuidChild::class);
        $this->seed(DefaultUuidParent::class, DefaultUuidChild::class);

        $this->assertSame('a', DefaultUuidParent::find([UuidKey::A])?->label);
        $this->assertSame('r1', UuidRole::find([IntKey::ONE])?->name);
    }

    public function testMetadataSerializedBeforeTheOptionBindsAsDefault(): void
    {
        $this->boot('sqlite');
        // ReflectionEntity of DefaultUuidParent as serialized by 1.7.0, before UuidType had the option.
        $reflection = unserialize(
            'O:34:"' . ReflectionEntity::class . '":9:{s:6:"entity";s:34:"' . DefaultUuidParent::class . '";'
            . 's:6:"mapper";s:29:"' . MagicMapper::class . '";s:5:"table";s:11:"uuid_parent";s:6:"schema";N;'
            . 's:10:"connection";s:7:"default";s:14:"primaryColumns";N;s:5:"types";a:1:{s:2:"id";'
            . 'O:30:"' . UuidType::class . '":1:{s:39:"' . "\0" . UuidType::class . "\0" . 'storage";s:6:"binary";}}'
            . 's:6:"hidden";a:0:{}s:7:"version";N;}'
        );

        $this->assertSame(self::bytes(self::A), $reflection->bindValue('id', self::bytes(self::A)));
    }

    /** @dataProvider drivers */
    public function testPolymorphicDiscriminator(string $driver): void
    {
        $this->boot($driver);
        $this->seed();
        foreach ([1 => 'a', 2 => 'b'] as $id => $label) {
            $note = new UuidNote();
            $note->id = $id;
            $note->label = 'n' . $id;
            $note->owner = UuidParent::query()->where('label', $label)->get();
            $note->save();
        }
        // Another kind of owner with the key of a.
        $other = new UuidNote();
        $other->id = 3;
        $other->label = 'other';
        $other->owner_kind = self::C;
        $other->owner_id = self::A;
        $other->save();
        $this->assertStorage('blob');

        $this->assertSame(self::A, UuidNote::find(1)->owner?->id);
        $this->assertNull(UuidNote::find(3)->owner);
        $this->assertSame([1], $this->ids(UuidParent::query()->where('label', 'a')->get()->notes));
        $notes = [];
        foreach (UuidParent::query()->with(['notes'])->orderBy('label')->all() as $parent) {
            $notes[] = $this->ids($parent->notes);
        }
        $this->assertSame([[1], [2], []], $notes);
        $this->assertSame([1], $this->ids(UuidNote::query()->where('owner.label', 'a')->all()));
        $this->assertSame(['a'], [...UuidParent::query()->where('notes.label', 'n1')->all()->column('label')]);
        $this->assertSame([], [...UuidParent::query()->where('notes.label', 'other')->all()->column('label')]);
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

    public static function onUpdateActions(): array
    {
        return [
            'no action' => [''],
            'restrict' => ['ON UPDATE RESTRICT'],
            'cascade' => ['ON UPDATE CASCADE'],
            'set null' => ['ON UPDATE SET NULL'],
        ];
    }

    /** @dataProvider onUpdateActions */
    public function testLegacyTextValuesAreConvertedBeforeOptingIn(string $onUpdate): void
    {
        $this->boot('sqlite', $onUpdate);
        $this->seed(TextUuidParent::class, TextUuidChild::class);
        $link = new TextUuidParentRole();
        $link->parent_id = self::A;
        $link->role_id = 1;
        $link->save();
        $this->assertStorage('text');

        $this->convert(self::BINARY_COLUMNS);
        $this->assertStorage('blob');
        $this->assertSame(2, $this->rowCount('uuid_child WHERE parent_id IS NOT NULL'));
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

    public static function conflictPolicies(): array
    {
        return [
            'default' => [''],
            'replace' => ['ON CONFLICT REPLACE'],
            'ignore' => ['ON CONFLICT IGNORE'],
        ];
    }

    /** @dataProvider conflictPolicies */
    public function testConversionFailsWithoutChangeWhenBlobTwinExists(string $onConflict): void
    {
        $this->boot('sqlite', onConflict: $onConflict);
        $this->seed(TextUuidParent::class, TextUuidChild::class);
        // Row a is converted before the statement reaches the duplicate of b, referenced by child 2.
        $twin = new UuidParent();
        $twin->id = self::B;
        $twin->label = 'twin';
        $twin->save();
        $state = fn(): array => $this->connection->fetchAll(
            'SELECT p.label, typeof(p.id) AS storage, typeof(c.parent_id) AS reference FROM uuid_parent AS p '
            . 'LEFT JOIN uuid_child AS c ON c.parent_id = p.id ORDER BY p.label',
        );
        $before = $state();
        $this->assertSame(
            [['a', 'text', 'text'], ['b', 'text', 'text'], ['c', 'text', 'null'], ['twin', 'blob', 'null']],
            array_map('array_values', $before),
        );

        try {
            $this->convert(self::BINARY_COLUMNS);
            $this->fail('Conversion must fail on a duplicated key');
        } catch (PDOException $exception) {
            $this->assertStringContainsString('UNIQUE constraint failed: uuid_parent.id', $exception->getMessage());
        }

        $this->assertSame($before, $state());
    }

    public function testIncompleteConversionIsRolledBack(): void
    {
        $this->boot('sqlite');
        $this->seed(TextUuidParent::class, TextUuidChild::class);

        // As a script: a failed COMMIT leaves the transaction open.
        $pdo = $this->connection->getPdo();
        $pdo->exec('BEGIN');
        $pdo->exec('PRAGMA defer_foreign_keys = ON');
        $pdo->exec("UPDATE OR ABORT uuid_parent SET id = CAST(id AS BLOB) WHERE typeof(id) = 'text'");
        try {
            $pdo->exec('COMMIT');
            $this->fail('A reference to a TEXT key must fail the commit');
        } catch (PDOException $exception) {
            $this->assertStringContainsString('FOREIGN KEY constraint failed', $exception->getMessage());
        }
        $this->assertSame(3, $this->rowCount("uuid_parent WHERE typeof(id) = 'blob'"));
        $pdo->exec('ROLLBACK');
        $this->assertStorage('text');

        try {
            $this->convert([['uuid_parent', 'id']]);
            $this->fail('A reference to a TEXT key must fail the commit');
        } catch (PDOException $exception) {
            $this->assertStringContainsString('FOREIGN KEY constraint failed', $exception->getMessage());
        }
        $this->assertFalse($this->connection->inTransaction());
        $this->assertStorage('text');
    }

    /**
     * The conversion documented in the README of the ORM.
     *
     * @param list<array{string, string}> $columns
     */
    private function convert(array $columns): void
    {
        $this->connection->transaction(function (Connection $connection) use ($columns): void {
            $connection->execute('PRAGMA defer_foreign_keys = ON');
            foreach ($columns as [$table, $column]) {
                $connection->execute(
                    "UPDATE OR ABORT $table SET $column = CAST($column AS BLOB) WHERE typeof($column) = 'text'",
                );
            }
        });
    }

    /**
     * Build the metadata of entities mapped as in 1.7: their deprecation notices are tested on their own.
     */
    private function ignoreDeprecationsOf(string ...$classes): void
    {
        set_error_handler(static fn(): bool => true, E_USER_DEPRECATED);
        try {
            array_map([ReflectionEntity::class, 'get'], $classes);
        } finally {
            restore_error_handler();
        }
    }

    private function boot(string $driver, string $onUpdate = '', string $onConflict = ''): void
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
        $this->connection->execute(
            "CREATE TABLE uuid_parent (id $binary NOT NULL PRIMARY KEY $onConflict, label VARCHAR(20))",
        );
        $this->connection->execute(
            "CREATE TABLE uuid_child (id INTEGER NOT NULL PRIMARY KEY, parent_id $binary NULL, label VARCHAR(20), "
            . "FOREIGN KEY (parent_id) REFERENCES uuid_parent (id) $onUpdate)",
        );
        $this->connection->execute(
            "CREATE TABLE uuid_note (id INTEGER NOT NULL PRIMARY KEY, owner_kind $binary NULL, "
            . "owner_id $binary NULL, label VARCHAR(20))",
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

        foreach (self::BINARY_COLUMNS as [$table, $column]) {
            $storages = $this->connection->fetchAll(
                "SELECT DISTINCT typeof($column) AS storage FROM $table WHERE $column IS NOT NULL",
            );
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
#[OrmAttribute\MorphMany(UuidNote::class, 'notes', ['id' => 'owner_id'], ['owner_kind' => UuidBindingTest::KIND])]
class UuidParent extends MagicEntity
{
}

#[OrmAttribute\Table('uuid_note')]
#[OrmAttribute\Type('owner_kind', UuidType::class, storage: 'binary', bindAsBlob: true)]
#[OrmAttribute\Type('owner_id', UuidType::class, storage: 'binary', bindAsBlob: true)]
#[OrmAttribute\MorphTo(UuidParent::class, 'owner', ['owner_id' => 'id'], ['owner_kind' => UuidBindingTest::KIND])]
class UuidNote extends MagicEntity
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
#[OrmAttribute\Type('id', UuidType::class, storage: 'binary', bindAsBlob: false)]
#[OrmAttribute\HasMany(TextUuidChild::class, 'children', ['id' => 'parent_id'])]
class TextUuidParent extends MagicEntity
{
}

#[OrmAttribute\Table('uuid_child')]
#[OrmAttribute\Type('parent_id', UuidType::class, storage: 'binary', bindAsBlob: false)]
#[OrmAttribute\HasOne(TextUuidParent::class, 'parent', ['parent_id' => 'id'])]
class TextUuidChild extends MagicEntity
{
}

#[OrmAttribute\Table('uuid_parent_role')]
#[OrmAttribute\Type('parent_id', UuidType::class, storage: 'binary', bindAsBlob: false)]
class TextUuidParentRole extends MagicEntity
{
}

/**
 * Mapped as before the option existed.
 */
#[OrmAttribute\Table('uuid_parent')]
#[OrmAttribute\Type('id', UuidType::class, storage: 'binary')]
#[OrmAttribute\HasMany(DefaultUuidChild::class, 'children', ['id' => 'parent_id'])]
class DefaultUuidParent extends MagicEntity
{
}

#[OrmAttribute\Table('uuid_child')]
#[OrmAttribute\Type('parent_id', UuidType::class, storage: 'binary')]
#[OrmAttribute\HasOne(DefaultUuidParent::class, 'parent', ['parent_id' => 'id'])]
class DefaultUuidChild extends MagicEntity
{
}

/**
 * A type written before the ORM applied any binding type: getBindingType() was never read.
 */
class LegacyBindingType extends UuidType
{
    public function getBindingType(): ?int
    {
        return PDO::PARAM_LOB;
    }
}

#[OrmAttribute\Table('uuid_parent')]
#[OrmAttribute\Type('id', LegacyBindingType::class, storage: 'binary')]
class LegacyUuidParent extends MagicEntity
{
}

#[OrmAttribute\Table('uuid_child')]
#[OrmAttribute\Type('parent_id', LegacyBindingType::class, storage: 'binary')]
#[OrmAttribute\HasOne(LegacyUuidParent::class, 'parent', ['parent_id' => 'id'])]
class LegacyUuidChild extends MagicEntity
{
}

#[OrmAttribute\Table('uuid_role')]
#[OrmAttribute\Type('name', BlobType::class)]
class BlobUuidRole extends MagicEntity
{
}

/**
 * A type written for 1.x may need the ORM to answer getBindingType().
 */
class OrmAwareBindingType extends StringType
{
    public function getBindingType(): ?int
    {
        return 'sqlite' === Orm::get()->getConnection()->getDriverInfo()->getDriver() ? PDO::PARAM_LOB : null;
    }
}

#[OrmAttribute\Table('uuid_role')]
#[OrmAttribute\Type('name', OrmAwareBindingType::class)]
class OrmAwareUuidRole extends MagicEntity
{
}

#[OrmAttribute\Table('uuid_parent')]
#[OrmAttribute\Type('id', EnumBlobType::class)]
class EnumUuidParent extends MagicEntity
{
}
