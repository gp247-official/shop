<?php

namespace GP247\Shop\Search;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Single entry point of product search for every surface (storefront, admin list, REST API v2, MCP): picks the
 * driver, falls back when it fails, and narrows a caller's query to the answer. Also the public hook that keeps the
 * index fresh — `ProductSearch::touch($ids)` after writing products outside the model, `forget($ids)` after deleting.
 *
 * Index updates are collected during the request and written once after the response (`defer()`, or when a console
 * command ends), so saving a product never waits for — or fails because of — the index (ADR
 * compat-foundation_product-search-db-index). Public API, kept compatible within a major version.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-storefront-product-search-index, US-CMP-product-search-driver-contract, US-CMP-product-search-index-schema
 * @aidlc-adr compat-foundation_product-search-db-index, compat-foundation_product-search-driver-contract
 */
class ProductSearch
{
    /** Alias of the joined search answer in callers' queries. */
    public const ALIAS = 'gp247_ps';

    /** Seconds an external driver may take before its answer is ignored (config `gp247-config.shop.search_driver_timeout`). */
    public const DEFAULT_TIMEOUT = 2.0;

    /** Seconds between two reports of the same failing driver. */
    private const REPORT_EVERY = 600;

    /** Ids read per window place when the caller filters them (hidden products must not empty the window). */
    private const WINDOW_READ_AHEAD = 5;

    /** Seconds a failing external driver is left alone (circuit breaker). */
    private const DRIVER_DOWN_SECONDS = 60;

    /** One lazy stale slice per this many seconds for the whole site. */
    private const STALE_SLICE_EVERY = 10;

    /** Container key of the ids waiting to be indexed / removed in this request. */
    private const PENDING = 'gp247.product_search.pending';

    /**
     * Search products.
     *
     * @param ProductSearchQuery $query
     * @return ProductSearchResult
     */
    public function search(ProductSearchQuery $query): ProductSearchResult
    {
        if ($query->terms === []) {
            // WHY: `%` and `_` count as characters to find (US-LW-005) — they are not in any word, so nothing matches;
            // a keyword of other punctuation only is ignored like no keyword (US-storefront-product-search-index).
            return preg_match('/[%_]/', $query->keyword) === 1
                ? new ProductSearchResult(ProductSearchResult::MODE_IDS, [], null, 0, 'none')
                : new ProductSearchResult(ProductSearchResult::MODE_ALL, [], null, null, 'none');
        }
        // WHY: a request that wrote products and then searches (an import, a plugin, a form that re-renders its
        // list) must find what it just wrote — write this request's queued updates first.
        if (app()->bound(self::PENDING) && (app(self::PENDING)['index'] !== [] || app(self::PENDING)['remove'] !== [])) {
            self::flush();
        }
        $ready = IndexState::available() && IndexState::state() === IndexState::READY;
        $degraded = false;
        // WHY before asking any driver: stale documents are re-indexed only from here; when an external engine answers,
        // the lazy slice must still run, or renamed brands / categories would stay stale in both indexes.
        if ($ready && in_array($query->context, [ProductSearchQuery::CONTEXT_STOREFRONT, ProductSearchQuery::CONTEXT_ADMIN], true)) {
            $this->scheduleStaleSlice();
        }

        $key = $this->activeDriverKey();
        if ($key !== 'database') {
            $result = $this->askExternal($key, $query);
            if ($result !== null) {
                return $result;
            }
            $degraded = true;
        }
        if ($ready) {
            $result = $this->driver('database')->search($query);

            return $degraded ? $result->asDegraded() : $result;
        }

        return new ProductSearchResult(ProductSearchResult::MODE_LIKE, [], null, null, 'like', true);
    }

