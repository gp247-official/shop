<?php

namespace GP247\Shop\Search;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Writes the `database` product search index: index / remove products, mark products stale when a brand or category
 * they show changes, index stale products a slice at a time, and rebuild everything in keyset slices that can stop
 * and resume (the "Search" tab button and `gp247:shop-search-index` share this one code path — NFR-SEC-cli-service-parity).
 *
 * Only reads products and writes the three index tables; never touches business data.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-product-search-index-schema, US-CLI-product-search-index-rebuild, US-SADM-product-search-settings
 * @aidlc-adr compat-foundation_product-search-db-index
 */
class SearchIndexer
{
    /** Rebuild lock (cache key) and how long it lives without being renewed. */
    public const LOCK_KEY = 'gp247_product_search_rebuild_lock';
    public const LOCK_SECONDS = 60;

    /** Cache flag: stale documents are waiting (set by every way of marking stale). */
    public const STALE_FLAG = 'gp247_product_search_has_stale';

    /** Cache: products that could not be indexed, [product id => ['times' => int, 'next' => timestamp of the next try]]. */
    public const FAILED_KEY = 'gp247_product_search_failed';

    /** Seconds before a failed product is tried again; multiplied by the number of failures, one day at most. */
    private const RETRY_AFTER = 600;

    /** Most failed products remembered. */
    private const MAX_FAILED = 500;

    /** Rows per INSERT. */
    private const BATCH = 500;

    /** @var string Owner of the rebuild lock taken by this instance. */
    private string $owner;

    /**
     * Index (or re-index) products: their documents replace whatever the index held for them. Deleted ids are removed.
     *
     * @param array<int, string> $productIds
     * @return array<int, string> Ids removed because the product no longer exists.
     */
    public function index(array $productIds): array
    {
        $productIds = array_values(array_unique(array_filter(array_map('strval', $productIds), fn ($id) => $id !== '')));
        if ($productIds === [] || !IndexState::available()) {
            return [];
        }
        $removed = [];
        foreach (array_chunk($productIds, 200) as $chunk) {
            $docs = SearchDocument::forProducts($chunk);
            $gone = array_values(array_diff($chunk, array_keys($docs)));
            if ($gone !== []) {
                $this->remove($gone);
                array_push($removed, ...$gone);
            }
            if ($docs !== []) {
                $this->write($docs);
            }
        }

        return $removed;
    }

    /**
     * Remove products from the index.
     *
     * @param array<int, string> $productIds
     * @return void
     */
    public function remove(array $productIds): void
    {
        $productIds = array_values(array_unique(array_map('strval', $productIds)));
        if ($productIds === [] || !IndexState::available()) {
            return;
        }
        $db = $this->db();
        foreach (array_chunk($productIds, self::BATCH) as $chunk) {
            $docIds = $db->table($this->t('shop_search_doc'))->whereIn('product_id', $chunk)->pluck('id')->all();
            if ($docIds === []) {
                continue;
            }
            $db->transaction(function () use ($db, $docIds) {
                $db->table($this->t('shop_search_posting'))->whereIn('doc_id', $docIds)->delete();
                $db->table($this->t('shop_search_doc'))->whereIn('id', $docIds)->delete();
            });
        }
    }

    /**
     * Mark products stale (their index may be out of date). Products without a document get one, so they are found
     * by the stale slice later.
     *
     * @param array<int, string> $productIds
     * @return void
     */
    public function markStale(array $productIds): void
    {
        $productIds = array_values(array_unique(array_map('strval', $productIds)));
        if ($productIds === [] || !IndexState::available()) {
            return;
        }
        $db = $this->db();
        foreach (array_chunk($productIds, self::BATCH) as $chunk) {
            $db->table($this->t('shop_search_doc'))->insertOrIgnore(array_map(fn ($id) => ['product_id' => $id, 'stale' => 1], $chunk));
            $db->table($this->t('shop_search_doc'))->whereIn('product_id', $chunk)->update(['stale' => 1]);
        }
        Cache::forever(self::STALE_FLAG, true);
    }

