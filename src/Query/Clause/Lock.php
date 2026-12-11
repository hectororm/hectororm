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

namespace Hector\Query\Clause;

use Hector\Query\Component;

trait Lock
{
    public Component\Lock $lock;

    /**
     * Reset lock.
     *
     * Only removes the lock clause from the next queries: a lock already acquired is held until the end of the
     * transaction.
     *
     * @return static
     */
    public function resetLock(): static
    {
        $this->lock = new Component\Lock($this);

        return $this;
    }

    /**
     * Lock selected rows for update (FOR UPDATE).
     *
     * Requires an active transaction: locks are released on commit or rollback.
     *
     * @param bool $skipLocked Skip rows already locked by another transaction instead of waiting for them
     *                         (FOR UPDATE SKIP LOCKED, if supported by driver)
     *
     * @return static
     */
    public function forUpdate(bool $skipLocked = false): static
    {
        $this->lock->setLock(Component\Lock::FOR_UPDATE, $skipLocked);

        return $this;
    }

    /**
     * Lock selected rows in share mode (FOR SHARE, or LOCK IN SHARE MODE depending on the driver).
     *
     * Other transactions can read and share-lock the rows, but cannot modify or delete them until the end of the
     * transaction. Requires an active transaction: locks are released on commit or rollback.
     *
     * @param bool $skipLocked Skip rows already locked by another transaction instead of waiting for them
     *                         (SKIP LOCKED, if supported by driver)
     *
     * @return static
     */
    public function forShare(bool $skipLocked = false): static
    {
        $this->lock->setLock(Component\Lock::FOR_SHARE, $skipLocked);

        return $this;
    }
}