    /**
     * Keep only the `$size` best-scored products of a `database` answer, read once into an ordered id list, so counting and
     * paging work on at most `$size` rows instead of re-ranking every match twice. Other answers are returned unchanged.
     *
     * @param ProductSearchResult $result
     * @param int                 $size   Most products kept (>= 1).
     * @param callable|null       $keep   fn(array $ids): array — the ids the caller lists; when more than half of the best `$size`
     *                                    are hidden, WINDOW_READ_AHEAD × `$size` ids are read so hidden products do not take places.
     * @return ProductSearchResult MODE_IDS (best first; equal scores by the shop's own order: `sort`, then newest) for a
     *                             `database` subquery answer.
     *
     * @aidlc-story US-storefront-product-search-index
     */
    public function window(ProductSearchResult $result, int $size, ?callable $keep = null): ProductSearchResult
    {
        if ($result->mode !== ProductSearchResult::MODE_SUBQUERY || $result->subquery === null) {
            return $result;
        }
        $size = max(1, $size);
        $scores = [];
        $top = function (int $limit) use ($result, &$scores): array {
            $rows = $result->subquery->newQuery()->fromSub($result->subquery, 's')
                ->orderByDesc('s.score')->orderBy('s.product_id')->limit($limit)
                ->get(['s.product_id', 's.score']);
            $ids = [];
            foreach ($rows as $row) {
                $ids[] = $id = (string) $row->product_id;
                $scores[$id] = (float) $row->score;
            }

            return $ids;
        };
        $ids = $top($size);
        if ($keep !== null && $ids !== []) {
            $kept = $this->keepListed($ids, $keep);
            // WHY read further only then: checking thousands of ids reads that many product rows; most shops hide few products.
            if (count($ids) === $size && count($kept) * 2 < $size) {
                $kept = $this->keepListed($top($size * self::WINDOW_READ_AHEAD), $keep);
            }
            $ids = array_slice($kept, 0, $size);
        }

        return new ProductSearchResult(ProductSearchResult::MODE_IDS, $this->breakTies($ids, $scores), null, count($ids), $result->driver, $result->degraded);
    }

    /**
     * Order products of equal score the way the storefront orders a list with no sort chosen — admin `sort` ascending, then
     * newest — as the path without a window does (score first, then the main query's own order).
     *
     * WHY a separate primary key lookup: choosing the window by `sort` would join the product table into the ranking query
     * (the cost the window removes); ordering the at most `$size` ids already chosen reads that many rows by key. A tie that
     * straddles the last place is still cut by product id.
     *
     * @param array<int, string>   $ids    Window ids, best first.
     * @param array<string, float> $scores Score of each id.
     * @return array<int, string>
     *
     * @aidlc-story US-storefront-product-search-index
     */
    private function breakTies(array $ids, array $scores): array
    {
        if (count($ids) < 2 || count(array_unique(array_intersect_key($scores, array_flip($ids)))) === count($ids)) {
            return $ids;
        }
        $rows = DB::connection(GP247_DB_CONNECTION)->table(IndexState::table('shop_product'))
            ->whereIn('id', $ids)->get(['id', 'sort', 'created_at'])->keyBy(fn ($row) => (string) $row->id);
        $position = array_flip($ids);
        usort($ids, function (string $a, string $b) use ($scores, $rows, $position): int {
            return ($scores[$b] ?? 0) <=> ($scores[$a] ?? 0)
                ?: (int) ($rows[$a]->sort ?? 0) <=> (int) ($rows[$b]->sort ?? 0)
                ?: (string) ($rows[$b]->created_at ?? '') <=> (string) ($rows[$a]->created_at ?? '')
                ?: $position[$a] <=> $position[$b];
        });

        return $ids;
    }

    /**
     * The ids the caller lists, in the given order.
     *
     * @param array<int, string> $ids
     * @param callable $keep fn(array $ids): array
     * @return array<int, string>
     */
    private function keepListed(array $ids, callable $keep): array
    {
        $listed = array_flip(array_map('strval', $keep($ids)));

        return array_values(array_filter($ids, fn (string $id) => isset($listed[$id])));
    }


