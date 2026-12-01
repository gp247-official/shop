<?php

namespace GP247\Shop\Tests\Feature\Compat;

use GP247\Shop\Models\ShopBrand;
use GP247\Shop\Models\ShopCategory;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Search\IndexState;
use GP247\Shop\Search\ProductSearch;
use GP247\Shop\Search\SearchIndexer;
use GP247\Shop\Tests\Feature\Compat\Support\ApiFixtures;
use GP247\Shop\Tests\Feature\Compat\Support\FakeSearchDriver;
use GP247\Shop\Tests\Feature\Compat\Support\ProductSearchFixtures;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The product search stays correct and cheap under the conditions a live shop meets: sync clients paging by update
 * time, many hidden products, one-letter keywords, a failing external engine, stale documents, rolled back deletes,
 * plugins that sort or filter on description columns.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-product-search-index-schema, US-CMP-product-search-driver-contract, US-storefront-product-search-index, US-CMP-api-v2-query-parameters
 */
class ProductSearchHardeningTest extends TestCase
{
    use DatabaseTransactions;
    use ApiFixtures;
    use ProductSearchFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        FakeSearchDriver::reset();
    }

    /**
     * @param string $keyword
     * @param array<int, mixed>|null $sort
     * @return array<int, string>
     */
    private function storefront(string $keyword, ?array $sort = null): array
    {
        app()->setLocale('en');
        $builder = (new ShopProduct)->setLimit(50)->setPaginate()->setKeyword($keyword);
        if ($sort !== null) {
            $builder->setSort($sort);
        }

        return $builder->getData()->getCollection()->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    private function stale(string $productId): int
    {
        return (int) DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'shop_search_doc')->where('product_id', $productId)->value('stale');
    }

    public function test_a_sync_client_paging_by_update_time_gets_rows_in_update_order_even_with_a_keyword(): void
    {
        $this->pinAdminStoreContext(null, null);
        $token = $this->tokenFor($this->makeAdmin(['admin_product.index']), ['admin']);
        $code = $this->searchCode();
        $older = $this->makeSearchProduct(['en' => ['name' => "Other {$code}", 'description' => 'a mug']]);
        $newer = $this->makeSearchProduct(['en' => "Mug {$code}"]);
        DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'shop_product')->where('id', $older->id)->update(['updated_at' => '2026-01-01 00:00:00']);
        DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'shop_product')->where('id', $newer->id)->update(['updated_at' => '2026-01-02 00:00:00']);
        $this->searchIndexReady();

        $data = $this->getWithToken('/api/v2/core/product/list?updated_since=2025-12-31T00:00:00&q=' . urlencode("mug {$code}"), $token)->assertOk()->json('data');

        $this->assertSame([(string) $older->id, (string) $newer->id], collect($data)->pluck('id')->map(fn ($id) => (string) $id)->all());
    }

    public function test_hidden_products_do_not_take_the_places_of_the_relevance_window(): void
    {
        config(['gp247-config.shop.search_relevance_window' => 1]);
        $code = $this->searchCode();
        $this->makeSearchProduct(['en' => "Mug {$code}"], ['status' => 0]);
        $this->makeSearchProduct(['en' => "Mug {$code}"], ['approve' => 0]);
        $shown = $this->makeSearchProduct(['en' => ['name' => "Plain {$code}", 'description' => 'a mug']]);
        $this->searchIndexReady();

        $this->assertSame([(string) $shown->id], $this->storefront("mug {$code}"));
    }

    public function test_a_one_letter_keyword_matches_that_word_only(): void
    {
        $code = $this->searchCode();
        $apple = $this->makeSearchProduct(['en' => "Apple {$code}"]);
        $vitaminA = $this->makeSearchProduct(['en' => "Vitamin a {$code}"]);
        $this->searchIndexReady();

        $found = app(ProductSearch::class)->search(\GP247\Shop\Search\ProductSearchQuery::make('a', 'en', null, 'storefront'));
        $ids = $found->subquery === null ? $found->ids : $found->subquery->newQuery()->fromSub($found->subquery, 's')->pluck('s.product_id')->map(fn ($id) => (string) $id)->all();
        $this->assertContains((string) $vitaminA->id, $ids);
        $this->assertNotContains((string) $apple->id, $ids);
    }

    public function test_a_failing_external_engine_is_left_alone_for_a_while(): void
    {
        config(['gp247-config.shop.search_drivers' => array_merge((array) config('gp247-config.shop.search_drivers', []),
            [['key' => 'fake', 'label' => 'Fake', 'class' => FakeSearchDriver::class]])]);
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['en' => "Mug {$code}"]);
        $this->searchIndexReady();
        IndexState::setDriver('fake');
        // A chosen engine answers only after a full sync (US-CMP-product-search-driver-contract).
        IndexState::setDriverSynced('fake');
        FakeSearchDriver::$throw = true;
        Cache::forget('gp247_product_search_driver_down:fake');

        $this->storefront("mug {$code}");
        $this->assertSame([(string) $product->id], $this->storefront("mug {$code}"));

        $this->assertSame(1, FakeSearchDriver::$calls);
    }

    public function test_stale_products_are_caught_up_even_when_the_cache_flag_was_cleared(): void
    {
        $code = $this->searchCode();
        $brand = ShopBrand::create(['name' => "Oldb{$code}", 'alias' => "ob-{$code}", 'status' => 1, 'sort' => 0, 'store_id' => 1]);
        $product = $this->makeSearchProduct(['en' => 'Plain'], ['brand_id' => $brand->id]);
        $this->searchIndexReady();
        $brand->update(['name' => "Newb{$code}"]);
        Cache::forget(SearchIndexer::STALE_FLAG);

        $this->storefront("anything{$code}");
        ProductSearch::flush();

        $this->assertSame([(string) $product->id], $this->storefront("newb{$code}"));
    }

    public function test_the_lazy_catch_up_runs_once_per_period_for_the_whole_site(): void
    {
        $code = $this->searchCode();
        $brand = ShopBrand::create(['name' => "Oldb{$code}", 'alias' => "ob-{$code}", 'status' => 1, 'sort' => 0, 'store_id' => 1]);
        $product = $this->makeSearchProduct(['en' => 'Plain'], ['brand_id' => $brand->id]);
        $this->searchIndexReady();
        Cache::put('gp247_product_search_stale_slice_lock', 1, 10);
        $brand->update(['name' => "Newb{$code}"]);

        $this->storefront("anything{$code}");
        ProductSearch::flush();

        $this->assertSame(1, $this->stale((string) $product->id));
    }

    public function test_a_rolled_back_delete_keeps_the_product_in_the_index(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['en' => "Kept {$code}"]);
        $this->searchIndexReady();

        DB::connection(GP247_DB_CONNECTION)->beginTransaction();
        $product->delete();
        DB::connection(GP247_DB_CONNECTION)->rollBack();
        ProductSearch::flush();

        $this->assertSame([(string) $product->id], $this->storefront("kept {$code}"));
    }

    public function test_sorting_by_an_unqualified_description_column_still_works(): void
    {
        $code = $this->searchCode();
        $b = $this->makeSearchProduct(['en' => "Bmug {$code}"]);
        $a = $this->makeSearchProduct(['en' => "Amug {$code}"]);
        $this->searchIndexReady();

        $this->assertSame([(string) $a->id, (string) $b->id], $this->storefront("{$code}", ['name', 'asc']));
    }

    public function test_a_category_reorder_does_not_mark_its_products_but_a_rename_does(): void
    {
        $code = $this->searchCode();
        $category = ShopCategory::create(['alias' => "c-{$code}", 'status' => 1, 'sort' => 0, 'store_id' => 1]);
        $product = $this->makeSearchProduct(['en' => 'Plain']);
        $product->categories()->attach($category->id);
        ProductSearch::touch([$product->id]);
        $this->searchIndexReady();

        $category->update(['sort' => 5]);
        $this->assertSame(0, $this->stale((string) $product->id));

        $category->descriptions()->create(['lang' => 'vi', 'name' => "Ten{$code}", 'keyword' => '', 'description' => '']);
        $this->assertSame(1, $this->stale((string) $product->id));
    }

    public function test_deleting_a_brand_marks_its_products(): void
    {
        $code = $this->searchCode();
        $brand = ShopBrand::create(['name' => "Gone{$code}", 'alias' => "g-{$code}", 'status' => 1, 'sort' => 0, 'store_id' => 1]);
        $product = $this->makeSearchProduct(['en' => 'Plain'], ['brand_id' => $brand->id]);
        $this->searchIndexReady();

        $brand->delete();

        $this->assertSame(1, $this->stale((string) $product->id));
    }
}
