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

namespace Hector\Orm\Tests;

use DateTimeZone;
use Hector\Connection\Connection;
use Hector\Connection\Driver\DriverInfo;
use Hector\Connection\Log\Logger;
use Hector\Orm\Exception\OrmException;
use Hector\Orm\Orm;
use Hector\Orm\OrmFactory;
use LogicException;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class OrmFactoryTest extends TestCase
{
    private ?Orm $previousInstance = null;

    protected function setUp(): void
    {
        parent::setUp();

        // OrmFactory::orm() builds a new Orm, which is a singleton; save and clear any
        // existing instance (e.g. the shared test ORM) so the factory can initialize one,
        // then restore it in tearDown to avoid contaminating other tests.
        $property = $this->ormInstanceProperty();
        $this->previousInstance = $property->getValue();
        $property->setValue(null, null);
    }

    protected function tearDown(): void
    {
        $this->ormInstanceProperty()->setValue(null, $this->previousInstance);
        parent::tearDown();
    }

    private function ormInstanceProperty(): ReflectionProperty
    {
        $property = new ReflectionProperty(Orm::class, 'instance');
        PHP_VERSION_ID < 80100 && $property->setAccessible(true);

        return $property;
    }

    public function testOrmWithoutCache(): void
    {
        $connection = new Connection(
            dsn: getenv('MYSQL_DSN') ?: throw new LogicException('Missing env variable "MYSQL_DSN" for tests'),
            logger: new Logger()
        );

        // No cache argument: the factory must not fatal on $cache->set(...).
        $orm = OrmFactory::orm(['schemas' => ['sakila']], $connection);

        $this->assertInstanceOf(Orm::class, $orm);
    }

    public function testOrmWithSqlite(): void
    {
        $connection = new Connection('sqlite::memory:');
        $connection->execute('CREATE TABLE invoice (invoice_id INTEGER PRIMARY KEY, number TEXT NOT NULL)');

        $orm = OrmFactory::orm(['schemas' => ['main']], $connection);

        $this->assertSame('invoice', $orm->getSchemaContainer()->getTable('invoice', 'main')->getName());
    }

    public function testOrmWithoutSchemasDoesNotConnect(): void
    {
        // An empty DSN makes any connection attempt throw.
        $orm = OrmFactory::orm(['dsn' => '', 'schemas' => []], null);

        $this->assertCount(0, $orm->getSchemaContainer());
    }

    public function testSchemaContainerRejectsAnUnsupportedDriver(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriverInfo')->willReturn(new DriverInfo('pgsql', '16.0'));

        $this->expectException(OrmException::class);
        $this->expectExceptionMessage('Unsupported schema driver "pgsql"');

        OrmFactory::schemaContainer($connection, 'main');
    }

    public function testConnectionForwardsOptions(): void
    {
        $connection = OrmFactory::connection([
            'dsn' => 'sqlite::memory:',
            'options' => [PDO::ATTR_CASE => PDO::CASE_UPPER],
        ]);

        $this->assertEquals(PDO::CASE_UPPER, $connection->getPdo()->getAttribute(PDO::ATTR_CASE));
    }

    public function testConnectionOptionsDefaultToEmptyArray(): void
    {
        $connection = OrmFactory::connection(['dsn' => 'sqlite::memory:']);

        $this->assertSame([], $connection->__serialize()['options']);
    }

    public function testConnectionDateTimeDefaults(): void
    {
        $connection = OrmFactory::connection(['dsn' => 'sqlite::memory:']);

        $this->assertSame('Y-m-d H:i:s', $connection->getDateTimeFormat());
        $this->assertNull($connection->getTimezone());
    }

    public function testConnectionForwardsDateTimeFormat(): void
    {
        $connection = OrmFactory::connection([
            'dsn' => 'sqlite::memory:',
            'datetime_format' => 'Y-m-d H:i:s.u',
        ]);

        $this->assertSame('Y-m-d H:i:s.u', $connection->getDateTimeFormat());
    }

    public function testConnectionForwardsTimezoneName(): void
    {
        $connection = OrmFactory::connection(['dsn' => 'sqlite::memory:', 'timezone' => 'Europe/Paris']);

        $this->assertSame('Europe/Paris', $connection->getTimezone()->getName());
    }

    public function testConnectionForwardsTimezoneObject(): void
    {
        $timezone = new DateTimeZone('UTC');
        $connection = OrmFactory::connection(['dsn' => 'sqlite::memory:', 'timezone' => $timezone]);

        $this->assertSame($timezone, $connection->getTimezone());
    }

    public function testConnectionInvalidTimezone(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessage('Invalid "timezone" option "Mars/Olympus" in configuration');

        OrmFactory::connection(['dsn' => 'sqlite::memory:', 'timezone' => 'Mars/Olympus']);
    }
}
