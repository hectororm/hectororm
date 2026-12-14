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

namespace Hector\Orm\Tests\Fake\Enum;

/**
 * The 16 bytes of a1b40c5c-e2a4-4b5c-990b-5feacdbdbe61.
 */
enum UuidKey: string
{
    case A = "\xa1\xb4\x0c\x5c\xe2\xa4\x4b\x5c\x99\x0b\x5f\xea\xcd\xbd\xbe\x61";
}
