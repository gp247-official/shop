<?php

namespace GP247\Shop\Tests\Feature\Compat;

use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Search\IndexState;
use GP247\Shop\Search\ProductSearch;
use GP247\Shop\Search\ProductSearchDriver;
use GP247\Shop\Search\ProductSearchQuery;
use GP247\Shop\Search\ProductSearchResult;
use GP247\Shop\Search\SearchDocument;
use GP247\Shop\Tests\Feature\Compat\Support\FakeRebuildAwareSearchDriver;
use GP247\Shop\Tests\Feature\Compat\Support\FakeSearchDriver;
use GP247\Shop\Tests\Feature\Compat\Support\ProductSearchFixtures;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

/**
 * A plugin plugs an external search engine in through `gp247-config.shop.search_drivers`; the core still filters
 * every id it returns, falls back to its own index when the engine fails, and only ever sends public product fields.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-product-search-driver-contract
 * @aidlc-adr compat-foundation_product-search-driver-contract
 */
class ProductSearchDriverContractTest extends TestCase
{
    use DatabaseTransactions;
    use ProductSearchFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        FakeSearchDriver::reset();
        FakeRebuildAwareSearchDriver::reset();
        Cache::forget('gp247_product_search_driver_down:fake');
        Cache::forget('gp247_product_search_driver_down:fake-aware');
        config(['gp247-config.shop.search_drivers' => array_merge(
            (array) config('gp247-config.shop.search_drivers', []),
            [['key' => 'fake', 'label' => 'Fake engine', 'class' => FakeSearchDriver::class],
             ['key' => 'fake-aware', 'label' => 'Fake rebuild-aware engine', 'class' => FakeRebuildAwareSearchDriver::class]],
        )]);
    }

    /**
     * Choose the fake engine and mark it fully synced, so that it answers searches.
     *
     * @return void
     */
    private function useFakeDriver(): void
    {
        IndexState::setDriver('fake');
        IndexState::setDriverSynced('fake');
    }

    /**
     * @param string $keyword
     * @return array<int, string>
     */
    private function storefront(string $keyword): array
    {
        app()->setLocale('en');

        return (new ShopProduct)->setLimit(50)->setPaginate()->setKeyword($keyword)->getData()->getCollection()
            ->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    public function test_the_database_driver_is_registered_by_default(): void
    {
        $keys = array_column((array) config('gp247-config.shop.search_drivers'), 'key');
        $this->assertContains('database', $keys);
        $this->assertSame('database', app(ProductSearch::class)->activeDriverKey());
    }

    public function test_the_chosen_driver_answers_and_its_order_is_kept(): void
    {
        $code = $this->searchCode();
        $a = $this->makeSearchProduct(['en' => "Alpha {$code}"]);
        $b = $this->makeSearchProduct(['en' => "Beta {$code}"]);
        $this->searchIndexReady();
        $this->useFakeDriver();
        FakeSearchDriver::$answer = [(string) $b->id, (string) $a->id];

        $this->assertSame([(string) $b->id, (string) $a->id], $this->storefront("anything {$code}"));
        $this->assertSame('en', FakeSearchDriver::$lastQuery?->lang);
    }

    public function test_ids_outside_the_shoppers_scope_are_dropped(): void
    {
        $code = $this->searchCode();
        $visible = $this->makeSearchProduct(['en' => "Shown {$code}"]);
        $disabled = $this->makeSearchProduct(['en' => "Off {$code}"], ['status' => 0]);
        $this->searchIndexReady();
        $this->useFakeDriver();
        FakeSearchDriver::$answer = ['PRD-DOES-NOT-EXIST', (string) $disabled->id, (string) $visible->id];

        $this->assertSame([(string) $visible->id], $this->storefront("anything {$code}"));
    }

    public function test_a_failing_driver_falls_back_to_the_database_index_and_reports_once(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['en' => "Fallback {$code}"]);
        $this->searchIndexReady();
        $this->useFakeDriver();
        FakeSearchDriver::$throw = true;
        Cache::forget('gp247_product_search_driver_failed:fake');

        $this->assertSame([(string) $product->id], $this->storefront("fallback {$code}"));
        $this->assertTrue(Cache::has('gp247_product_search_driver_failed:fake'));
        $result = app(ProductSearch::class)->search(ProductSearchQuery::make("fallback {$code}", 'en', null, ProductSearchQuery::CONTEXT_STOREFRONT));
        $this->assertTrue($result->degraded);
        $this->assertSame('database', $result->driver);
    }

    public function test_a_slow_driver_is_treated_as_failed(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['en' => "Slow {$code}"]);
        $this->searchIndexReady();
        $this->useFakeDriver();
        config(['gp247-config.shop.search_driver_timeout' => 0.01]);
        FakeSearchDriver::$sleepMs = 50;
        FakeSearchDriver::$answer = [];

        $this->assertSame([(string) $product->id], $this->storefront("slow {$code}"));
    }

    public function test_a_driver_that_is_gone_means_the_database_driver(): void
    {
        IndexState::setDriver('removed-plugin');

        $this->assertSame('database', app(ProductSearch::class)->activeDriverKey());
        $this->assertSame('removed-plugin', IndexState::driverKey());
    }

    public function test_saving_and_deleting_sync_public_documents_to_the_chosen_driver(): void
    {
        $code = $this->searchCode();
        IndexState::set(IndexState::READY);
        IndexState::setDriver('fake');
        $product = $this->makeSearchProduct(['en' => ['name' => "Synced {$code}", 'keyword' => 'kw', 'description' => 'short']], ['cost' => 77]);
        ProductSearch::flush();

        $doc = collect(FakeSearchDriver::$synced)->first(fn (SearchDocument $d) => $d->id === (string) $product->id);
        $this->assertNotNull($doc);
        $array = $doc->toArray();
        foreach (['id', 'store_id', 'status', 'sku', 'alias', 'texts', 'brand', 'categories', 'price', 'price_promotion', 'sellable'] as $key) {
            $this->assertArrayHasKey($key, $array);
        }
        $this->assertSame("Synced {$code}", $array['texts']['en']['name']);
        $this->assertSame([], array_diff(array_keys($array), ['id', 'store_id', 'status', 'sku', 'alias', 'texts', 'brand', 'categories', 'price', 'price_promotion', 'sellable']));
        $this->assertStringNotContainsString('"cost"', (string) json_encode($array));

        $product->delete();
        ProductSearch::flush();
        $this->assertContains((string) $product->id, FakeSearchDriver::$removed);
    }

    public function test_a_failing_sync_never_fails_the_save(): void
    {
        IndexState::set(IndexState::READY);
        IndexState::setDriver('fake');
        FakeSearchDriver::$throw = true;

        $product = $this->makeSearchProduct(['en' => 'Still saved']);
        ProductSearch::flush();

        $this->assertTrue(ShopProduct::whereKey($product->id)->exists());
    }

    public function test_an_empty_registry_behaves_like_the_database_driver(): void
    {
        config(['gp247-config.shop.search_drivers' => []]);
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['en' => "Lonely {$code}"]);
        $this->searchIndexReady();

        $this->assertSame([(string) $product->id], $this->storefront("lonely {$code}"));
    }

    public function test_a_chosen_external_driver_is_not_asked_before_its_first_full_sync_and_the_database_index_answers(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['en' => "Unsynced {$code}"]);
        $this->searchIndexReady();
        IndexState::setDriver('fake');
        FakeSearchDriver::$answer = ['PRD-FROM-AN-EMPTY-ENGINE'];

        $this->assertSame([(string) $product->id], $this->storefront("unsynced {$code}"));
        $this->assertSame(0, FakeSearchDriver::$calls);
        $result = app(ProductSearch::class)->search(ProductSearchQuery::make("unsynced {$code}", 'en', null, ProductSearchQuery::CONTEXT_STOREFRONT));
        $this->assertSame('database', $result->driver);
        $this->assertFalse($result->degraded);

        IndexState::setDriverSynced('fake');
        IndexState::setDriver('fake-aware');
        $this->assertSame('', IndexState::driverSynced(), 'choosing another engine asks for a new full sync');
    }

    public function test_a_failed_sync_to_the_external_driver_records_the_drift_and_the_next_full_rebuild_clears_it(): void
    {
        IndexState::set(IndexState::READY);
        $this->useFakeDriver();
        FakeSearchDriver::$throw = true;
        $product = $this->makeSearchProduct(['en' => 'Drifted']);
        ProductSearch::flush();
        $this->assertNotSame('', IndexState::driftAt());

        FakeSearchDriver::$throw = false;
        $this->assertSame(0, Artisan::call('gp247:shop-search-index'));

        $this->assertSame('', IndexState::driftAt());
        $this->assertSame('fake', IndexState::driverSynced());
        $this->assertContains((string) $product->id, array_map(fn (SearchDocument $d) => $d->id, FakeSearchDriver::$synced));
    }

    public function test_products_re_indexed_lazily_are_sent_to_the_external_driver(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['en' => "Lazy {$code}"]);
        $this->searchIndexReady();
        $this->useFakeDriver();
        FakeSearchDriver::$answer = [(string) $product->id];
        app(\GP247\Shop\Search\SearchIndexer::class)->markStale([(string) $product->id]);
        Cache::forget('gp247_product_search_stale_slice_lock');

        $this->storefront("lazy {$code}");
        ProductSearch::flush();

        $this->assertContains((string) $product->id, array_map(fn (SearchDocument $d) => $d->id, FakeSearchDriver::$synced));
    }

    public function test_a_rebuild_aware_driver_is_told_when_a_full_rebuild_starts_and_finishes(): void
    {
        $this->atLeastProducts(1);
        IndexState::setDriver('fake-aware');

        $this->assertSame(0, Artisan::call('gp247:shop-search-index', ['--chunk' => 50]));

        $this->assertSame('started', FakeRebuildAwareSearchDriver::$events[0] ?? null);
        $this->assertSame('finished', end(FakeRebuildAwareSearchDriver::$events));
        $this->assertContains('sync', FakeRebuildAwareSearchDriver::$events);
        $this->assertSame('fake-aware', IndexState::driverSynced());
    }

    public function test_a_driver_switched_during_a_rebuild_is_not_marked_synced(): void
    {
        $this->searchIndexReady();
        IndexState::setDriver('fake-aware');
        $search = app(ProductSearch::class);
        $search->startExternalRebuild();
        IndexState::setDriver('fake');

        $this->assertFalse($search->finishExternalRebuild('fake-aware'));
        $this->assertSame('', IndexState::driverSynced());
        $this->assertNotContains('finished', FakeRebuildAwareSearchDriver::$events);
    }

    public function test_a_failing_rebuild_finish_leaves_the_driver_unsynced_and_records_the_drift(): void
    {
        IndexState::setDriver('fake-aware');
        FakeRebuildAwareSearchDriver::$throwFinished = true;

        $this->assertNotSame(0, Artisan::call('gp247:shop-search-index'));

        $this->assertSame('', IndexState::driverSynced());
        $this->assertNotSame('', IndexState::driftAt());
    }

    public function test_changes_skipped_while_a_failing_engine_is_left_alone_record_the_drift(): void
    {
        IndexState::set(IndexState::READY);
        $this->useFakeDriver();
        Cache::put('gp247_product_search_driver_down:fake', 1, 60);

        $this->makeSearchProduct(['en' => 'Skipped']);
        ProductSearch::flush();

        $this->assertSame([], FakeSearchDriver::$synced);
        $this->assertNotSame('', IndexState::driftAt());
    }
}