    /**
     * Narrow a query to a search answer. MODE_ALL and MODE_LIKE leave the query as it is (the caller applies its own
     * LIKE for MODE_LIKE). With `$rank`, the best matches come first, ahead of any order the caller adds later.
     *
     * @param EloquentBuilder|QueryBuilder $query
     * @param ProductSearchResult          $result
     * @param string                       $idColumn Qualified product id column of the query.
     * @param bool                         $rank     Order by relevance.
     * @return void
     */
    public function constrain($query, ProductSearchResult $result, string $idColumn, bool $rank = false): void
    {
        $base = $query instanceof EloquentBuilder ? $query->getQuery() : $query;
        if ($result->mode === ProductSearchResult::MODE_IDS) {
            if ($result->ids === []) {
                $base->whereRaw('1 = 0');
                return;
            }
            $base->whereIn($idColumn, $result->ids);
            if ($rank) {
                $ids = $result->ids;
                $sql = 'CASE ' . $base->getGrammar()->wrap($idColumn) . ' ' . implode(' ', array_fill(0, count($ids), 'WHEN ? THEN ?')) . ' END';
                $bindings = [];
                foreach ($ids as $i => $id) {
                    array_push($bindings, $id, $i);
                }
                $this->rankFirst($base, ['type' => 'Raw', 'sql' => $sql], $bindings);
            }
            return;
        }
        if ($result->mode !== ProductSearchResult::MODE_SUBQUERY || $result->subquery === null) {
            return;
        }
        if (!$rank && $result->broad && $result->members !== null) {
            // WHY members: no score to group — a page of a broad result is read in ~0.3 s at 200k products instead of
            // seconds; counting this form is slow, so a caller that counts passes $result->exact().
            $base->whereIn($idColumn, $result->members);
            return;
        }
        if (!$rank) {
            $base->whereIn($idColumn, $base->newQuery()->fromSub($result->subquery, self::ALIAS)->select(self::ALIAS . '.product_id'));
            return;
        }
        if ($base->columns === null) {
            $base->select($base->from . '.*');
        }
        $base->joinSub($result->subquery, self::ALIAS, self::ALIAS . '.product_id', '=', $idColumn);
        $this->rankFirst($base, ['column' => self::ALIAS . '.score', 'direction' => 'desc'], []);
    }

    /**
     * Key of the driver that answers searches now: the chosen external one when it is still registered and has received a
     * full sync since it was chosen, else `database`.
     *
     * @return string
     */
    public function activeDriverKey(): string
    {
        $chosen = $this->chosenDriverKey();
        // WHY wait for a full sync: a newly chosen engine holds nothing — it would answer every search with no result,
        // which is not an error, so the fallback would never start (US-CMP-product-search-driver-contract).
        return $chosen !== 'database' && IndexState::driverSynced() === $chosen ? $chosen : 'database';
    }

    /**
     * Key of the driver the root admin chose when it is still registered and its class exists, else `database`. Products
     * are sent to it even before its first full sync.
     *
     * @return string
     */
    public function chosenDriverKey(): string
    {
        $chosen = IndexState::available() ? IndexState::driverKey() : 'database';
        if ($chosen === 'database') {
            return 'database';
        }
        $entry = self::drivers()[$chosen] ?? null;

        return $entry !== null && class_exists($entry['class']) && is_subclass_of($entry['class'], ProductSearchDriver::class) ? $chosen : 'database';
    }

    /**
     * Registered drivers keyed by key (the first registration of a key wins).
     *
     * @return array<string, array{key: string, label: string, class: string}>
     */
    public static function drivers(): array
    {
        $out = ['database' => ['key' => 'database', 'label' => 'admin.shop_config.search.driver_database', 'class' => DatabaseDriver::class]];
        foreach ((array) config('gp247-config.shop.search_drivers', []) as $entry) {
            if (!is_array($entry) || !is_string($entry['key'] ?? null) || !is_string($entry['class'] ?? null) || isset($out[$entry['key']])) {
                continue;
            }
            $out[$entry['key']] = ['key' => $entry['key'], 'label' => (string) ($entry['label'] ?? $entry['key']), 'class' => $entry['class']];
        }

        return $out;
    }

    /**
     * Queue products to be (re-)indexed after this response. Call it after writing products outside the model.
     *
     * @param array<int, string|int> $productIds
     * @return void
     */
    public static function touch(array $productIds): void
    {
        self::queue('index', $productIds);
    }

