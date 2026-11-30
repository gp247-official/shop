<?php

namespace GP247\Shop\Search;

use Illuminate\Database\Query\Builder;

/**
 * Answer of a product search. Immutable. One of:
 * - `all`      — the keyword held no term: the caller searches nothing;
 * - `like`     — no index to answer (not built yet): the caller keeps its former LIKE search (escaped);
 * - `ids`      — product ids best first (external drivers);
 * - `subquery` — a query of (product_id, score) rows (the `database` driver; avoids loading thousands of ids).
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-product-search-driver-contract
 * @aidlc-adr compat-foundation_product-search-driver-contract
 */
final class ProductSearchResult
{
    public const MODE_ALL = 'all';
    public const MODE_LIKE = 'like';
    public const MODE_IDS = 'ids';
    public const MODE_SUBQUERY = 'subquery';

    /**
     * @param string             $mode     One of the MODE_* constants.
     * @param array<int, string> $ids      Product ids best first (MODE_IDS).
     * @param Builder|null       $subquery Rows (product_id, score) (MODE_SUBQUERY).
     * @param int|null           $total    Total for reference (null when unknown).
     * @param string             $driver   Key of the driver that answered.
     * @param bool               $degraded Whether the chosen driver could not answer and another one did.
     * @param bool               $broad    Admin: every word is very common — an exact count is slow (count it after showing the page).
     * @param Builder|null       $members  Rows (product_id) without score, for filtering a broad result without ranking it.
     */
    public function __construct(
        public readonly string $mode,
        public readonly array $ids = [],
        public readonly ?Builder $subquery = null,
        public readonly ?int $total = null,
        public readonly string $driver = 'database',
        public readonly bool $degraded = false,
        public readonly bool $broad = false,
        public readonly ?Builder $members = null,
    ) {
    }

    /**
     * Result of an external driver: product ids best first.
     *
     * @param array<int, string> $ids
     * @param int|null           $total
     * @param string             $driver
     * @return self
     */
    public static function ids(array $ids, ?int $total, string $driver): self
    {
        $clean = [];
        foreach ($ids as $id) {
            if (is_scalar($id) && (string) $id !== '' && strlen((string) $id) <= 64) {
                $clean[(string) $id] = true;
            }
        }

        return new self(self::MODE_IDS, array_map('strval', array_keys($clean)), null, $total, $driver);
    }

    /**
     * Same answer, marked as given by a fallback.
     *
     * @return self
     */
    public function asDegraded(): self
    {
        return new self($this->mode, $this->ids, $this->subquery, $this->total, $this->driver, true, $this->broad, $this->members);
    }

    /**
     * Same answer without the broad marker: filtering then uses the scored rows, which a total can be counted on.
     *
     * @return self
     */
    public function exact(): self
    {
        return new self($this->mode, $this->ids, $this->subquery, $this->total, $this->driver, $this->degraded);
    }
}
