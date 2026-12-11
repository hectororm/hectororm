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

namespace Hector\Query\Component;

use Hector\Connection\Bind\BindParamList;
use Hector\Connection\Driver\DriverInfo;
use InvalidArgumentException;

class Lock extends AbstractComponent
{
    public const FOR_UPDATE = 'FOR UPDATE';
    public const FOR_SHARE = 'FOR SHARE';

    private ?string $mode = null;
    private bool $skipLocked = false;

    /**
     * Get lock mode.
     *
     * @return string|null
     */
    public function getMode(): ?string
    {
        return $this->mode;
    }

    /**
     * Skip locked rows?
     *
     * @return bool
     */
    public function isSkipLocked(): bool
    {
        return $this->skipLocked;
    }

    /**
     * Set lock.
     *
     * @param string|null $mode Lock mode (Lock::FOR_UPDATE or Lock::FOR_SHARE), null to remove the lock
     * @param bool $skipLocked Skip rows already locked instead of waiting for them (if supported by driver)
     *
     * @throws InvalidArgumentException If the lock mode is unknown
     */
    public function setLock(?string $mode, bool $skipLocked = false): void
    {
        if (null !== $mode && false === in_array($mode, [self::FOR_UPDATE, self::FOR_SHARE], true)) {
            throw new InvalidArgumentException(sprintf('Unknown lock mode "%s"', $mode));
        }

        $this->mode = $mode;
        $this->skipLocked = null !== $mode && $skipLocked;
    }

    /**
     * @inheritDoc
     *
     * The shared lock is rendered FOR SHARE when the driver supports this syntax (MySQL 8.0+, PostgreSQL), and
     * LOCK IN SHARE MODE otherwise (MySQL < 8.0, MariaDB). Without driver information, the MySQL/MariaDB syntax
     * working on every version is used (LOCK IN SHARE MODE), and SKIP LOCKED is emitted as requested. Otherwise,
     * SKIP LOCKED is only emitted when the driver supports it; drivers without row locking (e.g. SQLite) get no clause.
     */
    public function getStatement(
        BindParamList $bindParams,
        ?DriverInfo $driverInfo = null,
    ): ?string {
        if (null === $this->mode) {
            return null;
        }

        if (null === $driverInfo) {
            return $this->getModeClause(false) . (true === $this->skipLocked ? ' SKIP LOCKED' : '');
        }

        $capabilities = $driverInfo->getCapabilities();

        if (false === $capabilities->hasLock()) {
            return null;
        }

        $clause = $this->getModeClause($capabilities->hasForShare());

        if (true === $this->skipLocked && $capabilities->hasLockAndSkip()) {
            return $clause . ' SKIP LOCKED';
        }

        return $clause;
    }

    /**
     * Get the clause of the lock mode.
     *
     * @param bool $forShare Use the FOR SHARE syntax for shared locks, LOCK IN SHARE MODE otherwise
     *
     * @return string
     */
    private function getModeClause(bool $forShare): string
    {
        if (self::FOR_SHARE === $this->mode && false === $forShare) {
            return 'LOCK IN SHARE MODE';
        }

        return $this->mode;
    }
}