    /**
     * Queue products to be removed from the index (and from the chosen external driver) after this response.
     *
     * @param array<int, string|int> $productIds
     * @return void
     */
    public static function forget(array $productIds): void
    {
        self::queue('remove', $productIds);
    }

    /**
     * A brand changed (its name is indexed): its products are marked stale and re-indexed lazily. Never throws.
     *
     * @param string $brandId
     * @return void
     */
    public static function brandChanged(string $brandId): void
    {
        try {
            app(SearchIndexer::class)->markBrandStale($brandId);
        } catch (\Throwable $e) {
            self::report('index', $e);
        }
    }

    /**
     * A category changed (its names and its products are indexed): its products are marked stale. Never throws.
     *
     * @param string $categoryId
     * @return void
     */
    public static function categoryChanged(string $categoryId): void
    {
        try {
            app(SearchIndexer::class)->markCategoryStale($categoryId);
        } catch (\Throwable $e) {
            self::report('index', $e);
        }
    }

    /**
     * Write every queued update now. Runs after the response; a failure is reported and the products are marked
     * stale — it never reaches the code that saved the product.
     *
     * @return void
     */
    public static function flush(): void
    {
        $pending = app()->bound(self::PENDING) ? app(self::PENDING) : ['index' => [], 'remove' => [], 'stale' => false];
        app()->forgetInstance(self::PENDING);
        // WHY through index(): it removes only products that are really gone, so a delete rolled back keeps its entries.
        $index = array_values(array_unique(array_merge(array_keys($pending['index']), array_keys($pending['remove']))));
        $remove = [];
        $indexer = app(SearchIndexer::class);
        try {
            $remove = $indexer->index($index);
            $index = array_values(array_diff($index, $remove));
        } catch (\Throwable $e) {
            self::report('index', $e);
            try {
                $indexer->markStale($index);
            } catch (\Throwable $ignored) {
                // The index tables are unreachable; the next rebuild fixes them.
            }
        }
        if (!empty($pending['stale'])) {
            try {
                $stale = $indexer->indexStaleIds(200, 1.0);
                $index = array_values(array_unique(array_merge($index, $stale['indexed'])));
                $remove = array_values(array_unique(array_merge($remove, $stale['removed'])));
            } catch (\Throwable $e) {
                self::report('index', $e);
            }
        }
        (new self())->syncExternal($index, $remove);
    }

    /**
     * Send documents of indexed products / removed ids to the chosen external driver.
     *
     * @param array<int, string> $indexed
     * @param array<int, string> $removed
     * @return void
     */
    public function syncExternal(array $indexed, array $removed): void
    {
        $key = $this->chosenDriverKey();
        if ($key === 'database' || ($indexed === [] && $removed === [])) {
            return;
        }
        if (self::driverDown($key)) {
            // WHY mark the drift: these changes are not sent now and nothing sends them later but a full rebuild.
            IndexState::markDrift();

            return;
        }
        try {
            $driver = $this->driver($key);
            if ($removed !== []) {
                $driver->remove(array_map('strval', $removed));
            }
            foreach (array_chunk($indexed, 200) as $chunk) {
                $docs = SearchDocument::forProducts($chunk);
                if ($docs !== []) {
                    $driver->sync(array_values($docs));
                }
            }
        } catch (\Throwable $e) {
            self::markDriverDown($key);
            IndexState::markDrift();
            self::report($key, $e);
        }
    }

    /**
     * A full rebuild of the whole site starts (first slice): clear the drift mark — every product is sent again — and tell
     * a rebuild-aware driver. Does nothing while the `database` driver is chosen. Never throws.
     *
     * @return void
     */
    public function startExternalRebuild(): void
    {
        $key = $this->chosenDriverKey();
        if ($key === 'database') {
            return;
        }
        try {
            IndexState::clearDrift();
            // WHY close the breaker too: a save during the rebuild would otherwise skip the engine, mark the drift and stop
            // the rest of this rebuild from being sent.
            Cache::forget('gp247_product_search_driver_down:' . $key);
            $driver = $this->driver($key);
            if ($driver instanceof RebuildAwareSearchDriver) {
                $driver->rebuildStarted();
            }
        } catch (\Throwable $e) {
            IndexState::markDrift();
            self::report($key, $e);
        }
    }

