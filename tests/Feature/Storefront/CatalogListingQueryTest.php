<?php

namespace GP247\Shop\Tests\Feature\Storefront;

use GP247\Shop\Front\Livewire\ProductCard;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Models\ShopProductPromotion;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopProducts;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Storefront product lists keep the same products, order and totals while the list query
 * reads by index (no DISTINCT sub-query over the whole catalog), and the product cards of a
 * listed page reuse the listed rows instead of loading their product again.
 *
 * Every case narrows the list to its own fixtures with getProductFromListID(), so the
 * products already in the test database do not change the expected result.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-storefront-catalog-listing-scales
 * @aidlc-adr storefront_catalog-listing-query
 */
class CatalogListingQueryTest extends TestCase
{
    use DatabaseTransactions;
    use MakesShopProducts;

    /**
     * Five products with fixed sort / created_at, named A..E.
     *
     * @return array<string, ShopProduct>
     */
    private function catalog(): array
    {
        $rows = [
            'A' => ['sort' => 2, 'created_at' => '2026-01-05 10:00:00', 'brand_id' => 'zz-brand-1', 'price' => 10],
            'B' => ['sort' => 1, 'created_at' => '2026-01-04 10:00:00', 'brand_id' => 'zz-brand-2', 'price' => 20],
            'C' => ['sort' => 1, 'created_at' => '2026-01-03 10:00:00', 'brand_id' => 'zz-brand-1', 'price' => 30],
            'D' => ['sort' => 0, 'created_at' => '2026-01-02 10:00:00', 'brand_id' => 'zz-brand-2', 'price' => 40],
            'E' => ['sort' => 0, 'created_at' => '2026-01-01 10:00:00', 'brand_id' => 'zz-brand-1', 'price' => 50],
        ];
        $made = [];
        foreach ($rows as $key => $row) {
            $product = $this->makeProduct('ZZ Listing ' . $key, ['sort' => $row['sort'], 'brand_id' => $row['brand_id'], 'price' => $row['price']]);
            DB::connection(GP247_DB_CONNECTION)->table($product->getTable())->where('id', $product->id)->update(['created_at' => $row['created_at']]);
            $made[$key] = $product;
        }

        return $made;
    }

    /**
     * @param array<string, ShopProduct> $catalog
     * @return array<int, string>
     */
    private function ids(array $catalog): array
    {
        return array_map(fn (ShopProduct $p) => (string) $p->id, array_values($catalog));
    }

    /**
     * Product keys (A..E) of a list, in list order.
     *
     * @param iterable $list
     * @param array<string, ShopProduct> $catalog
     * @return array<int, string>
     */
    private function keys(iterable $list, array $catalog): array
    {
        $byId = array_flip(array_map(fn (ShopProduct $p) => (string) $p->id, $catalog));
        $keys = [];
        foreach ($list as $row) {
            $keys[] = $byId[(string) $row->id] ?? '?';
        }

        return $keys;
    }

