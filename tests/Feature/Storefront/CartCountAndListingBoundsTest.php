<?php

namespace GP247\Shop\Tests\Feature\Storefront;

use GP247\Front\Testing\InteractsWithFrontStore;
use GP247\Shop\Front\Livewire\ProductFilter;
use GP247\Shop\Models\ShopBrand;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Models\ShopProductDescription;
use GP247\Shop\Services\CartItem;
use GP247\Shop\Services\CartService;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\ConfiguresQtyDecimal;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopProducts;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * The number on the cart icon is what the cart page shows, and a filter or a page that matches
 * nothing lists nothing.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-LW-cart-count-matches-page
 * @aidlc-story US-storefront-listing-bounded
 */
class CartCountAndListingBoundsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithFrontStore;
    use MakesShopProducts;
    use ConfiguresQtyDecimal {
        setUp as private resetQty;
    }

    protected function setUp(): void
    {
        $this->resetQty();
        $this->setUpFrontStore();
    }

    protected function tearDown(): void
    {
        Paginator::currentPageResolver(static fn () => 1);
        $this->tearDownFrontStore();
        parent::tearDown();
        \GP247\Core\Models\AdminConfig::forgetMemo();
    }

    private function add(ShopProduct $product, float $qty): void
    {
        (new CartService())->add(['id' => (string) $product->id, 'name' => 'ZZ', 'qty' => $qty, 'storeId' => (string) $this->storeId()]);
    }

    public function test_a_product_without_a_text_in_this_language_is_not_counted_and_comes_back_with_it(): void
    {
        [$shown, $hidden] = [$this->makeProduct('ZZ Shown'), $this->makeProduct('ZZ Hidden')];
        $this->add($shown, 2);
        $this->add($hidden, 3);
        $this->assertEquals(5, (new CartService())->count());

        ShopProductDescription::where('product_id', $hidden->id)->where('lang', gp247_get_locale())->update(['lang' => 'zz']);
        app()->forgetScopedInstances(); // the next page
        $this->assertEquals(2, (new CartService())->count());
        $this->assertCount(1, gp247_cart_process_data((new CartService())->content()), 'the page shows the same');

        ShopProductDescription::where('product_id', $hidden->id)->where('lang', 'zz')->update(['lang' => gp247_get_locale()]);
        app()->forgetScopedInstances();
        $this->assertEquals(5, (new CartService())->count());
    }

    public function test_an_empty_cart_asks_the_database_nothing(): void
    {
        DB::connection(GP247_DB_CONNECTION)->enableQueryLog();
        DB::connection(GP247_DB_CONNECTION)->flushQueryLog();

        $this->assertSame(0, (new CartService())->count());
        $this->assertSame([], DB::connection(GP247_DB_CONNECTION)->getQueryLog());
    }

    public function test_a_decimal_quantity_is_one_the_order_can_keep(): void
    {
        $this->setQtyDecimalEnabled(true);

        foreach ([0.01, 0.1 + 0.2, 1.5, '2.25', 99999.99, 100000] as $good) {
            $this->assertTrue(CartItem::isValidQuantity($good), (string) $good);
        }
        foreach ([0.001, 0.009, 1.005, 2.999, 0, -1] as $bad) {
            $this->assertFalse(CartItem::isValidQuantity($bad), (string) $bad);
        }
    }

    public function test_a_brand_that_does_not_exist_lists_nothing_and_a_known_one_next_to_it_still_filters(): void
    {
        $brand = ShopBrand::create(['name' => 'ZZ Brand', 'alias' => 'zz-brand-' . uniqid(), 'status' => 1, 'sort' => 0, 'image' => '', 'url' => '', 'store_id' => $this->storeId()]);
        $product = $this->makeProduct('ZZ Branded', ['brand_id' => $brand->id]);
        $ids = fn (string $aliases): array => collect(Livewire::test(ProductFilter::class)->set('brand', $aliases)->viewData('products')->items())->pluck('id')->map(fn ($id) => (string) $id)->all();

        $this->assertSame([], $ids('zz-gone-brand'));
        $this->assertSame([(string) $product->id], $ids('zz-gone-brand,' . $brand->alias));
        $this->assertNotSame([], $ids(','), 'no brand named: no filter');

        $page = $this->get(gp247_route_front('product.all') . '?brand=zz-gone-brand')->assertOk();
        $this->assertSame(0, $page->viewData('products')->total());
    }

    public function test_a_page_past_the_end_is_empty_without_reading_the_list(): void
    {
        $this->makeProduct('ZZ Page');
        $total = (new ShopProduct)->setLimit(5)->setPaginate()->getData()->total();
        Paginator::currentPageResolver(static fn () => 99999999);

        DB::connection(GP247_DB_CONNECTION)->enableQueryLog();
        DB::connection(GP247_DB_CONNECTION)->flushQueryLog();
        $page = (new ShopProduct)->setLimit(5)->setPaginate()->getData();
        $queries = array_column(DB::connection(GP247_DB_CONNECTION)->getQueryLog(), 'query');

        $this->assertSame([0, $total, 99999999], [count($page->items()), $page->total(), $page->currentPage()]);
        $this->assertSame([], array_filter($queries, static fn (string $sql): bool => str_contains(strtolower($sql), ' offset ')));

        // The last page is still read.
        Paginator::currentPageResolver(static fn () => (int) ceil($total / 5));
        $this->assertNotCount(0, (new ShopProduct)->setLimit(5)->setPaginate()->getData()->items());
    }
}
