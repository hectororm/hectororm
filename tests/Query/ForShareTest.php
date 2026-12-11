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

namespace Hector\Query\Tests;

use Hector\Connection\Connection;
use Hector\Query\QueryBuilder;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Real shared row locks with two connections (MySQL/MariaDB).
 */
class ForShareTest extends TestCase
{
    private const TABLE = 'hector_for_share_test';

    private ?Connection $holder = null;
    private ?Connection $connection = null;

    protected function setUp(): void
    {
        $dsn = getenv('MYSQL_DSN');
        if (false === $dsn || '' === $dsn) {
            $this->markTestSkipped('MYSQL_DSN is required');
        }

        $this->holder = new Connection($dsn);
        $this->connection = new Connection($dsn);

        $this->holder->execute('DROP TABLE IF EXISTS ' . self::TABLE);
        $this->holder->execute(
            'CREATE TABLE ' . self::TABLE . ' (' .
            'id INTEGER NOT NULL PRIMARY KEY, label VARCHAR(50) NOT NULL' .
            ') ENGINE=InnoDB'
        );
        $this->holder->execute('INSERT INTO ' . self::TABLE . ' (id, label) VALUES (1, \'one\'), (2, \'two\')');
        $this->connection->execute('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        if (null === $this->holder) {
            return;
        }

        $this->holder->inTransaction() && $this->holder->rollBack(true);
        $this->connection->inTransaction() && $this->connection->rollBack(true);
        $this->holder->execute('DROP TABLE IF EXISTS ' . self::TABLE);
        $this->holder = $this->connection = null;
    }

    private function builder(Connection $connection): QueryBuilder
    {
        return (new QueryBuilder($connection))->from(self::TABLE);
    }

    private function assertLockWaitTimeout(callable $callback): void
    {
        try {
            $callback();
            $this->fail('A lock wait timeout was expected');
        } catch (PDOException $exception) {
            $this->assertTrue(
                $this->connection->getDriverInfo()->isRetryable($exception),
                $exception->getMessage()
            );
        }
    }

    public function testSharedLocksCoexist(): void
    {
        $this->holder->beginTransaction();
        $this->assertSame('one', $this->builder($this->holder)->where('id', 1)->forShare()->fetchOne()['label']);

        $this->connection->beginTransaction();
        $this->assertSame('one', $this->builder($this->connection)->where('id', 1)->forShare()->fetchOne()['label']);
    }

    public function testSharedLockBlocksExclusiveLockAndUpdate(): void
    {
        $this->holder->beginTransaction();
        $this->builder($this->holder)->where('id', 1)->forShare()->fetchOne();

        $this->connection->beginTransaction();
        $this->assertLockWaitTimeout(
            fn(): ?array => $this->builder($this->connection)->where('id', 1)->forUpdate()->fetchOne()
        );
        $this->assertLockWaitTimeout(
            fn(): int => $this->builder($this->connection)->where('id', 1)->update(['label' => 'changed'])
        );
    }

    public function testExclusiveLockBlocksSharedLock(): void
    {
        $this->holder->beginTransaction();
        $this->builder($this->holder)->where('id', 1)->forUpdate()->fetchOne();

        $this->connection->beginTransaction();
        $this->assertLockWaitTimeout(
            fn(): ?array => $this->builder($this->connection)->where('id', 1)->forShare()->fetchOne()
        );
    }

    public function testForShareSkipLocked(): void
    {
        if (false === $this->connection->getDriverInfo()->getCapabilities()->hasLockAndSkip()) {
            $this->markTestSkipped('SKIP LOCKED is not supported by this database version');
        }

        $this->holder->beginTransaction();
        $this->builder($this->holder)->where('id', 1)->forUpdate()->fetchOne();

        $this->connection->beginTransaction();
        $builder = $this->builder($this->connection)->forShare(skipLocked: true);

        $this->assertNull((clone $builder)->where('id', 1)->fetchOne());
        $this->assertSame(['2'], array_map('strval', iterator_to_array($builder->columns('id')->fetchColumn())));
    }
}
