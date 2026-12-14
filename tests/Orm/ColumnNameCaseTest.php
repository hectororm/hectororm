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
use Hector\Schema\Generator\MySQL;
use Hector\Schema\Generator\Sqlite;
use PHPUnit\Framework\TestCase;

/**
 * Column names written in another letter case than the physical column: the database resolves them.
 */
class ColumnNameCaseTest extends TestCase
{
    public const KIND = "\xd1\x5c\x0d\xe0\x00\x00\x40\x00\x80\x00\x00\x00\x00\x00\x00\x01";
    private const TABLES = ['case_note', 'case_parent'];

    private ?Connection $connection = null;
    private ?Orm $previousOrm;
    private string $keyPlaceholder;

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

    public static function mappings(): array
    {
        $integers = [IntCaseParent::class, IntCaseParentByPrimary::class, [1, 2, 3], 'parent', 'other'];
        $uuids = [
            UuidCaseParent::class,
            UuidCaseParentByPrimary::class,
            array_map('hex2bin', [
                'a1b40c5ce2a44b5c990b5feacdbdbe61',
                'b2184128742748e0b37df7d4891012c6',
                'c3f3c0de0b1d4e6f8a9b0c1d2e3f4a5b',
            ]),
            self::KIND,
            strrev(self::KIND),
        ];

        return [
            'sqlite, integer keys' => ['sqlite', ...$integers],
            'sqlite, binary UUID keys bound as BLOB' => ['sqlite', ...$uuids],
            'mysql, integer keys' => ['mysql', ...$integers],
            'mysql, binary UUID keys bound as BLOB' => ['mysql', ...$uuids],
        ];
    }

    /** @dataProvider mappings */
    public function testNamesInAnotherCaseAreResolved(
        string $driver,
        string $parent,
        string $parentByPrimary,
        array $keys,
        int|string $kind,
        int|string $otherKind,
    ): void {
        $this->boot($driver, is_string($kind) && 16 === strlen($kind));
        [$a, $b, $c] = $keys;
        foreach (['a' => $a, 'b' => $b, 'c' => $c] as $label => $key) {
            $this->insert('case_parent', ['Id' => $key], ['label' => $label]);
        }
        $this->insert('case_note', ['Kind' => $kind, 'Owner_Id' => $a], ['id' => 1]);
        $this->insert('case_note', ['Kind' => $kind, 'Owner_Id' => $b], ['id' => 2]);
        $this->insert('case_note', ['Kind' => $otherKind, 'Owner_Id' => $a], ['id' => 3]);

        // Discriminator "kind" of column "Kind".
        $this->assertSame([1], $this->ids($parent::find($a)->notes));
        $notes = [];
        foreach ($parent::query()->with(['notes'])->orderBy('label')->all() as $entity) {
            $notes[] = $this->ids($entity->notes);
        }
        $this->assertSame([[1], [2], []], $notes);

        // Primary key "id" of column "Id".
        $this->assertSame('a', $parentByPrimary::find($a)?->label);
        $this->assertSame(['a', 'c'], $this->labels($parentByPrimary::find($a, $c)));
        $this->assertSame(['b'], $this->labels($parentByPrimary::findAll($b)));

        // Cursor key "id" of column "Id".
        $page = $parent::query()->orderBy('id')->paginate(new CursorPaginationRequest(2, ['id' => $a]));
        $this->assertSame(['b', 'c'], $this->labels($page->getItems()));
    }

    private function boot(string $driver, bool $binary): void
    {
        $dsn = 'sqlite::memory:';
        if ('mysql' === $driver) {
            $dsn = getenv('MYSQL_DSN');
            if (false === $dsn || '' === $dsn) {
                $this->markTestSkipped('MYSQL_DSN is required');
            }
        }

        $this->connection = new Connection($dsn);
        $schema = 'main';
        $generator = new Sqlite($this->connection);
        if ('mysql' === $driver) {
            $schema = $this->connection->fetchOne('SELECT DATABASE() AS name')['name'];
            $generator = new MySQL($this->connection);
        }
        $key = 'INTEGER';
        $kind = 'VARCHAR(20)';
        $this->keyPlaceholder = '?';
        if (true === $binary) {
            $key = $kind = 'mysql' === $driver ? 'BINARY(16)' : 'BLOB';
            // SQLite would store a bound string as TEXT.
            $this->keyPlaceholder = 'mysql' === $driver ? '?' : 'CAST(? AS BLOB)';
        }

        foreach (self::TABLES as $table) {
            $this->connection->execute('DROP TABLE IF EXISTS ' . $table);
        }
        $this->connection->execute("CREATE TABLE case_parent (Id $key NOT NULL PRIMARY KEY, label VARCHAR(20))");
        $this->connection->execute(
            "CREATE TABLE case_note (id INTEGER NOT NULL PRIMARY KEY, Kind $kind NULL, Owner_Id $key NULL)",
        );

        new Orm($this->connection, $generator->generateSchemas($schema));
    }

    /**
     * Insert a row without the ORM.
     */
    private function insert(string $table, array $keys, array $values): void
    {
        $placeholders = [...array_fill(0, count($keys), $this->keyPlaceholder), ...array_fill(0, count($values), '?')];

        $this->connection->execute(
            sprintf(
                'INSERT INTO %s (%s) VALUES (%s)',
                $table,
                implode(', ', [...array_keys($keys), ...array_keys($values)]),
                implode(', ', $placeholders),
            ),
            [...array_values($keys), ...array_values($values)],
        );
    }

    private function ids(iterable $entities): array
    {
        $ids = [];
        foreach ($entities as $entity) {
            $ids[] = (int)$entity->id;
        }
        sort($ids);

        return $ids;
    }

    private function labels(iterable $entities): array
    {
        $labels = [];
        foreach ($entities as $entity) {
            $labels[] = $entity->label;
        }
        sort($labels);

        return $labels;
    }
}

#[OrmAttribute\Table('case_parent')]
#[OrmAttribute\MorphMany(IntCaseNote::class, 'notes', ['Id' => 'Owner_Id'], ['kind' => 'parent'])]
class IntCaseParent extends MagicEntity
{
}

#[OrmAttribute\Table('case_parent')]
#[OrmAttribute\Primary('id')]
class IntCaseParentByPrimary extends MagicEntity
{
}

#[OrmAttribute\Table('case_note')]
class IntCaseNote extends MagicEntity
{
}

#[OrmAttribute\Table('case_parent')]
#[OrmAttribute\Type('Id', UuidType::class, storage: 'binary', bindAsBlob: true)]
#[OrmAttribute\MorphMany(UuidCaseNote::class, 'notes', ['Id' => 'Owner_Id'], ['kind' => ColumnNameCaseTest::KIND])]
class UuidCaseParent extends MagicEntity
{
}

#[OrmAttribute\Table('case_parent')]
#[OrmAttribute\Primary('id')]
#[OrmAttribute\Type('Id', UuidType::class, storage: 'binary', bindAsBlob: true)]
class UuidCaseParentByPrimary extends MagicEntity
{
}

#[OrmAttribute\Table('case_note')]
#[OrmAttribute\Type('Kind', UuidType::class, storage: 'binary', bindAsBlob: true)]
#[OrmAttribute\Type('Owner_Id', UuidType::class, storage: 'binary', bindAsBlob: true)]
class UuidCaseNote extends MagicEntity
{
}
