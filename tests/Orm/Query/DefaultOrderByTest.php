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

use Hector\Connection\Connection;
use Hector\Connection\Log\Logger;
use Hector\Orm\Attributes\HasMany;
use Hector\Orm\Attributes\OrderBy;
use Hector\Orm\Attributes\Table;
use Hector\Orm\Entity\Entity;
use Hector\Orm\Entity\MagicEntity;
use Hector\Orm\Orm;
use Hector\Pagination\Request\CursorPaginationRequest;
use Hector\Schema\Generator\Sqlite;
use PHPUnit\Framework\TestCase;

class DefaultOrderByTest extends TestCase
{
    private ?Orm $previousOrm;
    private Logger $logger;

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
        Orm::$instance = $this->previousOrm;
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

    public function testCursorPaginationUsesBothDefaultColumns(): void
    {
        $builder = OrderedMagicProduct::query();
        $first = $builder->paginate(new CursorPaginationRequest(perPage: 1), optimized: true);
        $this->assertEquals(['sku' => 'A', 'id' => 3], $first->getNextPosition());

        $second = $builder->paginate($first->createNavigator()->getNextRequest(), optimized: true);
        $this->assertSame(2, (int)$second->getItems()[0]->id);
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

    private function lastStatement(): string
    {
        $logs = $this->logger->getLogs();

        return end($logs)->getStatement();
    }
}

#[Table('product', 'main')]
#[OrderBy('sku', 'ASC')]
#[HasMany(OrderedMagicProduct::class, 'variants', ['sku' => 'sku'], orderBy: ['id' => 'ASC'])]
class OrderedProduct extends Entity
{
    public ?int $id = null;
    public string $sku;
}

#[Table('product', 'main')]
#[OrderBy('sku', 'ASC')]
#[OrderBy('id', 'DESC')]
class OrderedMagicProduct extends MagicEntity
{
}