    /**
     * Mark stale every indexed product of a brand (its name is indexed). One UPDATE.
     *
     * @param string $brandId
     * @return void
     */
    public function markBrandStale(string $brandId): void
    {
        if (!IndexState::available()) {
            return;
        }
        $this->db()->table($this->t('shop_search_doc'))
            ->whereIn('product_id', fn ($q) => $q->select('id')->from($this->t('shop_product'))->where('brand_id', $brandId))
            ->update(['stale' => 1]);
        Cache::forever(self::STALE_FLAG, true);
    }

    /**
     * Mark stale every indexed product of a category (its names are indexed). One UPDATE.
     *
     * @param string $categoryId
     * @return void
     */
    public function markCategoryStale(string $categoryId): void
    {
        if (!IndexState::available()) {
            return;
        }
        $this->db()->table($this->t('shop_search_doc'))
            ->whereIn('product_id', fn ($q) => $q->select('product_id')->from($this->t('shop_product_category'))->where('category_id', $categoryId))
            ->update(['stale' => 1]);
        Cache::forever(self::STALE_FLAG, true);
    }

    /**
     * Index stale products, up to a count or a time budget, whichever comes first.
     *
     * @param int   $max     Most products.
     * @param float $seconds Time budget (0 = no time limit).
     * @return int Products indexed.
     */
    public function indexStale(int $max = 200, float $seconds = 1.0): int
    {
        $ids = $this->indexStaleIds($max, $seconds);

        return count($ids['indexed']) + count($ids['removed']);
    }

    /**
     * One product that cannot be indexed does not hold the others back: its batch is indexed one
     * by one and the product waits longer after each failure (failedCount() feeds the alert).
     *
     * Same as indexStale(), returning the ids it indexed and those it removed because the product is gone (the caller
     * sends both to the external search driver).
     *
     * @param int   $max
     * @param float $seconds
     * @return array{indexed: array<int, string>, removed: array<int, string>}
     */
    public function indexStaleIds(int $max = 200, float $seconds = 1.0): array
    {
        if (!IndexState::available()) {
            return ['indexed' => [], 'removed' => []];
        }
        $started = microtime(true);
        $done = 0;
        $indexed = [];
        $removed = [];
        while ($done < $max) {
            $failed = $this->failed();
            $waiting = array_keys(array_filter($failed, static fn (array $f): bool => $f['next'] > time()));
            $ids = array_map('strval', $this->db()->table($this->t('shop_search_doc'))->where('stale', 1)
                ->when($waiting !== [], fn ($q) => $q->whereNotIn('product_id', array_map('strval', $waiting)))
                ->orderBy('id')->limit(min(50, $max - $done))->pluck('product_id')->all());
            if ($ids === []) {
                if ($waiting === []) {
                    Cache::forget(self::STALE_FLAG);
                }
                break;
            }
            [$gone, $broken] = $this->indexEach($ids);
            $this->rememberFailed($failed, $ids, $broken);
            array_push($indexed, ...array_diff($ids, $gone, $broken));
            array_push($removed, ...$gone);
            $done += count($ids);
            if ($seconds > 0 && microtime(true) - $started >= $seconds) {
                break;
            }
        }

        return ['indexed' => $indexed, 'removed' => $removed];
    }

    /**
     * Index a batch; when it fails, each product on its own.
     *
     * @param array<int, string> $ids
     * @return array{0: array<int, string>, 1: array<int, string>} Ids removed (product gone), ids that failed.
     * @throws \Throwable When every product of a batch fails: the trouble is not in the products.
     */
    private function indexEach(array $ids): array
    {
        try {
            return [array_map('strval', $this->index($ids)), []];
        } catch (\Throwable $e) {
            if (count($ids) === 1) {
                $this->reportFailed($ids[0], $e);

                return [[], $ids];
            }
        }
        $gone = $broken = [];
        foreach ($ids as $id) {
            try {
                array_push($gone, ...array_map('strval', $this->index([$id])));
            } catch (\Throwable $single) {
                $broken[$id] = $single;
            }
        }
        if (count($broken) === count($ids)) {
            throw $e;
        }
        foreach ($broken as $id => $single) {
            $this->reportFailed((string) $id, $single);
        }

        return [$gone, array_map('strval', array_keys($broken))];
    }

