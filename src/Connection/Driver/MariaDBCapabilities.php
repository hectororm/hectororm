<?php
/*
 * This file is part of Hector ORM.
 *
 * @license   https://opensource.org/licenses/MIT MIT License
 * @copyright 2025 Ronan GIRON
 * @author    Ronan GIRON <https://github.com/ElGigi>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code, to the root.
 */

declare(strict_types=1);

namespace Hector\Connection\Driver;

class MariaDBCapabilities implements DriverCapabilities
{
    public function __construct(private DriverInfo $driverInfo)
    {
    }

    /**
     * @inheritDoc
     */
    public function hasGeneratedColumns(): bool
    {
        if ('mariadb' !== $this->driverInfo->getDriver() ||
            1 !== preg_match('/^(\d+\.\d+\.\d+)(?:[-+].*)?$/', $this->driverInfo->getVersion(), $matches)) {
            return false;
        }

        // Earlier releases use PERSISTENT instead of the STORED grammar emitted by Hector.
        return version_compare($matches[1], '10.2.1', '>=');
    }

    /**
     * @inheritDoc
     */
    public function hasVirtualGeneratedColumns(): bool
    {
        return $this->hasGeneratedColumns();
    }

    /**
     * @inheritDoc
     */
    public function hasLock(): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    public function hasLockAndSkip(): bool
    {
        return version_compare($this->driverInfo->getVersion(), '10.6.0', '>=');
    }

    /**
     * @inheritDoc
     */
    public function hasForShare(): bool
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function hasWindowFunctions(): bool
    {
        return version_compare($this->driverInfo->getVersion(), '10.2.0', '>=');
    }

    /**
     * @inheritDoc
     */
    public function hasJson(): bool
    {
        return version_compare($this->driverInfo->getVersion(), '10.2.0', '>=');
    }

    /**
     * @inheritDoc
     */
    public function hasStrictMode(): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    public function hasRenameColumn(): bool
    {
        return version_compare($this->driverInfo->getVersion(), '10.5.2', '>=');
    }

    /**
     * @inheritDoc
     */
    public function hasTransactionalDdl(): bool
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function hasCheckConstraints(): bool
    {
        if ('mariadb' !== $this->driverInfo->getDriver() ||
            1 !== preg_match('/^(\d+\.\d+\.\d+)(?:[-+].*)?$/', $this->driverInfo->getVersion(), $matches)) {
            return false;
        }

        return version_compare($matches[1], '10.2.1', '>=');
    }

    /**
     * @inheritDoc
     */
    public function hasDropCheck(): bool
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function hasUpsert(): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    public function hasInsertRowAlias(): bool
    {
        return false;
    }
}
