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

namespace Hector\Query;

use Closure;

/**
 * An internal condition operand evaluated when the statement is rendered.
 *
 * @internal
 */
final class DeferredValue
{
    /** @param Closure(): mixed $resolve */
    public function __construct(private Closure $resolve)
    {
    }

    public static function resolve(mixed $value): mixed
    {
        return $value instanceof self ? ($value->resolve)() : $value;
    }
}
