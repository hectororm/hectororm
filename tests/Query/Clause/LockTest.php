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

namespace Hector\Query\Tests\Clause;

use Hector\Connection\Bind\BindParamList;
use Hector\Query\Clause\Lock;
use PHPUnit\Framework\TestCase;

class LockTest extends TestCase
{
    public function testResetLock(): void
    {
        $clause = new class {
            use Lock;
        };
        $binds = new BindParamList();
        $clause->resetLock();

        $this->assertNull($clause->lock->getStatement($binds));
        $this->assertSame($clause, $clause->lock->builder);

        $clause->forUpdate();

        $this->assertNotNull($clause->lock->getStatement($binds));

        $this->assertSame($clause, $clause->resetLock());
        $this->assertNull($clause->lock->getStatement($binds));
    }

    public function testForUpdate(): void
    {
        $clause = new class {
            use Lock;
        };
        $binds = new BindParamList();
        $clause->resetLock();

        $this->assertSame($clause, $clause->forUpdate());
        $this->assertSame('FOR UPDATE', $clause->lock->getStatement($binds));

        $clause->forUpdate(skipLocked: true);
        $this->assertSame('FOR UPDATE SKIP LOCKED', $clause->lock->getStatement($binds));

        $clause->forUpdate();
        $this->assertSame('FOR UPDATE', $clause->lock->getStatement($binds));
        $this->assertEmpty($binds);
    }

    public function testForShare(): void
    {
        $clause = new class {
            use Lock;
        };
        $binds = new BindParamList();
        $clause->resetLock();

        $this->assertSame($clause, $clause->forShare());
        $this->assertSame('LOCK IN SHARE MODE', $clause->lock->getStatement($binds));

        $clause->forShare(skipLocked: true);
        $this->assertSame('LOCK IN SHARE MODE SKIP LOCKED', $clause->lock->getStatement($binds));

        // The last lock mode wins.
        $clause->forUpdate();
        $this->assertSame('FOR UPDATE', $clause->lock->getStatement($binds));
        $clause->forShare();
        $this->assertSame('LOCK IN SHARE MODE', $clause->lock->getStatement($binds));

        $clause->resetLock();
        $this->assertNull($clause->lock->getStatement($binds));
        $this->assertEmpty($binds);
    }
}
