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

namespace Hector\Orm\Tests\Entity;

use Hector\Orm\Entity\PivotData;
use PHPUnit\Framework\TestCase;

class PivotDataTest extends TestCase
{
    public function testPayloadSerializedWithoutLoadedDataIsReadable(): void
    {
        // As serialized before the "loadedData" and "table" properties existed.
        $pivot = unserialize(
            'O:27:"' . PivotData::class . '":2:{'
            . 's:33:"' . "\0" . PivotData::class . "\0" . 'keys";a:1:{s:7:"user_id";i:1;}'
            . 's:33:"' . "\0" . PivotData::class . "\0" . 'data";a:1:{s:4:"note";s:3:"old";}}'
        );

        $this->assertInstanceOf(PivotData::class, $pivot);
        $this->assertSame(['user_id' => 1], $pivot->getKeys());
        $this->assertSame(['note' => 'old'], $pivot->getData());
        $this->assertNull($pivot->getTable());
    }
}
