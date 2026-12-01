<?php

namespace GP247\Shop\Tests\Feature\Compat;

use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Search\IndexState;
use GP247\Shop\Search\SearchIndexer;
use GP247\Shop\Tests\Feature\Compat\Support\FakeSearchDriver;
use GP247\Shop\Tests\Feature\Compat\Support\ProductSearchFixtures;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * `php artisan gp247:shop-search-index` rebuilds the product search index in batches, resumes after an interruption,
 * and prints its status — through the same service as the rebuild button of the "Search" tab.
 *
 * @aidlc-unit system-cli
 * @aidlc-story US-CLI-product-search-index-rebuild
 */
class ShopSearchIndexCommandTest extends TestCase
{
    use DatabaseTransactions;
    use ProductSearchFixtures;

    /**
     * @return int Number of index documents.
     */
    private function docs(): int
    {
        return DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'shop_search_doc')->count();
    }

    public function test_a_rebuild_indexes_every_product_and_marks_the_index_ready(): void
    {
        $this->searchIndexEmpty();

        $this->assertSame(0, Artisan::call('gp247:shop-search-index', ['--chunk' => 20]));

        $this->assertSame(IndexState::READY, IndexState::state());
        $this->assertSame(ShopProduct::count(), $this->docs());
        $this->assertNotSame('', (string) IndexState::builtAt());
        $this->assertStringContainsString((string) ShopProduct::count(), Artisan::output());
    }

    public function test_running_it_again_gives_the_same_index(): void
    {
        Artisan::call('gp247:shop-search-index');
        $postings = DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'shop_search_posting')->count();

        $this->assertSame(0, Artisan::call('gp247:shop-search-index'));
        $this->assertSame($postings, DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'shop_search_posting')->count());
    }

    public function test_an_interrupted_rebuild_resumes_from_its_cursor(): void
    {
        $this->atLeastProducts(6);
        // WHY from an empty index: rebuilding an index that is already ready keeps it ready (searches keep using it), so
        // the "building" state this test follows only exists for a first build.
        $this->searchIndexEmpty();
        $indexer = app(SearchIndexer::class);
        $indexer->start();
        $first = $indexer->rebuildSlice(5, 0.0);
        $this->assertFalse($first['finished']);
        $this->assertSame(IndexState::BUILDING, IndexState::state());
        $this->assertNotSame('', IndexState::cursor());
        // The interrupted process is gone: its lock is released (or has expired).
        $indexer->release();

        $this->assertSame(0, Artisan::call('gp247:shop-search-index'));
        $this->assertSame(IndexState::READY, IndexState::state());
        $this->assertSame(ShopProduct::count(), $this->docs());
    }

    public function test_status_only_prints_the_state(): void
    {
        $this->searchIndexEmpty();

        $this->assertSame(0, Artisan::call('gp247:shop-search-index', ['--status' => true, '--json' => true]));
        $json = json_decode(Artisan::output(), true);

        $this->assertSame(IndexState::EMPTY, $json['data']['state'] ?? null);
        $this->assertSame(IndexState::EMPTY, IndexState::state());
    }

    public function test_a_store_option_reindexes_only_that_store_without_changing_the_state(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['en' => "Storeonly{$code}"]);
        $this->searchIndexEmpty();

        $this->assertSame(0, Artisan::call('gp247:shop-search-index', ['--store' => (string) $product->store_id]));

        $this->assertSame(IndexState::EMPTY, IndexState::state());
        $this->assertSame(1, DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'shop_search_doc')->where('product_id', $product->id)->count());
    }

    public function test_a_second_rebuild_cannot_start_while_one_holds_the_lock(): void
    {
        $indexer = app(SearchIndexer::class);
        $this->assertTrue($indexer->start());
        $this->assertFalse(app(SearchIndexer::class)->start(owner: 'someone-else'));
        $indexer->release();
    }

    public function test_rebuilding_a_ready_index_keeps_it_ready_and_searchable(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['en' => "Rebuilt {$code}"]);
        $this->searchIndexReady();

        $indexer = app(SearchIndexer::class);
        $this->assertTrue($indexer->start());
        $first = $indexer->rebuildSlice(5, 0.0);
        $this->assertFalse($first['finished']);
        $this->assertSame(IndexState::READY, IndexState::state());
        $this->assertTrue(IndexState::rebuilding());
        app()->setLocale('en');
        $ids = (new ShopProduct)->setLimit(10)->setPaginate()->setKeyword("rebuilt {$code}")->getData()->getCollection()->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->assertSame([(string) $product->id], $ids);
        $indexer->release();

        $this->assertSame(0, Artisan::call('gp247:shop-search-index'));
        $this->assertSame(IndexState::READY, IndexState::state());
        $this->assertFalse(IndexState::rebuilding());
    }

    public function test_a_full_rebuild_marks_the_external_driver_synced_and_clears_the_drift_but_a_single_store_rebuild_does_not(): void
    {
        FakeSearchDriver::reset();
        \Illuminate\Support\Facades\Cache::forget('gp247_product_search_driver_down:fake');
        config(['gp247-config.shop.search_drivers' => array_merge(
            (array) config('gp247-config.shop.search_drivers', []),
            [['key' => 'fake', 'label' => 'Fake engine', 'class' => FakeSearchDriver::class]],
        )]);
        $this->searchIndexReady();
        IndexState::setDriver('fake');
        IndexState::markDrift();
        $store = (string) (defined('GP247_STORE_ID_ROOT') ? GP247_STORE_ID_ROOT : '1');

        $this->assertSame(0, Artisan::call('gp247:shop-search-index', ['--store' => $store]));
        $this->assertSame('', IndexState::driverSynced());
        $this->assertNotSame('', IndexState::driftAt());

        $this->assertSame(0, Artisan::call('gp247:shop-search-index', ['--json' => true]));
        $this->assertSame('fake', IndexState::driverSynced());
        $this->assertSame('', IndexState::driftAt());
        $this->assertTrue((bool) (json_decode(Artisan::output(), true)['data']['external_driver']['synced'] ?? false));
    }
}