    /**
     * @param string     $id
     * @param \Throwable $e
     * @return void
     */
    private function reportFailed(string $id, \Throwable $e): void
    {
        gp247_report('Product search: product ' . $id . ' could not be indexed: ' . $e->getMessage());
    }

    /**
     * @return array<string, array{times: int, next: int}>
     */
    private function failed(): array
    {
        return (array) Cache::get(self::FAILED_KEY, []);
    }

    /**
     * @param array<string, array{times: int, next: int}> $failed What was remembered before this batch.
     * @param array<int, string> $tried
     * @param array<int, string> $broken
     * @return void
     */
    private function rememberFailed(array $failed, array $tried, array $broken): void
    {
        $now = array_diff_key($failed, array_flip(array_diff($tried, $broken)));
        foreach ($broken as $id) {
            $times = ($failed[$id]['times'] ?? 0) + 1;
            $now[$id] = ['times' => $times, 'next' => time() + min(86400, self::RETRY_AFTER * $times)];
        }
        if ($now !== $failed) {
            Cache::forever(self::FAILED_KEY, array_slice($now, -self::MAX_FAILED, null, true));
        }
    }

    /**
     * Products that keep an outdated index because they could not be indexed.
     *
     * @return int
     */
    public function failedCount(): int
    {
        $ids = array_map('strval', array_keys($this->failed()));

        // Asked from the table: one saved again since is indexed and no longer counts.
        return $ids === [] || !IndexState::available() ? 0
            : $this->db()->table($this->t('shop_search_doc'))->where('stale', 1)->whereIn('product_id', $ids)->count();
    }

    /**
     * Whether stale documents are waiting.
     *
     * @return bool
     */
    public function hasStale(): bool
    {
        // WHY a cache flag: asked on every search; markStale() sets it, indexStale() clears it once none is left. A cleared
        // cache loses the flag, so the table is asked at most once per period when it is missing.
        if (!IndexState::available()) {
            return false;
        }
        if ((bool) Cache::get(self::STALE_FLAG, false)) {
            return true;
        }
        if (!Cache::add(self::STALE_FLAG . ':checked', 1, 300)) {
            return false;
        }
        $stale = $this->db()->table($this->t('shop_search_doc'))->where('stale', 1)->exists();
        if ($stale) {
            Cache::forever(self::STALE_FLAG, true);
        }

        return $stale;
    }

    /**
     * Start (or resume) a full rebuild: take the lock; a first build switches the state to `building`, a ready index stays
     * `ready` with the rebuilding flag on. The cursor of a rebuild already in progress is kept.
     *
     * @param string|null $owner Lock owner (one per browser tab / CLI run); generated when null.
     * @return bool False when another process holds the lock.
     */
    public function start(?string $owner = null): bool
    {
        $this->owner = $owner ?? bin2hex(random_bytes(8));
        $holder = Cache::get(self::LOCK_KEY);
        if ($holder !== null && $holder !== $this->owner) {
            return false;
        }
        if ($holder === null && !Cache::add(self::LOCK_KEY, $this->owner, self::LOCK_SECONDS)) {
            return false;
        }
        $state = IndexState::state();
        if ($state === IndexState::READY) {
            // A ready index stays ready: searches keep using it while each product is replaced in place.
            if (!IndexState::rebuilding()) {
                IndexState::setCursor('');
                IndexState::setRebuilding(true);
            }
        } elseif ($state !== IndexState::BUILDING) {
            IndexState::setCursor('');
            IndexState::set(IndexState::BUILDING);
        }

        return true;
    }

    /**
     * Release the rebuild lock if this instance holds it.
     *
     * @return void
     */
    public function release(): void
    {
        if (isset($this->owner) && Cache::get(self::LOCK_KEY) === $this->owner) {
            Cache::forget(self::LOCK_KEY);
        }
    }

