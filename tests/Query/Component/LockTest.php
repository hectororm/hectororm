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

        (new Lock())->setLock('FOR NO KEY UPDATE');
    }

    public function testGetStatementWithoutDriverInfo(): void
    {
        $lock = new Lock();
        $binds = new BindParamList();

        $lock->setLock(Lock::FOR_UPDATE);
        $this->assertSame('FOR UPDATE', $lock->getStatement($binds));

        $lock->setLock(Lock::FOR_UPDATE, true);
        $this->assertSame('FOR UPDATE SKIP LOCKED', $lock->getStatement($binds));

        // MySQL/MariaDB syntax working on every version.
        $lock->setLock(Lock::FOR_SHARE);
        $this->assertSame('LOCK IN SHARE MODE', $lock->getStatement($binds));

        $lock->setLock(Lock::FOR_SHARE, true);
        $this->assertSame('LOCK IN SHARE MODE SKIP LOCKED', $lock->getStatement($binds));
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
        string $mode = Lock::FOR_UPDATE,
    ): void {
        $lock = new Lock();
        $lock->setLock($mode, $skipLocked);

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
            // Shared lock: FOR SHARE on MySQL 8.0+ / PostgreSQL, LOCK IN SHARE MODE on MySQL < 8.0 / MariaDB.
            'share mysql 8.0' => ['mysql', '8.0.30', false, 'FOR SHARE', Lock::FOR_SHARE],
            'share mysql 8.0 skip locked' => ['mysql', '8.0.30', true, 'FOR SHARE SKIP LOCKED', Lock::FOR_SHARE],
            'share mysql 5.7' => ['mysql', '5.7.40', false, 'LOCK IN SHARE MODE', Lock::FOR_SHARE],
            'share mysql 5.7 skip locked' => ['mysql', '5.7.40', true, 'LOCK IN SHARE MODE', Lock::FOR_SHARE],
            'share mariadb 10.5 skip locked' => ['mariadb', '10.5.0', true, 'LOCK IN SHARE MODE', Lock::FOR_SHARE],
            'share mariadb 10.6' => ['mariadb', '10.6.0', false, 'LOCK IN SHARE MODE', Lock::FOR_SHARE],
            'share mariadb 10.6 skip locked' => [
                'mariadb',
                '10.6.0',
                true,
                'LOCK IN SHARE MODE SKIP LOCKED',
                Lock::FOR_SHARE,
            ],
            'share pgsql' => ['pgsql', '16.0', false, 'FOR SHARE', Lock::FOR_SHARE],
            'share pgsql skip locked' => ['pgsql', '16.0', true, 'FOR SHARE SKIP LOCKED', Lock::FOR_SHARE],
            'share pgsql 9.4 skip locked' => ['pgsql', '9.4.0', true, 'FOR SHARE', Lock::FOR_SHARE],
            'share sqlite' => ['sqlite', '3.45.0', true, null, Lock::FOR_SHARE],
            'share unknown' => ['oci', '19.0.0', false, null, Lock::FOR_SHARE],
        ];
    }
}
