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

namespace Hector\Orm\Tests\Pagination;

use Hector\Orm\Pagination\BuilderOffsetPaginator;
use Hector\Orm\Query\Builder;
use Hector\Orm\Tests\AbstractTestCase;
use Hector\Orm\Tests\Fake\Entity\Address;
use Hector\Orm\Tests\Fake\Entity\Film;
use Hector\Pagination\OffsetPagination;
use Hector\Pagination\Request\OffsetPaginationRequest;

class BuilderOffsetPaginatorTest extends AbstractTestCase
{
    public function testPaginateReturnsOffsetPagination(): void
    {
        $builder = new Builder(Film::class);

        $paginator = new BuilderOffsetPaginator($builder, withTotal: false);
        $request = new OffsetPaginationRequest(page: 1, perPage: 5);

        $result = $paginator->paginate($request);

        $this->assertInstanceOf(OffsetPagination::class, $result);
        $this->assertLessThanOrEqual(5, count($result->getItems()));
        $this->assertEquals(5, $result->getPerPage());
        $this->assertEquals(1, $result->getCurrentPage());
    }

    public function testPaginateReturnsEntities(): void
    {
        $builder = new Builder(Film::class);

        $paginator = new BuilderOffsetPaginator($builder, withTotal: false);
        $request = new OffsetPaginationRequest(page: 1, perPage: 3);

        $result = $paginator->paginate($request);
        $items = $result->getItems();

        $this->assertNotEmpty($items);
        $this->assertContainsOnlyInstancesOf(Film::class, $items);
    }

    public function testPaginateWithTotal(): void
    {
        $builder = new Builder(Film::class);

        $paginator = new BuilderOffsetPaginator($builder, withTotal: true);
        $request = new OffsetPaginationRequest(page: 1, perPage: 5);

        $result = $paginator->paginate($request);

        $this->assertNotNull($result->getTotal());
        $this->assertGreaterThan(0, $result->getTotal());
    }

    public function testPaginateWithoutTotal(): void
    {
        $builder = new Builder(Film::class);

        $paginator = new BuilderOffsetPaginator($builder, withTotal: false);
        $request = new OffsetPaginationRequest(page: 1, perPage: 5);

        $result = $paginator->paginate($request);

        $this->assertNull($result->getTotal());
    }

    public function testPaginateHasMoreDetection(): void
    {
        $builder = new Builder(Film::class);

        $paginator = new BuilderOffsetPaginator($builder, withTotal: false);
        $request = new OffsetPaginationRequest(page: 1, perPage: 1);

        $result = $paginator->paginate($request);

        // Database has many films, so hasMore should be true
        $this->assertTrue($result->hasMore());
    }

    public function testPaginateSecondPage(): void
    {
        $builder = new Builder(Film::class);

        $paginator = new BuilderOffsetPaginator($builder, withTotal: false);
        $firstPage = $paginator->paginate(new OffsetPaginationRequest(page: 1, perPage: 2));
        $secondPage = $paginator->paginate(new OffsetPaginationRequest(page: 2, perPage: 2));

        $firstItems = $firstPage->getItems();
        $secondItems = $secondPage->getItems();

        $this->assertNotEmpty($firstItems);
        $this->assertNotEmpty($secondItems);
        $this->assertNotEquals($firstItems[0]->film_id, $secondItems[0]->film_id);
    }

    public function testOptimizedTotalIsNotInflatedByDuplicatingJoin(): void
    {
        // A one-to-many JOIN (film -> film_actor) duplicates film rows: a plain
        // COUNT(*) over the joined rows would count actor links instead of films.
        $makeJoined = static fn(): Builder => (new Builder(Film::class))
            ->innerJoin('film_actor', 'main.film_id = film_actor.film_id');

        // Real number of distinct films that have at least one actor.
        $distinctFilms = $makeJoined()->distinct()->count();

        // Sanity check: the raw (non-distinct) row count is inflated above it.
        $rawRows = $makeJoined()->count();
        $this->assertGreaterThan($distinctFilms, $rawRows);

        // The optimized total must equal the number of distinct films, not joined rows.
        $optimizedTotal = (new BuilderOffsetPaginator($makeJoined(), withTotal: true, optimized: true))
            ->paginate(new OffsetPaginationRequest(page: 1, perPage: 5))
            ->getTotal();

        $this->assertSame($distinctFilms, $optimizedTotal);
    }

    public function testOptimizedPaginationQualifiesOnlyUnqualifiedEntityColumns(): void
    {
        $connection = $this->getOrm()->getConnection();
        $pageIds = function (Builder $builder): array {
            $ids = [];
            foreach ([1, 2, 3] as $page) {
                foreach ($builder->paginate(new OffsetPaginationRequest($page, 2), optimized: true) as $address) {
                    $ids[] = $address->address_id;
                }
            }

            return $ids;
        };
        $lastStatement = function () use ($connection): string {
            $logs = $connection->getLogger()->getLogs();

            return end($logs)->getStatement();
        };

        // `city` only belongs to the joined table: the outer query reads it from the pagination subquery.
        $builder = (new Builder(Address::class))
            ->where('city.city', 'LIKE', 'A%')
            ->orderBy('city', 'DESC')
            ->orderBy('address_id');
        $expected = $connection->fetchColumn(
            'SELECT a.address_id FROM address a INNER JOIN city c ON c.city_id = a.city_id ' .
            "WHERE c.city LIKE 'A%' ORDER BY c.city DESC, a.address_id LIMIT 6"
        );

        $this->assertEquals(iterator_to_array($expected), $pageIds($builder));
        $this->assertStringEndsWith('ORDER BY city DESC, `main`.`address_id`', $lastStatement());

        // `location` is selected through a function: the unqualified name already designates that select alias.
        $builder = (new Builder(Address::class))->orderBy('location')->orderBy('main.address_id');
        $pageIds($builder);
        $this->assertStringEndsWith('ORDER BY location, main.address_id', $lastStatement());
    }
}
