<?php

namespace GP247\Shop\Commands;

use GP247\Core\Console\GP247Command;
use GP247\Shop\Search\IndexState;
use GP247\Shop\Search\ProductSearch;
use GP247\Shop\Search\SearchIndexer;

/**
 * Rebuild the product search index in batches — the same service as the rebuild button of Configuration › Search
 * (NFR-SEC-cli-service-parity), with the same lock. Resumes a rebuild left half-way; re-running gives the same index.
 * Only reads products and writes the index tables.
 *
 * @aidlc-unit system-cli
 * @aidlc-story US-CLI-product-search-index-rebuild
 * @aidlc-adr compat-foundation_product-search-db-index
 */
class ShopSearchIndex extends GP247Command
{
    /** Most slices of one run (a guard against a cursor that never moves). */
    private const MAX_SLICES = 100000;

    /** @var string */
    protected $signature = 'gp247:shop-search-index
        {--status : Only print the state of the index}
        {--store= : Re-index only the products of this store (the index state is not changed)}
        {--chunk=500 : Products per batch}
        {--json}';

    /** @var string */
    protected $description = 'Rebuild the product search index (resumable, safe to run again)';

    /**
     * @return int
     */
    protected function handleGp247(): int
    {
        if (!IndexState::available()) {
            return $this->respondFailure('not_ready', 'The product search tables are missing: run php artisan gp247:update first.');
        }
        $indexer = app(SearchIndexer::class);
        if ((bool) $this->option('status')) {
            $status = $indexer->status();
            if (!$this->isJson()) {
                $this->line(sprintf('  state: %s · indexed %d / %d products · stale %d · built %s', $status['state'], $status['indexed'], $status['products'], $status['stale'], $status['built_at'] ?: '-'));
            }

            return $this->respondSuccess($status);
        }

        $chunk = max(1, min(5000, (int) $this->option('chunk')));
        $store = trim((string) $this->option('store'));
        $started = microtime(true);
        if ($store === '' && !$indexer->start()) {
            return $this->respondFailure('locked', 'Another rebuild is running (Configuration › Search or another command). Try again in a minute.');
        }

        $progress = ['done' => 0, 'total' => 0, 'finished' => false, 'cursor' => ''];
        try {
            for ($i = 0; $i < self::MAX_SLICES && !$progress['finished']; $i++) {
                $progress = $store === ''
                    ? $indexer->rebuildSlice($chunk)
                    : $this->storeSlice($indexer, $store, $chunk, $progress['cursor']);
                if (!$this->isJson()) {
                    $this->line(sprintf('  %d / %d', $progress['done'], $progress['total']));
                }
            }
        } finally {
            $indexer->release();
        }

        $synced = $this->syncExternal($store);
        $result = [
            'state' => IndexState::state(), 'products' => $progress['total'], 'store' => $store !== '' ? $store : null,
            'seconds' => round(microtime(true) - $started, 1), 'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
            'external_driver' => $synced,
        ];
        if (!$this->isJson()) {
            $this->info(sprintf('Done: %d products in %.1f s, peak memory %.1f MB.', $result['products'], $result['seconds'], $result['peak_memory_mb']));
        }
        if ($synced !== null && $synced['error'] !== null) {
            return $this->respondFailure('driver_failed', 'The database index is ready; the search driver "' . $synced['key'] . '" failed: ' . $synced['error'], $result);
        }

        return $this->respondSuccess($result);
    }

    /**
     * One batch of a single store's products after a cursor (state and cursor of the full rebuild untouched).
     *
     * @param SearchIndexer $indexer
     * @param string        $store
     * @param int           $chunk
     * @param string        $cursor
     * @return array{done: int, total: int, finished: bool, cursor: string}
     */
    private function storeSlice(SearchIndexer $indexer, string $store, int $chunk, string $cursor): array
    {
        $ids = \Illuminate\Support\Facades\DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'shop_product')
            ->where('store_id', $store)->when($cursor !== '', fn ($q) => $q->where('id', '>', $cursor))
            ->orderBy('id')->limit($chunk)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $total = \Illuminate\Support\Facades\DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'shop_product')->where('store_id', $store)->count();
        if ($ids === []) {
            return ['done' => $total, 'total' => $total, 'finished' => true, 'cursor' => $cursor];
        }
        $indexer->index($ids);
        $last = (string) end($ids);

        return ['done' => \Illuminate\Support\Facades\DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'shop_product')
            ->where('store_id', $store)->where('id', '<=', $last)->count(), 'total' => $total, 'finished' => false, 'cursor' => $last];
    }

    /**
     * Send every product to the chosen external driver, in batches.
     *
     * @param string $store '' for every store.
     * @return array{key: string, error: string|null}|null Null when the `database` driver is used.
     */
    private function syncExternal(string $store): ?array
    {
        $search = app(ProductSearch::class);
        $key = $search->activeDriverKey();
        if ($key === 'database') {
            return null;
        }
        try {
            $driver = $search->driver($key);
            \Illuminate\Support\Facades\DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'shop_product')
                ->when($store !== '', fn ($q) => $q->where('store_id', $store))
                ->orderBy('id')->select('id')->chunk(200, function ($rows) use ($driver) {
                    $docs = \GP247\Shop\Search\SearchDocument::forProducts($rows->pluck('id')->map(fn ($id) => (string) $id)->all());
                    if ($docs !== []) {
                        $driver->sync(array_values($docs));
                    }
                });
        } catch (\Throwable $e) {
            return ['key' => $key, 'error' => $e->getMessage()];
        }

        return ['key' => $key, 'error' => null];
    }
}
