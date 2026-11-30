<?php

namespace GP247\Shop\Tests\Feature\Compat;

use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Search\IndexState;
use GP247\Shop\Search\ProductSearch;
use GP247\Shop\Search\ProductSearchDriver;
use GP247\Shop\Search\ProductSearchQuery;
use GP247\Shop\Search\ProductSearchResult;
use GP247\Shop\Search\SearchDocument;
use GP247\Shop\Tests\Feature\Compat\Support\FakeSearchDriver;
use GP247\Shop\Tests\Feature\Compat\Support\ProductSearchFixtures;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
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
        config(['gp247-config.shop.search_drivers' => array_merge(
            (array) config('gp247-config.shop.search_drivers', []),
            [['key' => 'fake', 'label' => 'Fake engine', 'class' => FakeSearchDriver::class]],
        )]);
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
        IndexState::setDriver('fake');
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
        IndexState::setDriver('fake');
        FakeSearchDriver::$answer = ['PRD-DOES-NOT-EXIST', (string) $disabled->id, (string) $visible->id];

        $this->assertSame([(string) $visible->id], $this->storefront("anything {$code}"));
    }

    public function test_a_failing_driver_falls_back_to_the_database_index_and_reports_once(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['en' => "Fallback {$code}"]);
        $this->searchIndexReady();
        IndexState::setDriver('fake');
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
        IndexState::setDriver('fake');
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
}