    /**
     * Index the next slice of a rebuild: products after the cursor, by id, until `$chunk` products or `$seconds` are
     * used. The last slice removes documents of deleted products and marks the index ready.
     *
     * @param int   $chunk   Products per query.
     * @param float $seconds Time budget of the slice (0 = one chunk only).
     * @param string|null $storeId Only this store's products (state and cursor left as they are).
     * @return array{done: int, total: int, finished: bool, cursor: string, ids: array<int, string>} `ids`: products indexed by this slice.
     */
    public function rebuildSlice(int $chunk = 500, float $seconds = 0.0, ?string $storeId = null): array
    {
        $chunk = max(1, $chunk);
        $started = microtime(true);
        $cursor = $storeId === null ? IndexState::cursor() : '';
        $finished = false;
        $sliceIds = [];
        do {
            $ids = $this->db()->table($this->t('shop_product'))
                ->when($storeId !== null, fn ($q) => $q->where('store_id', $storeId))
                ->when($cursor !== '', fn ($q) => $q->where('id', '>', $cursor))
                ->orderBy('id')->limit($chunk)->pluck('id')->map(fn ($id) => (string) $id)->all();
            if ($ids === []) {
                $finished = true;
                break;
            }
            $this->index($ids);
            array_push($sliceIds, ...$ids);
            $cursor = (string) end($ids);
            if ($storeId === null) {
                IndexState::setCursor($cursor);
                $this->renewLock();
            }
        } while ($seconds > 0 && microtime(true) - $started < $seconds);

        if ($finished && $storeId === null) {
            $this->pruneOrphans();
            IndexState::set(IndexState::READY);
            if (IndexState::rebuilding()) {
                IndexState::setRebuilding(false);
            }
            $this->release();
        }

        return ['done' => $this->countDone($cursor, $finished, $storeId), 'total' => $this->countProducts($storeId), 'finished' => $finished, 'cursor' => $cursor, 'ids' => $sliceIds];
    }

    /**
     * Products a rebuild in progress has passed (at or before its cursor); 0 when none is in progress.
     *
     * @return int
     */
    public function builtCount(): int
    {
        $cursor = IndexState::cursor();

        return $cursor === '' ? 0 : $this->countDone($cursor, false, null);
    }

    /**
     * Figures for the "Search" tab and `--status`.
     *
     * @return array{available: bool, state: string, rebuilding: bool, products: int, indexed: int, stale: int, built_at: string, cursor: string, size_mb: float|null}
     */
    public function status(): array
    {
        $available = IndexState::available();
        $products = $this->countProducts(null);
        if (!$available) {
            return ['available' => false, 'state' => IndexState::EMPTY, 'rebuilding' => false, 'products' => $products, 'indexed' => 0, 'stale' => 0, 'built_at' => '', 'cursor' => '', 'size_mb' => null];
        }
        $docs = $this->db()->table($this->t('shop_search_doc'));

        return [
            'available' => true,
            'state' => IndexState::state(),
            'rebuilding' => IndexState::rebuilding(),
            'products' => $products,
            'indexed' => (clone $docs)->where('stale', 0)->count(),
            'stale' => (clone $docs)->where('stale', 1)->count(),
            'built_at' => IndexState::builtAt(),
            'cursor' => IndexState::cursor(),
            'size_mb' => $this->sizeMb(),
        ];
    }

    /**
     * Write documents: new terms into the dictionary, then per document its postings replaced in one transaction.
     *
     * @param array<string, SearchDocument> $docs
     * @return void
     */
    protected function write(array $docs): void
    {
        $db = $this->db();
        $postings = [];
        $allTerms = [];
        foreach ($docs as $id => $doc) {
            $postings[$id] = $doc->postings();
            foreach ($postings[$id] as $terms) {
                foreach ($terms as $term => $w) {
                    $allTerms[(string) $term] = true;
                }
            }
        }
        $termIds = $this->termIds(array_map('strval', array_keys($allTerms)));

        $db->table($this->t('shop_search_doc'))->insertOrIgnore(array_map(fn ($id) => ['product_id' => (string) $id, 'stale' => 0], array_keys($docs)));
        $docIds = $db->table($this->t('shop_search_doc'))->whereIn('product_id', array_map('strval', array_keys($docs)))->pluck('id', 'product_id')->all();

        $db->transaction(function () use ($db, $postings, $termIds, $docIds) {
            $db->table($this->t('shop_search_posting'))->whereIn('doc_id', array_values($docIds))->delete();
            $rows = [];
            foreach ($postings as $productId => $langs) {
                $docId = $docIds[$productId] ?? null;
                if ($docId === null) {
                    continue;
                }
                foreach ($langs as $lang => $terms) {
                    foreach ($terms as $term => $weight) {
                        if (isset($termIds[(string) $term])) {
                            $rows[] = ['term_id' => $termIds[(string) $term], 'doc_id' => $docId, 'lang' => (string) $lang, 'weight' => $weight];
                        }
                    }
                }
                if (count($rows) >= self::BATCH) {
                    $db->table($this->t('shop_search_posting'))->insert($rows);
                    $rows = [];
                }
            }
            if ($rows !== []) {
                $db->table($this->t('shop_search_posting'))->insert($rows);
            }
            $db->table($this->t('shop_search_doc'))->whereIn('id', array_values($docIds))
                ->update(['stale' => 0, 'indexed_at' => date('Y-m-d H:i:s')]);
        });
    }