    /**
     * Send one slice of a full rebuild to the chosen external driver (batches of 200). The circuit breaker is ignored — a
     * rebuild is an explicit action — but once this rebuild has failed the remaining slices are not sent. Never throws.
     *
     * @param array<int, string> $productIds
     * @param bool               $fullRebuild False for a single-store run: it sends its products even when the index drifted.
     * @return string|null Error message of the driver, null when sent (or nothing to send).
     */
    public function syncExternalSlice(array $productIds, bool $fullRebuild = true): ?string
    {
        $key = $this->chosenDriverKey();
        if ($key === 'database' || $productIds === [] || ($fullRebuild && IndexState::driftAt() !== '')) {
            return null;
        }
        try {
            $driver = $this->driver($key);
            foreach (array_chunk(array_map('strval', $productIds), 200) as $chunk) {
                $docs = SearchDocument::forProducts($chunk);
                if ($docs !== []) {
                    $driver->sync(array_values($docs));
                }
            }
        } catch (\Throwable $e) {
            IndexState::markDrift();
            self::report($key, $e);

            return $e->getMessage();
        }

        return null;
    }

    /**
     * The last slice of a full rebuild was indexed: tell a rebuild-aware driver, then mark the chosen external driver
     * synced when nothing failed since startExternalRebuild(). Never throws.
     *
     * @param string|null $startedWith Driver chosen when the rebuild started (a caller that knows it); another driver now ⇒ not synced.
     * @return bool|null True when synced, false when it failed, null while the `database` driver is chosen.
     */
    public function finishExternalRebuild(?string $startedWith = null): ?bool
    {
        $key = $this->chosenDriverKey();
        if ($key === 'database') {
            return null;
        }
        try {
            // WHY these checks: a driver switched mid-rebuild received only part of the products, and a rebuild started
            // by another tab / command since our last slice would see its documents dropped by rebuildFinished().
            if (($startedWith !== null && $startedWith !== $key) || IndexState::driftAt() !== ''
                || IndexState::rebuilding() || IndexState::state() !== IndexState::READY) {
                return false;
            }
            $driver = $this->driver($key);
            if ($driver instanceof RebuildAwareSearchDriver) {
                $driver->rebuildFinished();
            }
            IndexState::setDriverSynced($key);
            Cache::forget('gp247_product_search_driver_down:' . $key);
        } catch (\Throwable $e) {
            IndexState::markDrift();
            self::report($key, $e);

            return false;
        }

        return true;
    }

    /**
     * Instance of a registered driver.
     *
     * @param string $key
     * @return ProductSearchDriver
     */
    public function driver(string $key): ProductSearchDriver
    {
        $class = self::drivers()[$key]['class'] ?? DatabaseDriver::class;

        return app($class);
    }

    /**
     * Ask the chosen external driver, within its time budget. Null when it failed (reported, rate limited).
     *
     * @param string             $key
     * @param ProductSearchQuery $query
     * @return ProductSearchResult|null
     */
    private function askExternal(string $key, ProductSearchQuery $query): ?ProductSearchResult
    {
        if (self::driverDown($key)) {
            return null;
        }
        $timeout = (float) config('gp247-config.shop.search_driver_timeout', self::DEFAULT_TIMEOUT);
        $started = microtime(true);
        try {
            $result = $this->driver($key)->search($query);
            if (microtime(true) - $started > $timeout) {
                throw new \RuntimeException(sprintf('search driver answered after %.2f s (limit %.2f s)', microtime(true) - $started, $timeout));
            }
            if ($result->mode !== ProductSearchResult::MODE_IDS) {
                throw new \UnexpectedValueException('search driver must answer with ProductSearchResult::ids()');
            }

            return ProductSearchResult::ids(array_slice($result->ids, 0, $query->limit), $result->total, $key);
        } catch (\Throwable $e) {
            self::markDriverDown($key);
            self::report($key, $e);

            return null;
        }
    }

