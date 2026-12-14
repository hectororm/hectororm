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

namespace Hector\Query\Tests;

use Generator;
use Hector\Connection\Bind\BindParam;
use Hector\Connection\Bind\BindParamList;
use Hector\Connection\Connection;
use Hector\Connection\Driver\DriverInfo;
use Hector\Pagination\CursorPagination;
use Hector\Pagination\OffsetPagination;
use Hector\Pagination\RangePagination;
use Hector\Pagination\Request\CursorPaginationRequest;
use Hector\Pagination\Request\OffsetPaginationRequest;
use Hector\Pagination\Request\PaginationRequestInterface;
use Hector\Pagination\Request\RangePaginationRequest;
use Hector\Query\Delete;
use Hector\Query\QueryBuilder;
use Hector\Query\Select;
use Hector\Query\Statement\Decrement;
use Hector\Query\Statement\Increment;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class QueryBuilderTest extends TestCase
{
    private ?Connection $connection = null;

    /**
     * Get connection.
     *
     * @return Connection
     */
    private function getConnection(): Connection
    {
        if (null !== $this->connection) {
            return $this->connection;
        }

        return $this->connection = new Connection('sqlite:' . realpath(__DIR__ . '/test.sqlite'));
    }

    public function testFetchOne(): void
    {
        $queryBuilder = new QueryBuilder($this->getConnection());

        $result = $queryBuilder->from('`table`')->columns('*')->fetchOne();

        $this->assertNotNull($result);
        $this->assertArrayHasKey('table_id', $result);
    }

    /**
     * Connection recording fetch statements, with a fake driver.
     *
     * @param string $driver
     * @param string $version
     *
     * @return Connection
     */
    private function getRecordingConnection(string $driver = 'mysql', string $version = '8.0.0'): Connection
    {
        return new class($driver, $version, 'sqlite:' . realpath(__DIR__ . '/test.sqlite')) extends Connection {
            public array $statements = [];

            public function __construct(private string $fakeDriver, private string $fakeVersion, string $dsn)
            {
                parent::__construct($dsn);
            }

            public function getDriverInfo(): DriverInfo
            {
                return new DriverInfo($this->fakeDriver, $this->fakeVersion);
            }

            public function fetchOne(string $statement, BindParamList|array $input_parameters = []): ?array
            {
                $this->statements[] = $statement;
                return null;
            }

            public function yieldAll(string $statement, BindParamList|array $input_parameters = []): Generator
            {
                $this->statements[] = $statement;
                yield from [];
            }

            public function yieldColumn(
                string $statement,
                BindParamList|array $input_parameters = [],
                int $column = 0
            ): Generator {
                $this->statements[] = $statement;
                yield from [];
            }
        };
    }

    /**
     * Collect user deprecations triggered by a callback.
     *
     * @param callable $callback
     *
     * @return string[]
     */
    private function collectDeprecations(callable $callback): array
    {
        $deprecations = [];
        set_error_handler(
            function (int $errno, string $errstr) use (&$deprecations): bool {
                $deprecations[] = $errstr;
                return true;
            },
            E_USER_DEPRECATED
        );

        try {
            $callback();
        } finally {
            restore_error_handler();
        }

        return $deprecations;
    }

    /**
     * @dataProvider forUpdateProvider
     */
    public function testForUpdate(string $driver, string $version, bool $skipLocked, string $expectedSuffix): void
    {
        $connection = $this->getRecordingConnection($driver, $version);
        $queryBuilder = new QueryBuilder($connection);
        $queryBuilder->from('`table`')->columns('*');

        $this->assertSame($queryBuilder, $queryBuilder->forUpdate($skipLocked));

        $deprecations = $this->collectDeprecations(function () use ($queryBuilder): void {
            $queryBuilder->fetchOne();
            iterator_to_array($queryBuilder->fetchAll());
            iterator_to_array($queryBuilder->fetchColumn());
        });

        $this->assertSame([], $deprecations);
        $this->assertSame(
            array_fill(0, 3, 'SELECT * FROM `table`' . $expectedSuffix),
            $connection->statements,
        );
    }

    public function forUpdateProvider(): array
    {
        return [
            'mysql 8.0' => ['mysql', '8.0.30', false, ' FOR UPDATE'],
            'mysql 8.0 skip locked' => ['mysql', '8.0.30', true, ' FOR UPDATE SKIP LOCKED'],
            'mysql 5.7 skip locked' => ['mysql', '5.7.40', true, ' FOR UPDATE'],
            'mariadb 10.6 skip locked' => ['mariadb', '10.6.0', true, ' FOR UPDATE SKIP LOCKED'],
            'pgsql' => ['pgsql', '16.0', false, ' FOR UPDATE'],
            'sqlite' => ['sqlite', '3.45.0', false, ''],
            'sqlite skip locked' => ['sqlite', '3.45.0', true, ''],
        ];
    }

    /**
     * @dataProvider forShareProvider
     */
    public function testForShare(string $driver, string $version, bool $skipLocked, string $expectedSuffix): void
    {
        $connection = $this->getRecordingConnection($driver, $version);
        $queryBuilder = new QueryBuilder($connection);
        $queryBuilder->from('`table`')->columns('*');

        $this->assertSame($queryBuilder, $queryBuilder->forShare($skipLocked));

        $queryBuilder->fetchOne();
        iterator_to_array($queryBuilder->fetchAll());
        iterator_to_array($queryBuilder->fetchColumn());

        $this->assertSame(
            array_fill(0, 3, 'SELECT * FROM `table`' . $expectedSuffix),
            $connection->statements,
        );
    }

    public function forShareProvider(): array
    {
        return [
            'mysql 8.0' => ['mysql', '8.0.30', false, ' FOR SHARE'],
            'mysql 8.0 skip locked' => ['mysql', '8.0.30', true, ' FOR SHARE SKIP LOCKED'],
            'mysql 5.7 skip locked' => ['mysql', '5.7.40', true, ' LOCK IN SHARE MODE'],
            'mariadb 10.5 skip locked' => ['mariadb', '10.5.0', true, ' LOCK IN SHARE MODE'],
            'mariadb 10.6 skip locked' => ['mariadb', '10.6.0', true, ' LOCK IN SHARE MODE SKIP LOCKED'],
            'pgsql' => ['pgsql', '16.0', false, ' FOR SHARE'],
            'sqlite' => ['sqlite', '3.45.0', true, ''],
        ];
    }

    public function testForShareIsNotAppliedToCountExistsAndPagination(): void
    {
        $connection = $this->getRecordingConnection();
        $queryBuilder = new QueryBuilder($connection);
        $queryBuilder->from('`table`')->orderBy('table_id')->forShare();

        $queryBuilder->count();
        $queryBuilder->exists();
        $queryBuilder->paginate(new OffsetPaginationRequest(page: 1, perPage: 2), withTotal: true)->getTotal();

        $this->assertNotEmpty($connection->statements);
        foreach ($connection->statements as $statement) {
            $this->assertStringNotContainsString('SHARE', $statement);
        }

        $queryBuilder->fetchOne();
        $this->assertStringEndsWith(' FOR SHARE', end($connection->statements));
    }

    public function testForUpdateIsNotAppliedToCountExistsAndStatement(): void
    {
        $connection = $this->getRecordingConnection();
        $queryBuilder = new QueryBuilder($connection);
        $queryBuilder->from('`table`')->forUpdate();

        $queryBuilder->count();
        $queryBuilder->exists();

        $this->assertCount(2, $connection->statements);
        foreach ($connection->statements as $statement) {
            $this->assertStringNotContainsString('FOR UPDATE', $statement);
        }
        $this->assertSame(
            'SELECT * FROM `table`',
            $queryBuilder->getStatement(new BindParamList(), $connection->getDriverInfo())
        );
    }

    public function testResetLock(): void
    {
        $connection = $this->getRecordingConnection();
        $queryBuilder = new QueryBuilder($connection);
        $queryBuilder->from('`table`');

        $queryBuilder->forUpdate()->resetLock()->fetchOne();
        $queryBuilder->forUpdate()->reset()->from('`table`')->fetchOne();

        $this->assertSame(['SELECT * FROM `table`', 'SELECT * FROM `table`'], $connection->statements);
    }

    public function testForUpdateOnClone(): void
    {
        $connection = $this->getRecordingConnection();
        $queryBuilder = new QueryBuilder($connection);
        $queryBuilder->from('`table`');

        $locked = (clone $queryBuilder)->forUpdate();
        $queryBuilder->fetchOne();
        $locked->fetchOne();

        $unlocked = (clone $locked)->resetLock();
        $unlocked->fetchOne();
        $locked->fetchOne();

        $this->assertSame(
            [
                'SELECT * FROM `table`',
                'SELECT * FROM `table` FOR UPDATE',
                'SELECT * FROM `table`',
                'SELECT * FROM `table` FOR UPDATE',
            ],
            $connection->statements,
        );
        $this->assertSame($locked, $locked->lock->builder);
    }

    public function testDeprecatedLockParameter(): void
    {
        $connection = $this->getRecordingConnection();
        $queryBuilder = new QueryBuilder($connection);
        $queryBuilder->from('`table`')->columns('*');

        $deprecations = $this->collectDeprecations(function () use ($queryBuilder): void {
            $queryBuilder->fetchOne(lock: false);
            $queryBuilder->fetchOne(lock: false, skipLocked: false);
            $queryBuilder->fetchOne(lock: true);
            iterator_to_array($queryBuilder->fetchAll(lock: true));
            iterator_to_array($queryBuilder->fetchColumn(lock: true));
            $queryBuilder->fetchOne(lock: true, skipLocked: false);
            iterator_to_array($queryBuilder->fetchAll(lock: true, skipLocked: false));
            iterator_to_array($queryBuilder->fetchColumn(0, true, false));
        });

        // One deprecation per locking call; an omitted skipLocked keeps the 1.6 behavior (SKIP LOCKED).
        $this->assertCount(6, $deprecations);
        $this->assertStringContainsString('forUpdate()', $deprecations[0]);
        $this->assertSame(
            [
                'SELECT * FROM `table`',
                'SELECT * FROM `table`',
                'SELECT * FROM `table` FOR UPDATE SKIP LOCKED',
                'SELECT * FROM `table` FOR UPDATE SKIP LOCKED',
                'SELECT * FROM `table` FOR UPDATE SKIP LOCKED',
                'SELECT * FROM `table` FOR UPDATE',
                'SELECT * FROM `table` FOR UPDATE',
                'SELECT * FROM `table` FOR UPDATE',
            ],
            $connection->statements,
        );
    }

    public function testDeprecatedLockParameterTakesPrecedence(): void
    {
        $connection = $this->getRecordingConnection();
        $queryBuilder = new QueryBuilder($connection);
        $queryBuilder->from('`table`')->forUpdate(skipLocked: true);

        $deprecations = $this->collectDeprecations(function () use ($queryBuilder): void {
            $queryBuilder->fetchOne(lock: true, skipLocked: false);
            // lock: false cannot be told apart from the default value: the builder lock applies.
            $queryBuilder->fetchOne(lock: false, skipLocked: false);
        });

        $this->assertCount(1, $deprecations);
        $this->assertSame(
            ['SELECT * FROM `table` FOR UPDATE', 'SELECT * FROM `table` FOR UPDATE SKIP LOCKED'],
            $connection->statements,
        );
    }

    /**
     * @dataProvider paginationRequestProvider
     */
    public function testPaginateDoesNotLock(PaginationRequestInterface $request): void
    {
        $connection = $this->getRecordingConnection();
        $queryBuilder = new QueryBuilder($connection);
        $queryBuilder->from('`table`')->orderBy('table_id')->forUpdate();

        $queryBuilder->paginate($request, withTotal: true)->getTotal();
        $queryBuilder->chunkPaginate($request, fn() => null, withTotal: true);

        $this->assertNotEmpty($connection->statements);
        foreach ($connection->statements as $statement) {
            $this->assertStringNotContainsString('FOR UPDATE', $statement);
        }

        // The builder keeps its lock.
        $queryBuilder->fetchOne();
        $this->assertStringEndsWith(' FOR UPDATE', end($connection->statements));
    }

    public function paginationRequestProvider(): array
    {
        return [
            'offset' => [new OffsetPaginationRequest(page: 1, perPage: 2)],
            'cursor' => [new CursorPaginationRequest(perPage: 2)],
            'range' => [new RangePaginationRequest(start: 0, end: 1)],
        ];
    }

    public function testFetchAll(): void
    {
        $queryBuilder = new QueryBuilder($this->getConnection());

        $result = $queryBuilder->from('`table`')->columns('*')->fetchAll();

        $this->assertInstanceOf(Generator::class, $result);
        $this->assertIsIterable($result);

        $result = iterator_to_array($result);
        $this->assertGreaterThanOrEqual(2, $result);
    }

    public function testFetchColumn(): void
    {
        $queryBuilder = new QueryBuilder($this->getConnection());

        $result = $queryBuilder->from('`table`')->fetchColumn(1);

        $this->assertInstanceOf(Generator::class, $result);
        $this->assertIsIterable($result);

        $result = iterator_to_array($result);
        $this->assertGreaterThanOrEqual(2, $result);
        $this->assertNotNull($result);
        $this->assertContains("Foo", $result);
        $this->assertContains("Bar", $result);
    }

    public static function fetchGeneratorProvider(): iterable
    {
        yield 'rows' => [false];
        yield 'second column' => [true];
    }

    /**
     * @dataProvider fetchGeneratorProvider
     */
    public function testFirstResultDoesNotRequireFetchingAllRows(bool $column): void
    {
        $calls = 0;
        $observe = static function (int $id) use (&$calls): string {
            ++$calls;

            return 'item-' . $id;
        };
        if (PHP_VERSION_ID >= 80400) {
            $pdo = PDO::connect('sqlite::memory:');
            $pdo->createFunction('observe', $observe, 1);
        } else {
            $pdo = new PDO('sqlite::memory:');
            $pdo->sqliteCreateFunction('observe', $observe, 1);
        }
        $connection = Connection::fromPdo($pdo);
        $connection->execute('CREATE TABLE items (id INTEGER PRIMARY KEY)');
        $connection->execute('INSERT INTO items VALUES (1), (2), (3), (4), (5)');

        $builder = (new QueryBuilder($connection))
            ->from('items')
            ->column('id')
            ->column('observe(id)', 'label')
            ->where('id', '>', 1)
            ->orderBy('id');
        $results = $column ? $builder->fetchColumn(1) : $builder->fetchAll();

        $this->assertSame(0, $calls);
        $first = $results->current();
        $this->assertSame('item-2', $column ? $first : $first['label']);
        // Allow the driver to read ahead, but not to evaluate all four matching rows.
        $this->assertLessThan(4, $calls);
    }

    public function testSelect(): void
    {
        $reflectionMethod = new ReflectionMethod(QueryBuilder::class, 'makeSelect');
        PHP_VERSION_ID < 80100 && $reflectionMethod->setAccessible(true);

        $queryBuilder = new QueryBuilder($this->getConnection());
        $queryBuilder = $queryBuilder->select('foo', 'f');
        $binds = new BindParamList();

        $this->assertInstanceOf(QueryBuilder::class, $queryBuilder);
        $this->assertEquals(
            'SELECT * FROM foo AS `f`',
            $reflectionMethod->invoke($queryBuilder)->getStatement($binds)
        );
        $this->assertEmpty($binds);
    }

    public function testDistinct(): void
    {
        $queryBuilder = new FakeQueryBuilder($this->getConnection());
        $queryBuilder = $queryBuilder->from('foo', 'f')->orderBy('bar', 'DESC')->distinct();
        $binds = new BindParamList();
        $select = $queryBuilder->makeSelect();

        $this->assertInstanceOf(Select::class, $select);
        $this->assertInstanceOf(QueryBuilder::class, $queryBuilder);
        $this->assertEquals(
            'SELECT DISTINCT * FROM foo AS `f` ORDER BY bar DESC',
            $select->getStatement($binds)
        );
        $this->assertEmpty($binds);
    }

    public function testSelectWithClosureCondition(): void
    {
        $reflectionMethod = new ReflectionMethod(QueryBuilder::class, 'makeSelect');
        PHP_VERSION_ID < 80100 && $reflectionMethod->setAccessible(true);

        $queryBuilder = new QueryBuilder($this->getConnection());
        $queryBuilder->from('`foo`')
            ->where(
                function ($query): void {
                    $query->where('bar', 'baz');
                }
            );

        $binds = new BindParamList();
        $this->assertEquals(
            'SELECT * FROM `foo` WHERE ( bar = :_h_0 )',
            $reflectionMethod->invoke($queryBuilder)->getStatement($binds)
        );
        $this->assertEquals(
            ['_h_0' => 'baz'],
            array_map(fn(BindParam $bind): mixed => $bind->getValue(), $binds->getArrayCopy())
        );

        $binds = new BindParamList();
        $this->assertEquals(
            'SELECT * FROM `foo` WHERE ( bar = :_h_0 )',
            $reflectionMethod->invoke($queryBuilder)->getStatement($binds)
        );
        $this->assertEquals(
            ['_h_0' => 'baz'],
            array_map(fn(BindParam $bind): mixed => $bind->getValue(), $binds->getArrayCopy())
        );
    }

    public function testSelectWithClosureConditionWithReturnedValue(): void
    {
        $reflectionMethod = new ReflectionMethod(QueryBuilder::class, 'makeSelect');
        PHP_VERSION_ID < 80100 && $reflectionMethod->setAccessible(true);

        $queryBuilder = new QueryBuilder($this->getConnection());
        $queryBuilder->from('`foo`')
            ->where(
                fn(): string => 'bar',
                'test'
            );

        $binds = new BindParamList();
        $this->assertEquals(
            'SELECT * FROM `foo` WHERE bar = :_h_0',
            $reflectionMethod->invoke($queryBuilder)->getStatement($binds)
        );
        $this->assertEquals(
            ['_h_0' => 'test'],
            array_map(fn(BindParam $bind): mixed => $bind->getValue(), $binds->getArrayCopy())
        );
    }

    public function testSelectWithClosureConditionValue(): void
    {
        $reflectionMethod = new ReflectionMethod(QueryBuilder::class, 'makeSelect');
        PHP_VERSION_ID < 80100 && $reflectionMethod->setAccessible(true);

        $queryBuilder = new QueryBuilder($this->getConnection());
        $queryBuilder->from('`foo`')
            ->where(
                'bar',
                fn(): string => 'test'
            );

        $binds = new BindParamList();
        $this->assertEquals(
            'SELECT * FROM `foo` WHERE bar = :_h_0',
            $reflectionMethod->invoke($queryBuilder)->getStatement($binds)
        );
        $this->assertEquals(
            ['_h_0' => 'test'],
            array_map(fn(BindParam $bind): mixed => $bind->getValue(), $binds->getArrayCopy())
        );
    }

    public function testMakeSelect(): void
    {
        $queryBuilder = new FakeQueryBuilder($this->getConnection());
        $queryBuilder = $queryBuilder->from('foo', 'f')->orderBy('bar', 'DESC');
        $binds = new BindParamList();
        $select = $queryBuilder->makeSelect();

        $this->assertInstanceOf(Select::class, $select);
        $this->assertInstanceOf(QueryBuilder::class, $queryBuilder);
        $this->assertEquals(
            'SELECT * FROM foo AS `f` ORDER BY bar DESC',
            $select->getStatement($binds)
        );
        $this->assertEmpty($binds);
    }

    public function testMakeCount(): void
    {
        $queryBuilder = new FakeQueryBuilder($this->getConnection());
        $queryBuilder = $queryBuilder
            ->column('f.bar')
            ->from('foo', 'f')
            ->orderBy('bar', 'DESC')
            ->limit(2);
        $binds = new BindParamList();
        $select = $queryBuilder->makeCount();

        $this->assertInstanceOf(Select::class, $select);
        $this->assertInstanceOf(QueryBuilder::class, $queryBuilder);
        $this->assertEquals(
            'SELECT COUNT(*) AS `count` FROM ( SELECT 1 FROM foo AS `f` ) AS `countable`',
            $select->getStatement($binds)
        );
        $this->assertEmpty($binds);
    }

    public function testMakeCount_withDistinct(): void
    {
        $queryBuilder = new FakeQueryBuilder($this->getConnection());
        $queryBuilder = $queryBuilder
            ->column('f.bar')
            ->from('foo', 'f')
            ->orderBy('bar', 'DESC')
            ->limit(2);
        $binds = new BindParamList();

        $select = $queryBuilder->makeCount();
        $this->assertEquals(
            'SELECT COUNT(*) AS `count` FROM ( SELECT 1 FROM foo AS `f` ) AS `countable`',
            $select->getStatement($binds)
        );
        $this->assertEmpty($binds);

        $queryBuilder->distinct();
        $select = $queryBuilder->makeCount();
        $this->assertEquals(
            'SELECT COUNT(*) AS `count` FROM ( SELECT DISTINCT f.bar FROM foo AS `f` ) AS `countable`',
            $select->getStatement($binds)
        );
        $this->assertEmpty($binds);
    }

    public function testMakeCount_withHaving(): void
    {
        $queryBuilder = new FakeQueryBuilder($this->getConnection());
        $queryBuilder = $queryBuilder
            ->column('f.bar')
            ->from('foo', 'f')
            ->orderBy('bar', 'DESC')
            ->having('f.bar = 1')
            ->limit(2);
        $binds = new BindParamList();
        $select = $queryBuilder->makeCount();

        $this->assertInstanceOf(Select::class, $select);
        $this->assertInstanceOf(QueryBuilder::class, $queryBuilder);
        $this->assertEquals(
            'SELECT COUNT(*) AS `count` FROM ( SELECT f.bar FROM foo AS `f` HAVING f.bar = 1 ) AS `countable`',
            $select->getStatement($binds)
        );
        $this->assertEmpty($binds);
    }

    public function testMakeCount_withGroup(): void
    {
        $queryBuilder = new FakeQueryBuilder($this->getConnection());
        $queryBuilder = $queryBuilder
            ->from('foo', 'f')
            ->orderBy('bar', 'DESC')
            ->groupBy('foo');
        $binds = new BindParamList();
        $select = $queryBuilder->makeCount();

        $this->assertInstanceOf(Select::class, $select);
        $this->assertInstanceOf(QueryBuilder::class, $queryBuilder);
        $this->assertEquals(
            'SELECT COUNT(*) AS `count` FROM ( SELECT 1 FROM foo AS `f` GROUP BY foo ) AS `countable`',
            $select->getStatement($binds)
        );
        $this->assertEmpty($binds);
    }

    public function testMakeExists(): void
    {
        $queryBuilder = new FakeQueryBuilder($this->getConnection());
        $queryBuilder->from('foo', 'f');
        $queryBuilder->where('f.bar', 'baz');

        $binds = new BindParamList();
        $select = $queryBuilder->makeExists();

        $this->assertInstanceOf(Select::class, $select);
        $this->assertEquals(
            'SELECT EXISTS( SELECT 1 FROM foo AS `f` WHERE f.bar = :_h_0 ) AS `exists`',
            $select->getStatement($binds)
        );
        $this->assertEquals(
            ['_h_0' => 'baz'],
            array_map(fn(BindParam $bind): mixed => $bind->getValue(), $binds->getArrayCopy())
        );
    }

    public function testAddLockForUpdateIsDeprecated(): void
    {
        $queryBuilder = new FakeQueryBuilder($this->getRecordingConnection('mysql', '5.7.40'));

        $deprecations = $this->collectDeprecations(function () use ($queryBuilder, &$statement): void {
            $statement = $queryBuilder->addLockForUpdate('SELECT * FROM foo', true);
        });

        $this->assertCount(1, $deprecations);
        $this->assertSame('SELECT * FROM foo FOR UPDATE', $statement);
    }

    public function testInsert(): void
    {
        $queryBuilder = new FakeQueryBuilder($this->getConnection());
        $queryBuilder->from('foo', 'f');
        $queryBuilder->insert(['bar' => 'bar_value']);

        $this->assertEquals(
            'INSERT INTO foo ( bar ) VALUES ( :_h_0 )',
            $queryBuilder->statement
        );
        $this->assertEquals(
            ['_h_0' => 'bar_value'],
            array_map(fn(BindParam $bind): mixed => $bind->getValue(), $queryBuilder->input_parameters)
        );
    }

    public function testInsertSelect(): void
    {
        $queryBuilder = new FakeQueryBuilder($this->getConnection());
        $queryBuilder->from('foo', 'f');
        $queryBuilder->insert((new Select())->from('baz')->where('bar', 'bar_value'));

        $this->assertEquals(
            'INSERT INTO foo SELECT * FROM baz WHERE bar = :_h_0',
            $queryBuilder->statement
        );
        $this->assertEquals(
            ['_h_0' => 'bar_value'],
            array_map(fn(BindParam $bind): mixed => $bind->getValue(), $queryBuilder->input_parameters)
        );
    }

    public function testIgnore(): void
    {
        $queryBuilder = new FakeQueryBuilder($this->getConnection());
        $queryBuilder->ignore(true);
        $queryBuilder->from('foo', 'f');
        $queryBuilder->insert((new Select())->from('baz')->where('bar', 'bar_value'));

        // The connection is SQLite, so the driver-aware ignore syntax is "INSERT OR IGNORE".
        $this->assertEquals(
            'INSERT OR IGNORE INTO foo SELECT * FROM baz WHERE bar = :_h_0',
            $queryBuilder->statement
        );
        $this->assertEquals(
            ['_h_0' => 'bar_value'],
            array_map(fn(BindParam $bind): mixed => $bind->getValue(), $queryBuilder->input_parameters)
        );
    }

    public function testUpsert(): void
    {
        $queryBuilder = new FakeQueryBuilder($this->getConnection());
        $queryBuilder->from('foo', 'f');
        $queryBuilder->where('bar', 'ignored');
        $queryBuilder->upsert(
            [
                ['code' => 'A', 'name' => 'First', 'note' => 'n1'],
                ['code' => 'B', 'name' => 'Second', 'note' => 'n2'],
            ],
            uniqueBy: ['code'],
            update: ['name'],
        );

        // The connection is SQLite, so the driver-aware upsert syntax is "ON CONFLICT ... DO UPDATE".
        $this->assertEquals(
            'INSERT INTO foo ( "code", "name", "note" ) VALUES ( :_h_0, :_h_1, :_h_2 ), ( :_h_3, :_h_4, :_h_5 )' .
            ' ON CONFLICT ( "code" ) DO UPDATE SET "name" = excluded."name"',
            $queryBuilder->statement
        );
        $this->assertEquals(
            ['_h_0' => 'A', '_h_1' => 'First', '_h_2' => 'n1', '_h_3' => 'B', '_h_4' => 'Second', '_h_5' => 'n2'],
            array_map(fn(BindParam $bind): mixed => $bind->getValue(), $queryBuilder->input_parameters)
        );
    }

    public function testUpsertWithoutRowsDoesNotExecute(): void
    {
        $queryBuilder = new FakeQueryBuilder($this->getConnection());
        $queryBuilder->from('foo');

        $this->assertSame(0, $queryBuilder->upsert([], uniqueBy: ['code']));
        $this->assertFalse(isset($queryBuilder->statement));
    }

    public function testUpsertWithoutRowsStillValidatesColumns(): void
    {
        $queryBuilder = new FakeQueryBuilder($this->getConnection());
        $queryBuilder->from('foo');

        $this->expectException(InvalidArgumentException::class);

        $queryBuilder->upsert([], uniqueBy: []);
    }

    public function testUpsertKeepsBuilderReusable(): void
    {
        $queryBuilder = new FakeQueryBuilder($this->getConnection());
        $queryBuilder->from('foo')->where('bar', 'bar_value');
        $rows = [['code' => 'A', 'name' => 'First']];

        $queryBuilder->upsert($rows, uniqueBy: ['code']);
        $firstStatement = $queryBuilder->statement;
        $firstParameters = $queryBuilder->input_parameters;

        $queryBuilder->upsert($rows, uniqueBy: ['code']);

        $this->assertSame($firstStatement, $queryBuilder->statement);
        $this->assertEquals($firstParameters, $queryBuilder->input_parameters);
        $this->assertCount(0, $queryBuilder->getBindParams());

        $binds = new BindParamList();
        $this->assertSame('SELECT * FROM foo WHERE bar = :_h_0', $queryBuilder->getStatement($binds));
    }

    public function testMakeDelete(): void
    {
        $queryBuilder = new FakeQueryBuilder($this->getConnection());
        $queryBuilder->from('foo', 'f');
        $queryBuilder->where('bar', 'bar_value');

        $binds = new BindParamList();
        $delete = $queryBuilder->makeDelete();

        $this->assertInstanceOf(Delete::class, $delete);
        $this->assertEquals(
            'DELETE FROM foo WHERE bar = :_h_0',
            $delete->getStatement($binds)
        );
        $this->assertEquals(
            ['_h_0' => 'bar_value'],
            array_map(fn(BindParam $bind): mixed => $bind->getValue(), $binds->getArrayCopy())
        );
    }

    public function testUpdateWithArithmeticValues(): void
    {
        $queryBuilder = new FakeQueryBuilder($this->getConnection());
        $queryBuilder->from('products');
        $queryBuilder->where('id', 42)->where('stock', '>=', 5);

        $queryBuilder->update(['stock' => new Decrement(5), 'reserved' => new Increment(5)]);

        $this->assertEquals(
            'UPDATE products SET stock = stock - :_h_0, reserved = reserved + :_h_1 ' .
            'WHERE id = :_h_2 AND stock >= :_h_3',
            $queryBuilder->statement
        );
        $this->assertSame(
            ['_h_0' => 5, '_h_1' => 5, '_h_2' => 42, '_h_3' => 5],
            array_map(fn(BindParam $bind): mixed => $bind->getValue(), $queryBuilder->input_parameters)
        );
    }

    public function testUpdateWithArithmeticValuesKeepsBuilderReusable(): void
    {
        $queryBuilder = new FakeQueryBuilder($this->getConnection());
        $queryBuilder->from('products');
        $queryBuilder->where('id', 42);
        $bindsBefore = $queryBuilder->getBindParams()->getArrayCopy();

        $queryBuilder->update(['stock' => new Increment(2)]);
        $firstStatement = $queryBuilder->statement;
        $firstParameters = $queryBuilder->input_parameters;

        $queryBuilder->update(['stock' => new Increment(2)]);

        $this->assertSame('UPDATE products SET stock = stock + :_h_0 WHERE id = :_h_1', $firstStatement);
        $this->assertSame($firstStatement, $queryBuilder->statement);
        $this->assertEquals($firstParameters, $queryBuilder->input_parameters);
        $this->assertEquals($bindsBefore, $queryBuilder->getBindParams()->getArrayCopy());

        $queryBuilder->update(['stock' => 0]);
        $this->assertSame('UPDATE products SET stock = :_h_0 WHERE id = :_h_1', $queryBuilder->statement);

        $this->assertSame(
            'SELECT * FROM products WHERE id = :_h_0',
            $queryBuilder->makeSelect()->getStatement(new BindParamList())
        );
    }

    public function testPaginateWithOffsetRequest(): void
    {
        $queryBuilder = new QueryBuilder($this->getConnection());
        $queryBuilder->from('`table`')->columns('*');

        $result = $queryBuilder->paginate(new OffsetPaginationRequest(page: 1, perPage: 2));

        $this->assertInstanceOf(OffsetPagination::class, $result);
        $this->assertEquals(2, $result->getPerPage());
    }

    public function testPaginateWithRangeRequest(): void
    {
        $queryBuilder = new QueryBuilder($this->getConnection());
        $queryBuilder->from('`table`')->columns('*');

        $result = $queryBuilder->paginate(new RangePaginationRequest(start: 0, end: 1));

        $this->assertInstanceOf(RangePagination::class, $result);
        $this->assertEquals(0, $result->getStart());
        $this->assertEquals(1, $result->getEnd());
    }

    public function testPaginateWithCursorRequest(): void
    {
        $queryBuilder = new QueryBuilder($this->getConnection());
        $queryBuilder->from('`table`')->columns('*')->orderBy('table_id');

        $result = $queryBuilder->paginate(new CursorPaginationRequest(perPage: 2));

        $this->assertInstanceOf(CursorPagination::class, $result);
        $this->assertEquals(2, $result->getPerPage());
    }

    public function testPaginateWithTotalEnabled(): void
    {
        $queryBuilder = new QueryBuilder($this->getConnection());
        $queryBuilder->from('`table`')->columns('*');

        $result = $queryBuilder->paginate(new OffsetPaginationRequest(page: 1, perPage: 1), withTotal: true);

        $this->assertNotNull($result->getTotal());
    }

    public function testPaginateWithTotalDisabled(): void
    {
        $queryBuilder = new QueryBuilder($this->getConnection());
        $queryBuilder->from('`table`')->columns('*');

        $result = $queryBuilder->paginate(new OffsetPaginationRequest(page: 1, perPage: 1), withTotal: false);

        $this->assertNull($result->getTotal());
    }

    public function testPaginateThrowsOnUnsupportedRequestType(): void
    {
        $queryBuilder = new QueryBuilder($this->getConnection());
        $queryBuilder->from('`table`')->columns('*');

        $unsupportedRequest = new class implements PaginationRequestInterface {
            public function getOffset(): int
            {
                return 0;
            }

            public function getLimit(): int
            {
                return 10;
            }

            public function withPerPage(int $perPage): static
            {
                return $this;
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported pagination request type');
        $queryBuilder->paginate($unsupportedRequest);
    }

    public function testChunkPaginateWithOffsetRequest(): void
    {
        $queryBuilder = new QueryBuilder($this->getConnection());
        $queryBuilder->from('`table`')->columns('*');

        $pages = [];
        $queryBuilder->chunkPaginate(
            new OffsetPaginationRequest(page: 1, perPage: 1),
            function (array $items, OffsetPagination $pagination) use (&$pages): void {
                $pages[] = $items;
            },
        );

        $this->assertGreaterThanOrEqual(2, count($pages));
        $this->assertCount(1, $pages[0]);
        $this->assertCount(1, $pages[1]);
    }

    public function testChunkPaginateWithRangeRequest(): void
    {
        $queryBuilder = new QueryBuilder($this->getConnection());
        $queryBuilder->from('`table`')->columns('*');

        $pages = [];
        $queryBuilder->chunkPaginate(
            new RangePaginationRequest(start: 0, end: 0),
            function (array $items, RangePagination $pagination) use (&$pages): void {
                $pages[] = $items;
            },
        );

        $this->assertGreaterThanOrEqual(2, count($pages));
        $this->assertCount(1, $pages[0]);
        $this->assertCount(1, $pages[1]);
    }

    public function testChunkPaginateWithCursorRequest(): void
    {
        $queryBuilder = new QueryBuilder($this->getConnection());
        $queryBuilder->from('`table`')->columns('*')->orderBy('table_id');

        $pages = [];
        $queryBuilder->chunkPaginate(
            new CursorPaginationRequest(perPage: 1),
            function (array $items, CursorPagination $pagination) use (&$pages): void {
                $pages[] = $items;
            },
        );

        $this->assertGreaterThanOrEqual(2, count($pages));
        $this->assertCount(1, $pages[0]);
        $this->assertCount(1, $pages[1]);
    }

    public function testChunkPaginateStopsOnFalseReturn(): void
    {
        $queryBuilder = new QueryBuilder($this->getConnection());
        $queryBuilder->from('`table`')->columns('*');

        $pages = [];
        $queryBuilder->chunkPaginate(
            new OffsetPaginationRequest(page: 1, perPage: 1),
            function (array $items, OffsetPagination $pagination) use (&$pages): bool {
                $pages[] = $items;
                return false;
            },
        );

        $this->assertCount(1, $pages);
    }

    public function testChunkPaginateEmptyResult(): void
    {
        $queryBuilder = new QueryBuilder($this->getConnection());
        $queryBuilder->from('`table`')->columns('*')->where('table_id', '>', 9999);

        $callbackCalled = false;
        $queryBuilder->chunkPaginate(
            new OffsetPaginationRequest(page: 1, perPage: 10),
            function () use (&$callbackCalled): void {
                $callbackCalled = true;
            },
        );

        $this->assertFalse($callbackCalled);
    }

    public function testChunkPaginateWithCursorRequestRespectsBuilderLimit(): void
    {
        $queryBuilder = new QueryBuilder($this->getConnection());
        $queryBuilder->from('`table`')->columns('*')->orderBy('table_id')->limit(3);

        $total = 0;
        $pages = 0;
        $queryBuilder->chunkPaginate(
            new CursorPaginationRequest(perPage: 2),
            function (array $items, CursorPagination $pagination) use (&$total, &$pages): void {
                $total += count($items);
                $pages++;
            },
        );

        // limit(3) with perPage 2 → page 1 = 2 items, page 2 = 1 item = 3 total
        $this->assertSame(3, $total);
        $this->assertSame(2, $pages);
    }

    public function testChunkPaginateWithOffsetRequestRespectsBuilderLimit(): void
    {
        $queryBuilder = new QueryBuilder($this->getConnection());
        $queryBuilder->from('`table`')->columns('*')->limit(3);

        $total = 0;
        $pages = 0;
        $queryBuilder->chunkPaginate(
            new OffsetPaginationRequest(page: 1, perPage: 2),
            function (array $items, OffsetPagination $pagination) use (&$total, &$pages): void {
                $total += count($items);
                $pages++;
            },
        );

        // Offset paginator handles the bound internally via getBuilderBounds()
        $this->assertSame(3, $total);
        $this->assertSame(2, $pages);
    }

    public function testChunkPaginateCallbackReceivesArrayItems(): void
    {
        $queryBuilder = new QueryBuilder($this->getConnection());
        $queryBuilder->from('`table`')->columns('*')->orderBy('table_id');

        $itemsTypes = [];
        $rowsCount = 0;
        $queryBuilder->chunkPaginate(
            new CursorPaginationRequest(perPage: 3),
            function (mixed $items, CursorPagination $pagination) use (&$itemsTypes, &$rowsCount): void {
                $itemsTypes[] = is_array($items);
                $rowsCount += count($items);
            },
        );

        $this->assertNotEmpty($itemsTypes);
        $this->assertContainsOnly('bool', $itemsTypes);
        foreach ($itemsTypes as $isArray) {
            $this->assertTrue($isArray, 'Items must be a plain array');
        }
        $this->assertGreaterThan(0, $rowsCount);
    }

    public function testWhereInEmptyExecutesWithoutError(): void
    {
        $queryBuilder = new QueryBuilder($this->getConnection());
        $total = count(iterator_to_array($queryBuilder->from('`table`')->columns('*')->fetchAll()));

        // IN [] is always false: no rows, and valid SQL (no "IN (  )" PDOException).
        $inEmpty = new QueryBuilder($this->getConnection());
        $inResult = iterator_to_array(
            $inEmpty->from('`table`')->columns('*')->whereIn('table_id', [])->fetchAll()
        );
        $this->assertCount(0, $inResult);

        // NOT IN [] is always true: all rows.
        $notInEmpty = new QueryBuilder($this->getConnection());
        $notInResult = iterator_to_array(
            $notInEmpty->from('`table`')->columns('*')->whereNotIn('table_id', [])->fetchAll()
        );
        $this->assertCount($total, $notInResult);
    }
}