    /**
     * Ids of terms, adding the missing ones to the dictionary.
     *
     * @param array<int, string> $terms
     * @return array<string, int>
     */
    private function termIds(array $terms): array
    {
        $ids = [];
        $db = $this->db();
        foreach (array_chunk($terms, self::BATCH) as $chunk) {
            $db->table($this->t('shop_search_term'))->insertOrIgnore(array_map(fn ($t) => ['term' => $t], $chunk));
            foreach ($db->table($this->t('shop_search_term'))->whereIn('term', $chunk)->get(['id', 'term']) as $row) {
                $ids[(string) $row->term] = (int) $row->id;
            }
        }

        return $ids;
    }

    /**
     * Remove documents whose product no longer exists (deleted by code that bypassed the model).
     *
     * @return void
     */
    private function pruneOrphans(): void
    {
        $db = $this->db();
        do {
            $orphans = $db->table($this->t('shop_search_doc') . ' as d')
                ->leftJoin($this->t('shop_product') . ' as p', 'p.id', '=', 'd.product_id')
                ->whereNull('p.id')->limit(self::BATCH)->pluck('d.product_id')->all();
            if ($orphans !== []) {
                $this->remove($orphans);
            }
        } while (count($orphans) === self::BATCH);
    }

    /**
     * @return void
     */
    private function renewLock(): void
    {
        if (isset($this->owner)) {
            Cache::put(self::LOCK_KEY, $this->owner, self::LOCK_SECONDS);
        }
    }

    /**
     * @param string      $cursor
     * @param bool        $finished
     * @param string|null $storeId
     * @return int Products at or before the cursor.
     */
    private function countDone(string $cursor, bool $finished, ?string $storeId): int
    {
        if ($finished) {
            return $this->countProducts($storeId);
        }

        return $this->db()->table($this->t('shop_product'))->when($storeId !== null, fn ($q) => $q->where('store_id', $storeId))
            ->where('id', '<=', $cursor)->count();
    }

    /**
     * @param string|null $storeId
     * @return int
     */
    private function countProducts(?string $storeId): int
    {
        return $this->db()->table($this->t('shop_product'))->when($storeId !== null, fn ($q) => $q->where('store_id', $storeId))->count();
    }

    /**
     * Size of the three index tables in MB (MySQL / MariaDB estimate; null elsewhere).
     *
     * @return float|null
     */
    private function sizeMb(): ?float
    {
        $db = $this->db();
        if (!in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            return null;
        }
        try {
            $bytes = $db->selectOne(
                'SELECT SUM(DATA_LENGTH + INDEX_LENGTH) AS b FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (?, ?, ?)',
                [$db->getDatabaseName(), $this->t('shop_search_term'), $this->t('shop_search_doc'), $this->t('shop_search_posting')]
            );

            return round(((int) ($bytes->b ?? 0)) / 1048576, 1);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * @return \Illuminate\Database\Connection
     */
    private function db()
    {
        return DB::connection(GP247_DB_CONNECTION);
    }

    /**
     * @param string $name
     * @return string
     */
    private function t(string $name): string
    {
        return GP247_DB_PREFIX . $name;
    }
}
