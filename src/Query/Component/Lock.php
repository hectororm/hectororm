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
     * @param string|null $mode Lock mode (Lock::FOR_UPDATE), null to remove the lock
     * @param bool $skipLocked Skip rows already locked instead of waiting for them (if supported by driver)
     *
     * @throws InvalidArgumentException If the lock mode is unknown
     */
    public function setLock(?string $mode, bool $skipLocked = false): void
    {
        if (null !== $mode && self::FOR_UPDATE !== $mode) {
            throw new InvalidArgumentException(sprintf('Unknown lock mode "%s"', $mode));
        }

        $this->mode = $mode;
        $this->skipLocked = null !== $mode && $skipLocked;
    }

    /**
     * @inheritDoc
     *
     * Without driver information, the requested clause is emitted as is. Otherwise, SKIP LOCKED is only emitted
     * when the driver supports it, falling back to a plain FOR UPDATE; drivers without row locking (e.g. SQLite)
     * get no clause.
     */
    public function getStatement(
        BindParamList $bindParams,
        ?DriverInfo $driverInfo = null,
    ): ?string {
        if (null === $this->mode) {
            return null;
        }

        if (null === $driverInfo) {
            return $this->mode . (true === $this->skipLocked ? ' SKIP LOCKED' : '');
        }

        $capabilities = $driverInfo->getCapabilities();

        return match (true) {
            true === $this->skipLocked && $capabilities->hasLockAndSkip() => $this->mode . ' SKIP LOCKED',
            $capabilities->hasLock() => $this->mode,
            default => null,
        };
    }
}