    /**
     * Whether a driver failed recently and is left alone. The time limit can only be checked after a driver answers, so a
     * failure or a slow answer stops calling it for a while instead of making every search wait again.
     *
     * @param string $key
     * @return bool
     */
    private static function driverDown(string $key): bool
    {
        try {
            return Cache::has('gp247_product_search_driver_down:' . $key);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @param string $key
     * @return void
     */
    private static function markDriverDown(string $key): void
    {
        try {
            Cache::put('gp247_product_search_driver_down:' . $key, 1, self::DRIVER_DOWN_SECONDS);
        } catch (\Throwable $e) {
            // No cache: the driver is asked again next time.
        }
    }

    /**
     * Put an order in front of the query's orders, at execution time (after any order the caller adds, and after a
     * `reorder()` such as the API's). Skipped for the count query of a paginator.
     *
     * @param QueryBuilder        $base
     * @param array<string, mixed> $order    Order entry as stored in QueryBuilder::$orders.
     * @param array<int, mixed>   $bindings Order bindings of a raw entry.
     * @return void
     */
    private function rankFirst(QueryBuilder $base, array $order, array $bindings): void
    {
        $base->beforeQuery(function (QueryBuilder $q) use ($order, $bindings) {
            if ($q->aggregate !== null) {
                return;
            }
            $q->orders = array_merge([$order], (array) $q->orders);
            if ($bindings !== []) {
                $q->bindings['order'] = array_merge($bindings, $q->bindings['order'] ?? []);
            }
        });
    }

    /**
     * Index a slice of stale products after this response (lazy catch-up after a brand / category rename).
     *
     * @return void
     */
    private function scheduleStaleSlice(): void
    {
        if (app()->bound(self::PENDING) && !empty(app(self::PENDING)['stale'])) {
            return;
        }
        try {
            if (!app(SearchIndexer::class)->hasStale()) {
                return;
            }
            // One slice at a time for the whole site: concurrent requests would rewrite the same documents.
            if (!Cache::add('gp247_product_search_stale_slice_lock', 1, self::STALE_SLICE_EVERY)) {
                return;
            }
        } catch (\Throwable $e) {
            return;
        }
        self::pending(fn (array $p) => ['stale' => true] + $p);
    }

    /**
     * @param string                 $kind 'index' | 'remove'
     * @param array<int, string|int> $productIds
     * @return void
     */
    private static function queue(string $kind, array $productIds): void
    {
        $ids = array_filter(array_map('strval', $productIds), fn (string $id) => $id !== '');
        if ($ids === []) {
            return;
        }
        self::pending(function (array $p) use ($kind, $ids) {
            foreach ($ids as $id) {
                $p[$kind][$id] = true;
            }

            return $p;
        });
    }

    /**
     * Update the request's pending set and make sure one flush is scheduled.
     *
     * @param callable(array): array $change
     * @return void
     */
    private static function pending(callable $change): void
    {
        $first = !app()->bound(self::PENDING);
        $current = $first ? ['index' => [], 'remove' => [], 'stale' => false] : app(self::PENDING);
        app()->instance(self::PENDING, $change($current));
        if ($first && function_exists('Illuminate\Support\defer')) {
            \Illuminate\Support\defer(fn () => self::flush(), 'gp247-product-search', true);
        }
    }

    /**
     * Report a failure at most once per period per source.
     *
     * @param string     $source Driver key or 'index'.
     * @param \Throwable $e
     * @return void
     */
    private static function report(string $source, \Throwable $e): void
    {
        try {
            if (!Cache::add('gp247_product_search_driver_failed:' . $source, 1, self::REPORT_EVERY)) {
                return;
            }
        } catch (\Throwable $ignored) {
            // No cache: report anyway.
        }
        if (function_exists('gp247_report')) {
            // WHY redacted: a driver's error text may echo a request URL with its key; reports may go to a webhook.
            $message = preg_replace(['/\?[^\s"\']*/', '/\b(key|token|secret|password|apikey|api_key)\s*[=:]\s*[^\s&"\']+/i'], ['?…', '$1=…'], $e->getMessage());
            gp247_report('#GP247-SHOP::product-search [' . $source . '] ' . get_class($e) . ': ' . mb_substr((string) $message, 0, 300));
        }
    }
}
