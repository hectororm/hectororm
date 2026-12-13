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

namespace Hector\Query\Tests\Component;

use Hector\Connection\Bind\BindParamList;
use Hector\Connection\Driver\DriverInfo;
use Hector\Query\Component\Lock;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class LockTest extends TestCase
{
    public function testGetStatementWithoutLock(): void
    {
        $lock = new Lock();
        $binds = new BindParamList();

        $this->assertNull($lock->getMode());
        $this->assertFalse($lock->isSkipLocked());
        $this->assertNull($lock->getStatement($binds));
        $this->assertNull($lock->getStatement($binds, new DriverInfo('mysql', '8.0.30')));
        $this->assertEmpty($binds);
    }

    public function testSetLock(): void
    {
        $lock = new Lock();
        $lock->setLock(Lock::FOR_UPDATE, true);

        $this->assertSame(Lock::FOR_UPDATE, $lock->getMode());
        $this->assertTrue($lock->isSkipLocked());

        $lock->setLock(null, true);

        $this->assertNull($lock->getMode());
        $this->assertFalse($lock->isSkipLocked());
    }

    public function testSetLockWithUnknownMode(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Lock())->setLock('FOR SHARE');
    }

    public function testGetStatementWithoutDriverInfo(): void
    {
        $lock = new Lock();
        $binds = new BindParamList();

        $lock->setLock(Lock::FOR_UPDATE);
        $this->assertSame('FOR UPDATE', $lock->getStatement($binds));

        $lock->setLock(Lock::FOR_UPDATE, true);
        $this->assertSame('FOR UPDATE SKIP LOCKED', $lock->getStatement($binds));
        $this->assertEmpty($binds);
    }

    /**
     * @dataProvider driverProvider
     */
    public function testGetStatementIsDriverAware(
        string $driver,
        string $version,
        bool $skipLocked,
        ?string $expected,
    ): void {
        $lock = new Lock();
        $lock->setLock(Lock::FOR_UPDATE, $skipLocked);

        $this->assertSame($expected, $lock->getStatement(new BindParamList(), new DriverInfo($driver, $version)));
    }

    public function driverProvider(): array
    {
        return [
            // SKIP LOCKED only when requested and supported.
            'mysql 8.0' => ['mysql', '8.0.30', false, 'FOR UPDATE'],
            'mysql 8.0 skip locked' => ['mysql', '8.0.30', true, 'FOR UPDATE SKIP LOCKED'],
            // MySQL < 8.0 locks rows but has no SKIP LOCKED: plain FOR UPDATE.
            'mysql 5.7' => ['mysql', '5.7.40', false, 'FOR UPDATE'],
            'mysql 5.7 skip locked' => ['mysql', '5.7.40', true, 'FOR UPDATE'],
            'mariadb 10.5 skip locked' => ['mariadb', '10.5.0', true, 'FOR UPDATE'],
            'mariadb 10.6' => ['mariadb', '10.6.0', false, 'FOR UPDATE'],
            'mariadb 10.6 skip locked' => ['mariadb', '10.6.0', true, 'FOR UPDATE SKIP LOCKED'],
            'pgsql' => ['pgsql', '16.0', false, 'FOR UPDATE'],
            'pgsql skip locked' => ['pgsql', '16.0', true, 'FOR UPDATE SKIP LOCKED'],
            // No row-level locking: no clause.
            'sqlite' => ['sqlite', '3.45.0', false, null],
            'sqlite skip locked' => ['sqlite', '3.45.0', true, null],
            'unknown' => ['oci', '19.0.0', false, null],
        ];
    }
}
