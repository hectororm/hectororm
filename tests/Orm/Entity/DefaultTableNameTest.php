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

declare(strict_types=1);

namespace {
    use Hector\Orm\Entity\MagicEntity;

    class FilmActor extends MagicEntity
    {
    }
}

namespace Hector\Orm\Tests\Entity {
    use Hector\Orm\Entity\MagicEntity;
    use Hector\Orm\Entity\ReflectionEntity;
    use Hector\Orm\Tests\AbstractTestCase;

    class FilmActor extends MagicEntity
    {
    }

    class DefaultTableNameTest extends AbstractTestCase
    {
        public function testDefaultTableNameUsesTheShortClassName(): void
        {
            $this->assertSame('film_actor', (new ReflectionEntity(\FilmActor::class))->table);
            $this->assertSame('film_actor', (new ReflectionEntity(FilmActor::class))->table);
        }
    }
}
