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

namespace Hector\Orm\Tests\Query;

use Hector\Connection\Bind\BindParamList;
use Hector\Connection\Connection;
use Hector\Connection\Log\Logger;
use Hector\Orm\Attributes\HasMany;
use Hector\Orm\Attributes\OrderBy;
use Hector\Orm\Attributes\Table;
use Hector\Orm\Entity\Entity;
use Hector\Orm\Entity\MagicEntity;
use Hector\Orm\Orm;
use Hector\Orm\Pagination\BuilderOffsetPaginator;
use Hector\Orm\Query\Builder;
use Hector\Pagination\Request\CursorPaginationRequest;
use Hector\Pagination\Request\OffsetPaginationRequest;
use Hector\Pagination\Request\RangePaginationRequest;
use Hector\Query\Statement\Quoted;
use Hector\Schema\Generator\MySQL;
use Hector\Schema\Generator\Sqlite;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class DefaultOrderByTest extends TestCase
{
    private ?Orm $previousOrm;
    private Logger $logger;
    private ?Connection $mysql = null;

    protected function setUp(): void
    {
        $this->previousOrm = Orm::$instance;
        Orm::$instance = null;

        $this->logger = new Logger();
        $connection = new Connection('sqlite::memory:', logger: $this->logger);
        $connection->execute('CREATE TABLE product (id INTEGER PRIMARY KEY, sku TEXT NOT NULL)');
        $connection->execute("INSERT INTO product VALUES (1, 'B'), (2, 'A'), (3, 'A')");
        new Orm($connection, (new Sqlite($connection))->generateSchemas('main'));
    }

    protected function tearDown(): void
    {
        $this->mysql?->execute('DROP TABLE IF EXISTS product');
        $this->mysql = null;
        Orm::$instance = $this->previousOrm;
    }

    private function useStrictMysql(): void
    {
        $dsn = getenv('MYSQL_DSN');
        if (false === $dsn || '' === $dsn || false === extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('MYSQL_DSN and pdo_mysql are required');
        }

        Orm::$instance = null;
        $this->mysql = new Connection($dsn, logger: $this->logger);
        $this->mysql->execute('DROP TABLE IF EXISTS product');
        $this->mysql->execute('CREATE TABLE product (id INTEGER PRIMARY KEY, sku VARCHAR(10) NOT NULL)');
        $this->mysql->execute("INSERT INTO product VALUES (1, 'B'), (2, 'A'), (3, 'A')");
        $this->mysql->execute("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY'");
        new Orm($this->mysql, (new MySQL($this->mysql))->generateSchemas('sakila'));
    }

    public function testAllUsesEntityOrderBy(): void
    {
        OrderedProduct::all();

        $this->assertStringEndsWith('ORDER BY "main"."sku" ASC', $this->lastStatement());
    }

    public function testQueryUsesRepeatedMagicEntityOrderByInDeclarationOrder(): void
    {
        OrderedMagicProduct::query()->all();

        $this->assertStringEndsWith('ORDER BY "main"."sku" ASC, "main"."id" DESC', $this->lastStatement());
    }

    public function testExplicitOrderByReplacesAllDefaults(): void
    {
        OrderedMagicProduct::query()->orderBy('id', 'ASC')->all();

        $this->assertStringEndsWith('ORDER BY id ASC', $this->lastStatement());
    }

    public function testRelationshipOrderReplacesTargetDefaults(): void
    {
        OrderedProduct::query()->with(['variants'])->all();

        $this->assertStringEndsWith('ORDER BY id ASC', $this->lastStatement());
    }

    public function testOrderAddedByConditionClosureReplacesDefaults(): void
    {
        $products = OrderedMagicProduct::query()
            ->where(function ($where): void {
                $where->where('id', '>', 0);
                $this->orderBy('id', 'ASC');
            })
            ->all();

        $this->assertStringEndsWith('ORDER BY id ASC', $this->lastStatement());
        $this->assertSame([1, 2, 3], $this->ids($products));
    }

    public function testCustomProjectionIsNotOrderedByDefault(): void
    {
        $builder = OrderedMagicProduct::query()->resetColumns()->column('sku')->distinct();

        $this->assertEqualsCanonicalizing(['A', 'B'], iterator_to_array($builder->fetchColumn()));
        $this->assertStringNotContainsString('ORDER BY', $this->lastStatement());

        $builder->resetEntityColumns()->distinct(false)->all();
        $this->assertStringEndsWith('ORDER BY "main"."sku" ASC, "main"."id" DESC', $this->lastStatement());
    }

    public function testColumnAddedToEntityColumnsKeepsDefaults(): void
    {
        OrderedMagicProduct::query()->column('UPPER(sku)', 'upper_sku')->all();

        $this->assertStringEndsWith('ORDER BY "main"."sku" ASC, "main"."id" DESC', $this->lastStatement());
    }

    public function testGroupedQueryIsNotOrderedByDefault(): void
    {
        OrderedMagicProduct::query()->groupBy('id')->all();

        $this->assertStringNotContainsString('ORDER BY', $this->lastStatement());
    }

    public function testRelationshipConditionKeepsDefaults(): void
    {
        $products = OrderedProduct::query()->where('variants.id', '>', 0)->all();

        $this->assertStringContainsString('SELECT DISTINCT', $this->lastStatement());
        $this->assertStringEndsWith('ORDER BY "main"."sku" ASC', $this->lastStatement());
        $this->assertSame(['A', 'A', 'B'], $products->column('sku')->getArrayCopy());
    }

    public function testCountIsNotOrdered(): void
    {
        $this->assertSame(3, OrderedMagicProduct::query()->count());
        $this->assertStringNotContainsString('ORDER BY', $this->lastStatement());
    }

    public function testDistinctProjectionRunsOnStrictMysql(): void
    {
        $this->useStrictMysql();

        $skus = OrderedMagicProduct::query()->resetColumns()->column('sku')->distinct()->fetchColumn();

        $this->assertEqualsCanonicalizing(['A', 'B'], iterator_to_array($skus));
    }

    public function testGroupedProjectionRunsOnStrictMysql(): void
    {
        $this->useStrictMysql();

        $skus = OrderedMagicProduct::query()->resetColumns()->column('sku')->groupBy('sku')->fetchColumn();

        $this->assertEqualsCanonicalizing(['A', 'B'], iterator_to_array($skus));
    }

    public function testRelationshipConditionKeepsDefaultsOnStrictMysql(): void
    {
        $this->useStrictMysql();

        $builder = OrderedProduct::query()->where('variants.id', '>', 0);

        $this->assertSame(['A', 'A', 'B'], $builder->all()->column('sku')->getArrayCopy());
        $this->assertStringContainsString('SELECT DISTINCT', $this->lastStatement());
        $this->assertStringEndsWith('ORDER BY `main`.`sku` ASC', $this->lastStatement());
        $this->assertTrue($builder->exists());
    }

    /**
     * @dataProvider optimizedProvider
     */
    public function testCursorPaginationUsesBothDefaultColumns(bool $optimized): void
    {
        $builder = OrderedMagicProduct::query();
        $first = $builder->paginate(new CursorPaginationRequest(perPage: 1), optimized: $optimized);
        $this->assertSame([3], $this->ids($first));
        $this->assertEquals(['sku' => 'A', 'id' => 3], $first->getNextPosition());

        $second = $builder->paginate($first->createNavigator()->getNextRequest(), optimized: $optimized);
        $this->assertSame([2], $this->ids($second));

        $third = $builder->paginate($second->createNavigator()->getNextRequest(), optimized: $optimized);
        $this->assertSame([1], $this->ids($third));

        $back = $builder->paginate($third->createNavigator()->getPreviousRequest(), optimized: $optimized);
        $this->assertSame([2], $this->ids($back));
    }

    /**
     * @dataProvider optimizedProvider
     */
    public function testCursorPaginationWithRelationshipNamedLikeFromAlias(bool $optimized): void
    {
        $builder = OrderedMainProduct::query();
        $first = $builder->paginate(new CursorPaginationRequest(perPage: 1), optimized: $optimized);
        $this->assertSame([1], $this->ids($first));

        $second = $builder->paginate($first->createNavigator()->getNextRequest(), optimized: $optimized);
        $this->assertSame([2], $this->ids($second));

        $back = $builder->paginate($second->createNavigator()->getPreviousRequest(), optimized: $optimized);
        $this->assertSame([1], $this->ids($back));
    }

    public function optimizedProvider(): array
    {
        return ['standard' => [false], 'optimized' => [true]];
    }

    public function testCursorPaginationRejectsCustomProjectionWithoutOrder(): void
    {
        $builder = OrderedMagicProduct::query()->resetColumns()->column('id');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cursor pagination requires at least one ORDER BY clause');
        $builder->paginate(new CursorPaginationRequest(perPage: 1));
    }

    /**
     * @dataProvider optimizedProvider
     */
    public function testOffsetPaginationUsesDefaults(bool $optimized): void
    {
        $builder = OrderedMagicProduct::query();

        $page = $builder->paginate(new OffsetPaginationRequest(page: 2, perPage: 1), optimized: $optimized);

        $this->assertSame([2], $this->ids($page));
    }

    /**
     * @dataProvider optimizedProvider
     */
    public function testCursorPaginationUsesOrderAddedByConditionClosure(bool $optimized): void
    {
        $builder = $this->closureOrderedBuilder('id', 'ASC');

        $ids = [];
        $builder->chunkPaginate(
            new CursorPaginationRequest(perPage: 1),
            function (iterable $products) use (&$ids): void {
                $ids = [...$ids, ...$this->ids($products)];
            },
            optimized: $optimized,
        );
        $this->assertSame([1, 2, 3], $ids);

        $first = $builder->paginate(new CursorPaginationRequest(perPage: 1), optimized: $optimized);
        $second = $builder->paginate($first->createNavigator()->getNextRequest(), optimized: $optimized);
        $third = $builder->paginate($second->createNavigator()->getNextRequest(), optimized: $optimized);
        $this->assertSame([3], $this->ids($third));

        $back = $builder->paginate($third->createNavigator()->getPreviousRequest(), optimized: $optimized);
        $this->assertSame([2], $this->ids($back));
        $back = $builder->paginate($back->createNavigator()->getPreviousRequest(), optimized: $optimized);
        $this->assertSame([1], $this->ids($back));
    }

    public function testClosureOrderedOptimizedCursorPaginationRunsOnStrictMysql(): void
    {
        $this->useStrictMysql();

        $ids = [];
        $this->closureOrderedBuilder('id', 'ASC')->chunkPaginate(
            new CursorPaginationRequest(perPage: 1),
            function (iterable $products) use (&$ids): void {
                $ids = [...$ids, ...$this->ids($products)];
            },
            optimized: true,
        );
        $this->assertSame([1, 2, 3], $ids);

        $builder = $this->closureOrderedBuilder('sku', 'ASC', 'id', 'DESC');

        $first = $builder->paginate(new CursorPaginationRequest(perPage: 1), optimized: true);
        $second = $builder->paginate($first->createNavigator()->getNextRequest(), optimized: true);
        $third = $builder->paginate($second->createNavigator()->getNextRequest(), optimized: true);
        $this->assertSame([3, 2, 1], $this->ids([...$first, ...$second, ...$third]));

        $back = $builder->paginate($third->createNavigator()->getPreviousRequest(), optimized: true);
        $this->assertSame([2], $this->ids($back));
        $back = $builder->paginate($back->createNavigator()->getPreviousRequest(), optimized: true);
        $this->assertSame([3], $this->ids($back));
    }

    /**
     * @dataProvider optimizedProvider
     */
    public function testPaginateRendersTheSelectOnceToResolveItsOrder(bool $optimized): void
    {
        $renders = 0;
        $builder = OrderedProduct::query()->where(function ($where) use (&$renders): void {
            $where->where('variants.id', '>', 0);
            $this->orderBy('main.id', 'ASC');
            $renders++;
        });
        $statement = $builder->getStatement($binds = new BindParamList());

        $page = $builder->paginate(new CursorPaginationRequest(perPage: 1), optimized: $optimized);

        // The condition closure ran for the statement above, to resolve the order, and for the page query.
        $this->assertSame(3, $renders);
        $this->assertSame([1], $this->ids($page));
        $this->assertSame($statement, $builder->getStatement($after = new BindParamList()));
        $this->assertEquals($binds, $after);
        $this->assertCount(0, $builder->order);
        $this->assertSame([], $builder->getBindParams()->getArrayCopy());
    }

    public function testExplicitQuotedOrderIsNotACursorKey(): void
    {
        $builder = OrderedMagicProduct::query()->orderBy('id')->orderBy(new Quoted('main.sku'));

        $first = $builder->paginate(new CursorPaginationRequest(perPage: 1));
        $this->assertEquals(['id' => 1], $first->getNextPosition());
        $this->assertSame([2], $this->ids($builder->paginate($first->createNavigator()->getNextRequest())));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cursor pagination requires at least one ORDER BY clause');
        OrderedMagicProduct::query()
            ->orderBy(new Quoted('main.id'))
            ->paginate(new CursorPaginationRequest(perPage: 1));
    }

    public function testOptimizedPaginationFollowsDefaultsAcrossPages(): void
    {
        $builder = OrderedMagicProduct::query();

        $this->assertSame([3, 2, 1], $this->optimizedPageIds($builder, range: false));
        $this->assertSame([3, 2, 1], $this->optimizedPageIds($builder, range: true));
    }

    public function testOptimizedPaginationFollowsOrderAddedByConditionClosure(): void
    {
        $builder = $this->closureOrderedBuilder('id', 'DESC');

        $this->assertSame([3, 2, 1], $this->optimizedPageIds($builder, range: false));
        $this->assertSame([3, 2, 1], $this->optimizedPageIds($builder, range: true));
    }

    public function testOptimizedPaginationAcceptsUnqualifiedEntityColumn(): void
    {
        $builder = UnorderedProduct::query()->orderBy('id', 'DESC');

        $this->assertSame([3, 2, 1], $this->optimizedPageIds($builder, range: false));
        $this->assertSame([3, 2, 1], $this->optimizedPageIds($builder, range: true));
        $this->assertStringEndsWith('ORDER BY "main"."id" DESC', $this->lastStatement());

        $ids = [];
        $builder->chunkPaginate(
            new CursorPaginationRequest(perPage: 1),
            function (iterable $products) use (&$ids): void {
                $ids = [...$ids, ...$this->ids($products)];
            },
            optimized: true,
        );
        $this->assertSame([3, 2, 1], $ids);
    }

    public function testDirectOptimizedPaginatorUsesDefaultsOnBothQueries(): void
    {
        $paginator = new BuilderOffsetPaginator(OrderedMagicProduct::query(), withTotal: false, optimized: true);

        $ids = [];
        foreach ([1, 2, 3] as $page) {
            $ids = [...$ids, ...$this->ids($paginator->paginate(new OffsetPaginationRequest($page, 1)))];
        }

        $this->assertSame([3, 2, 1], $ids);
    }

    public function testOptimizedPaginationWithoutDefaultsReturnsEachRowOnce(): void
    {
        $builders = [
            'custom projection' => OrderedMagicProduct::query()->resetColumns()->column('id'),
            'grouped' => OrderedMagicProduct::query()->groupBy('main.id'),
        ];

        foreach ($builders as $name => $builder) {
            $this->assertEqualsCanonicalizing([1, 2, 3], $this->optimizedPageIds($builder, range: false), $name);
            $this->assertEqualsCanonicalizing([1, 2, 3], $this->optimizedPageIds($builder, range: true), $name);
        }
    }

    public function testDefaultOrderDoesNotLeakIntoWrites(): void
    {
        $builder = OrderedProduct::query();
        $builder->all();

        $builder->update(['sku' => 'C']);
        $this->assertStringNotContainsString('ORDER BY', $this->lastStatement());

        $builder->delete();
        $this->assertStringNotContainsString('ORDER BY', $this->lastStatement());
    }

    private function closureOrderedBuilder(string ...$order): Builder
    {
        return OrderedProduct::query()->where(function ($where) use ($order): void {
            $where->where('id', '>', 0);
            foreach (array_chunk($order, 2) as [$column, $direction]) {
                $this->orderBy($column, $direction);
            }
        });
    }

    private function optimizedPageIds(Builder $builder, bool $range): array
    {
        $ids = [];
        foreach ([1, 2, 3] as $page) {
            $request = match ($range) {
                true => new RangePaginationRequest($page - 1, $page - 1),
                false => new OffsetPaginationRequest(page: $page, perPage: 1),
            };
            $ids = [...$ids, ...$this->ids($builder->paginate($request, optimized: true))];
        }

        return $ids;
    }

    private function ids(iterable $products): array
    {
        $ids = [];
        foreach ($products as $product) {
            $ids[] = (int)$product->id;
        }

        return $ids;
    }

    private function lastStatement(): string
    {
        $logs = $this->logger->getLogs();

        return end($logs)->getStatement();
    }
}

#[Table('product')]
#[OrderBy('sku', 'ASC')]
#[HasMany(OrderedMagicProduct::class, 'variants', ['sku' => 'sku'], orderBy: ['id' => 'ASC'])]
class OrderedProduct extends Entity
{
    public ?int $id = null;
    public string $sku;
}

#[Table('product')]
#[OrderBy('sku', 'ASC')]
#[OrderBy('id', 'DESC')]
class OrderedMagicProduct extends MagicEntity
{
}

#[Table('product')]
#[OrderBy('id', 'ASC')]
#[HasMany(OrderedMagicProduct::class, 'main', ['sku' => 'sku'])]
class OrderedMainProduct extends MagicEntity
{
}

#[Table('product')]
class UnorderedProduct extends MagicEntity
{
}
