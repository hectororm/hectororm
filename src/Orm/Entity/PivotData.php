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

namespace Hector\Orm\Entity;

class PivotData
{
    public const PIVOT_KEY_PREFIX = 'PIVOT_KEY_';
    public const PIVOT_DATA_PREFIX = 'PIVOT_DATA_';

    // Declared with a default: payloads serialized before these properties existed do not initialize them.
    private array $loadedData = [];
    private ?string $table = null;

    public function __construct(
        private array $keys = [],
        private array $data = [],
    ) {
    }

    /**
     * Pivot read from a link: its additional data is exposed without being explicitly supplied.
     *
     * @internal
     */
    public static function loaded(array $keys, array $data): self
    {
        $pivot = new self($keys);
        $pivot->loadedData = $data;

        return $pivot;
    }

    /**
     * Pivot table the link was read from, null when unknown: it tells whether the pivot describes a given link.
     *
     * @internal
     */
    public function getTable(): ?string
    {
        return $this->table;
    }

    /**
     * @internal
     */
    public function setTable(?string $table): void
    {
        $this->table = $table;
    }

    /**
     * Get pivot keys.
     *
     * @return array
     */
    public function getKeys(): array
    {
        return $this->keys;
    }

    /**
     * Get pivot additional data.
     *
     * @return array
     */
    public function getData(): array
    {
        return array_replace($this->loadedData, $this->data);
    }

    /**
     * Only explicitly supplied values may be written to a link.
     *
     * @internal
     */
    public function getExplicitData(): array
    {
        return $this->data;
    }

    /**
     * Set pivot additional data.
     *
     * @param array $data
     * @param bool $replace
     */
    public function setData(array $data, bool $replace = true): void
    {
        if (true === $replace) {
            $this->loadedData = [];
            $this->data = $data;
            return;
        }

        $this->data = array_replace($this->data, $data);
    }

    /**
     * Array extract.
     *
     * @param array $data
     * @param string $prefix
     *
     * @return array
     */
    public static function extractPrefixedData(array $data, string $prefix): array
    {
        $data = array_filter(
            $data,
            fn($key): bool => str_starts_with($key, $prefix),
            ARRAY_FILTER_USE_KEY
        );

        $keys = array_keys($data);
        array_walk($keys, fn(&$key): string => $key = substr($key, strlen($prefix)));

        return array_combine($keys, array_values($data));
    }
}