    /**
     * @param ShopProduct $product
     * @param string ...$categories
     * @return void
     */
    private function inCategories(ShopProduct $product, string ...$categories): void
    {
        foreach ($categories as $category) {
            DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'shop_product_category')
                ->insert(['product_id' => $product->id, 'category_id' => $category]);
        }
    }

    public function test_the_default_order_is_sort_then_newest_first(): void
    {
        $c = $this->catalog();

        $list = (new ShopProduct)->start()->getProductFromListID($this->ids($c))->setLimit(20)->getData();

        // sort 0: D (newer) then E; sort 1: B (newer) then C; sort 2: A.
        $this->assertSame(['D', 'E', 'B', 'C', 'A'], $this->keys($list, $c));
    }

    public function test_the_newest_products_list_is_newest_first(): void
    {
        $c = $this->catalog();

        $list = (new ShopProduct)->start()->getProductLatest()->getProductFromListID($this->ids($c))->setLimit(3)->getData();

        $this->assertSame(['A', 'B', 'C'], $this->keys($list, $c));
    }

    public function test_a_product_in_two_filtered_categories_is_listed_once_and_counted_once(): void
    {
        $c = $this->catalog();
        $this->inCategories($c['A'], 'ZZ-CAT-1', 'ZZ-CAT-2');
        $this->inCategories($c['B'], 'ZZ-CAT-2');
        $this->inCategories($c['D'], 'ZZ-CAT-9');

        $page = (new ShopProduct)->start()->getProductToCategory(['ZZ-CAT-1', 'ZZ-CAT-2'])->getProductFromListID($this->ids($c))
            ->setPaginate()->setLimit(10)->getData();

        $this->assertSame(['B', 'A'], $this->keys($page, $c));
        $this->assertSame(2, $page->total());
    }

    public function test_only_products_on_a_running_promotion_are_listed_as_promotions(): void
    {
        $c = $this->catalog();
        $now = Carbon::now();
        ShopProductPromotion::insert([
            ['product_id' => $c['A']->id, 'price_promotion' => 5, 'date_start' => null, 'date_end' => null, 'status_promotion' => 1],
            ['product_id' => $c['B']->id, 'price_promotion' => 5, 'date_start' => $now->copy()->subDay(), 'date_end' => $now->copy()->addDay(), 'status_promotion' => 1],
            ['product_id' => $c['C']->id, 'price_promotion' => 5, 'date_start' => null, 'date_end' => $now->copy()->subDays(2), 'status_promotion' => 1],
            ['product_id' => $c['D']->id, 'price_promotion' => 5, 'date_start' => null, 'date_end' => null, 'status_promotion' => 0],
            ['product_id' => $c['E']->id, 'price_promotion' => 5, 'date_start' => $now->copy()->addDay(), 'date_end' => null, 'status_promotion' => 1],
        ]);

        $list = (new ShopProduct)->start()->getProductPromotion()->getProductFromListID($this->ids($c))->setLimit(20)->getData();

        $this->assertSame(['B', 'A'], $this->keys($list, $c));
    }

    public function test_brand_and_price_filters_combine(): void
    {
        $c = $this->catalog();

        $list = (new ShopProduct)->start()->getProductToBrand(['zz-brand-1'])->setRangePrice('20__60')
            ->getProductFromListID($this->ids($c))->setLimit(20)->getData();

        $this->assertSame(['E', 'C'], $this->keys($list, $c));
    }

    public function test_disabled_or_unapproved_products_are_not_listed(): void
    {
        $c = $this->catalog();
        DB::connection(GP247_DB_CONNECTION)->table($c['A']->getTable())->where('id', $c['A']->id)->update(['status' => 0]);
        DB::connection(GP247_DB_CONNECTION)->table($c['B']->getTable())->where('id', $c['B']->id)->update(['approve' => 0]);

        $page = (new ShopProduct)->start()->getProductFromListID($this->ids($c))->setPaginate()->setLimit(10)->getData();

        $this->assertSame(['D', 'E', 'C'], $this->keys($page, $c));
        $this->assertSame(3, $page->total());
    }

    public function test_filters_that_join_many_rows_are_checked_with_exists_not_a_distinct_sub_query(): void
    {
        $sql = strtolower((new ShopProduct)->start()->getProductToCategory(['ZZ-CAT-1'])->getProductPromotion()->buildQuery()->toSql());

        $this->assertStringNotContainsString('distinct', $sql, 'no DISTINCT sub-query over the catalog (ADR storefront_catalog-listing-query)');
        $this->assertStringContainsString('exists', $sql);
    }

    public function test_the_text_join_reads_the_small_language_index_not_the_whole_texts(): void
    {
        $sql = strtolower((new ShopProduct)->start()->buildQuery()->toSql());

        $this->assertStringContainsString('force index (`' . strtolower(GP247_DB_PREFIX) . 'shop_product_description_lang_index`)', $sql);
    }

    public function test_a_keyword_search_keeps_the_plain_text_join(): void
    {
        $sql = strtolower((new ShopProduct)->start()->setKeyword('zz listing')->buildQuery()->toSql());

        $this->assertStringNotContainsString('force index', $sql, 'a keyword search reads the texts anyway');
    }

    public function test_the_same_paginated_list_twice_in_a_request_is_counted_once(): void
    {
        $c = $this->catalog();
        $make = fn () => (new ShopProduct)->start()->getProductFromListID($this->ids($c))->setPaginate()->setLimit(2);

        $counts = 0;
        DB::connection(GP247_DB_CONNECTION)->listen(function ($query) use (&$counts) {
            if (str_contains(strtolower($query->sql), 'count(*) as aggregate') || str_contains(strtolower($query->sql), 'count(*) as `aggregate`')) {
                $counts++;
            }
        });
        $first = $make()->getData();
        $second = $make()->getData();
        $brand = $make()->getProductToBrand(['zz-brand-1'])->getData();

        $this->assertSame(2, $counts, 'the repeated list reuses the total; another filter counts again');
        $this->assertSame(5, $first->total());
        $this->assertSame(5, $second->total());
        $this->assertSame($this->keys($first, $c), $this->keys($second, $c));
        $this->assertSame(3, $brand->total());
    }

    public function test_only_bounded_lists_are_remembered_and_the_memory_ends_with_the_scope(): void
    {
        $c = $this->catalog();

        (new ShopProduct)->start()->getProductFromListID($this->ids($c))->getData();
        $this->assertNull(ShopProduct::listedInRequest((string) $c['A']->id), 'an unbounded list (feed, export) is not kept');

        (new ShopProduct)->start()->getProductFromListID($this->ids($c))->setLimit(20)->getData();
        $this->assertNotNull(ShopProduct::listedInRequest((string) $c['A']->id));

        app()->forgetScopedInstances();
        $this->assertNull(ShopProduct::listedInRequest((string) $c['A']->id), 'the next request or queue job starts empty');
    }

    public function test_the_cards_of_a_listed_page_reuse_the_listed_products(): void
    {
        $c = $this->catalog();
        $list = (new ShopProduct)->start()->getProductFromListID($this->ids($c))->setLimit(20)->getData();
        $this->assertCount(5, $list);

        $productQueries = 0;
        DB::connection(GP247_DB_CONNECTION)->listen(function ($query) use (&$productQueries) {
            if (str_contains($query->sql, GP247_DB_PREFIX . 'shop_product`') || str_contains($query->sql, GP247_DB_PREFIX . 'shop_product ')) {
                $productQueries++;
            }
        });
        foreach ($list as $row) {
            Livewire::test(ProductCard::class, ['productId' => (string) $row->id])->assertSee('ZZ Listing', false);
        }

        $this->assertSame(0, $productQueries, 'a listed card must not load its product again');
    }
}
