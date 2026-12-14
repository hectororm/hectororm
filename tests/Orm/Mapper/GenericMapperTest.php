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

namespace Hector\Orm\Tests\Mapper;

use Hector\DataTypes\Type\JsonType;
use Hector\Orm\Attributes\Mapper;
use Hector\Orm\Attributes\Table;
use Hector\Orm\Attributes\Type;
use Hector\Orm\Entity\Entity;
use Hector\Orm\Mapper\GenericMapper;
use Hector\Orm\Tests\AbstractTestCase;
use Hector\Orm\Tests\Fake\Entity\Film;
use Hector\Orm\Tests\Fake\Entity\FilmIncomplete;
use Hector\Orm\Tests\Fake\Entity\Language;
use TypeError;

class GenericMapperTest extends AbstractTestCase
{
    public function testHydrateEntity(): void
    {
        $mapper = new GenericMapper(Film::class, $this->getOrm()->getStorage());
        $entity = new Film();
        $mapper->hydrateEntity($entity, ['film_id' => 1, 'description' => 'foo', 'unknown' => 'bar']);

        $this->assertEquals(1, $entity->film_id);
        $this->assertEquals('foo', $entity->description);
    }

    public function testHydrateEntityWithIncompleteEntity(): void
    {
        $mapper = new GenericMapper(Film::class, $this->getOrm()->getStorage());
        $entity = new FilmIncomplete();
        $mapper->hydrateEntity($entity, ['film_id' => 1, 'description' => 'foo', 'unknown' => 'bar']);

        $this->assertEquals(1, $entity->film_id);
    }

    public function testHydrateEntityWithBadEntity(): void
    {
        $this->expectException(TypeError::class);

        $mapper = new GenericMapper(Film::class, $this->getOrm()->getStorage());
        $entity = new Language();
        $mapper->hydrateEntity($entity, ['author_id' => 1]);
    }

    public function testSavePreservesUnmappedColumns(): void
    {
        $connection = $this->getOrm()->getConnection();
        $connection->beginTransaction();

        try {
            $connection->execute(
                "INSERT INTO film (title, description, language_id, length) VALUES ('Original', 'Summary', 1, 90)"
            );
            $id = (int)$connection->getLastInsertId();
            $film = PartiallyMappedFilm::findOrFail($id);
            $this->assertFalse($film->isAltered());
            $film->save();

            $query = 'SELECT title, description, length FROM film WHERE film_id = ?';
            $row = $connection->fetchOne($query, [$id]);
            $this->assertSame(90, (int)$row['length']);

            $film->title = 'Revised';
            $film->description = null;
            $film->save();

            $row = $connection->fetchOne($query, [$id]);
            $this->assertSame('Revised', $row['title']);
            $this->assertNull($row['description']);
            $this->assertSame(90, (int)$row['length']);
        } finally {
            $connection->rollBack();
        }
    }

    public function testSaveUsesCustomColumnMapping(): void
    {
        $connection = $this->getOrm()->getConnection();
        $connection->beginTransaction();

        try {
            $connection->execute("INSERT INTO film_text (film_id, title, description) VALUES (-1, 'Film', 'Ada')");
            $film = CustomMappedFilm::findOrFail(-1);
            $this->assertSame('Ada', $film->summary);
            $this->assertSame('Ada', $this->getOrm()->getMapper($film)->collectEntity($film)['description']);
            $this->assertSame(
                ['description' => 'Ada', 'title' => 'Film', 'film_id' => -1],
                $this->getOrm()->getMapper($film)->collectEntity($film, ['description', 'title', 'film_id'])
            );
            $this->assertFalse($film->isAltered());

            $film->summary = 'Grace';
            $this->assertTrue($film->isAltered('description'));
            $film->save();

            $query = 'SELECT description FROM film_text WHERE film_id = -1';
            $this->assertSame('Grace', $connection->fetchOne($query)['description']);

            $film->summary = null;
            $film->save();
            $this->assertNull($connection->fetchOne($query)['description']);
        } finally {
            $connection->rollBack();
        }
    }

    public function testIsAlteredOnlyCollectsRequestedColumns(): void
    {
        $mapper = $this->getOrm()->getMapper(FilmWithJsonDescription::class);
        $query = FilmWithJsonDescription::query()->resetColumns()->column('film_id')->where('film_id', 1);
        $film = $mapper->fetchOneWithBuilder($query);
        $film->description = [NAN];

        $this->assertFalse($film->isAltered('film_id'));
    }

    public function testCollectEntity(): void
    {
        $entity = new Film();
        $entity->film_id = 123;
        $entity->title = 'Foo';
        $entity->description = 'Bar';
        $mapper = new GenericMapper(Film::class, $this->getOrm()->getStorage());

        $this->assertEquals(
            [
                'film_id' => 123,
                'title' => 'Foo',
                'description' => 'Bar',
                'release_year' => null,
                'language_id' => null,
                'original_language_id' => null,
                'rental_duration' => null,
                'rental_rate' => null,
                'length' => null,
                'replacement_cost' => null,
                'rating' => null,
                'special_features' => null,
                'last_update' => null,
            ],
            $mapper->collectEntity($entity)
        );
    }

    public function testCollectEntityWithSpecifiedColumns(): void
    {
        $entity = new Film();
        $entity->film_id = 123;
        $entity->title = 'Foo';
        $entity->description = 'Bar';
        $mapper = new GenericMapper(Film::class, $this->getOrm()->getStorage());

        $this->assertEquals(
            [
                'film_id' => 123,
                'title' => 'Foo',
            ],
            $mapper->collectEntity($entity, ['film_id', 'title'])
        );
    }

    public function testCollectEntityWithSpecifiedColumnsOrdered(): void
    {
        $entity = new Film();
        $entity->film_id = 123;
        $entity->title = 'Foo';
        $entity->description = 'Bar';
        $mapper = new GenericMapper(Film::class, $this->getOrm()->getStorage());

        $this->assertSame(
            [
                'title' => 'Foo',
                'film_id' => 123,
            ],
            $mapper->collectEntity($entity, ['title', 'film_id'])
        );
    }

    public function testCollectEntityWithBadEntity(): void
    {
        $this->expectException(TypeError::class);

        $mapper = new GenericMapper(Film::class, $this->getOrm()->getStorage());
        $entity = new Language();
        $mapper->collectEntity($entity);
    }
}

#[Table('film')]
class PartiallyMappedFilm extends Entity
{
    public ?int $film_id = null;
    public string $title;
    public ?string $description = null;
}

#[Table('film_text')]
#[Mapper(CustomFilmMapper::class)]
class CustomMappedFilm extends Entity
{
    public ?int $film_id = null;
    public string $title;
    public ?string $summary = null;
}

class CustomFilmMapper extends GenericMapper
{
    public function hydrateEntity(Entity $entity, array $data): void
    {
        parent::hydrateEntity($entity, $data);
        if (array_key_exists('description', $data)) {
            $entity->summary = $data['description'];
        }
    }

    public function collectEntity(Entity $entity, ?array $columns = null): array
    {
        $data = parent::collectEntity($entity, $columns);
        if (array_key_exists('description', $data)) {
            $data['description'] = $entity->summary;
        }

        return $data;
    }
}

#[Table('film')]
#[Type('description', JsonType::class)]
class FilmWithJsonDescription extends Entity
{
    public ?int $film_id = null;
    public ?array $description = null;
}
