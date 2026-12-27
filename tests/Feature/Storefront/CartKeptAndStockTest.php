<?php

namespace GP247\Shop\Tests\Feature\Storefront;

use GP247\Front\Testing\InteractsWithFrontStore;
use GP247\Shop\Front\Livewire\CartManager;
use GP247\Shop\Front\Livewire\ProductCard;
use GP247\Shop\Models\ShopCart;
use GP247\Shop\Models\ShopCustomer;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Services\CartService;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\ConfiguresStockPolicy;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopProducts;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Livewire\Livewire;

/**
 * The saved cart comes back whichever way the customer signs in, once; and the cart says at once
 * when the shop does not have that many.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-LW-cart-kept-on-sign-in
 * @aidlc-story US-LW-cart-stock-notice
 */
class CartKeptAndStockTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithFrontStore;
    use MakesShopProducts;
    use ConfiguresStockPolicy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFrontStore();
        $this->setProductStock(true);
        $this->setBuyOutOfStock(false);
    }

    protected function tearDown(): void
    {
        $this->tearDownFrontStore();
        parent::tearDown();
        \GP247\Core\Models\AdminConfig::forgetMemo();
    }

    private function customer(): ShopCustomer
    {
        return ShopCustomer::create(['first_name' => 'ZZ', 'email' => 'zz-' . uniqid() . '@example.test', 'password' => bcrypt('Secret-12345'), 'status' => 1, 'store_id' => $this->storeId()]);
    }

    private function save(ShopCustomer $customer, ShopProduct $product, int $qty, string $instance = 'default'): void
    {
        $line = (new CartService())->instance('zz-build')->add(['id' => (string) $product->id, 'name' => 'ZZ', 'qty' => $qty, 'storeId' => (string) config('app.storeId')]);
        ShopCart::insert(['identifier' => $customer->id, 'instance' => $instance, 'store_id' => config('app.storeId'),
            'content' => collect([$line->rowId => $line])->toJson(), 'created_at' => now()]);
        session()->forget('cart.zz-build');
    }

    /** A new browser request: nothing merged yet, nobody signed in. */
    private function newVisit(): void
    {
        app()->instance('request', $request = Request::create('/'));
        $request->setLaravelSession(app('session.store'));
        app('auth')->forgetGuards();
    }

    private function qty(string $instance = 'default'): float
    {
        return (float) (new CartService())->instance($instance)->content()->sum('qty');
    }

    public function test_coming_back_through_remember_me_restores_cart_wishlist_and_compare(): void
    {
        $customer = $this->customer();
        [$saved, $liked, $other] = [$this->makeProduct('ZZ Saved', ['stock' => 9]), $this->makeProduct('ZZ Liked'), $this->makeProduct('ZZ Other', ['stock' => 9])];
        $this->save($customer, $saved, 2);
        $this->save($customer, $liked, 1, 'wishlist');
        $this->newVisit();

        // What SessionGuard does with a valid "remember me" cookie: only the Login event tells.
        event(new \Illuminate\Auth\Events\Login('customer', $customer, true));
        $this->assertSame(2.0, $this->qty());
        $this->assertSame(1.0, $this->qty('wishlist'));

        auth('customer')->setUser($customer);
        (new CartService())->instance('default')->add(['id' => (string) $other->id, 'name' => 'ZZ', 'qty' => 1, 'storeId' => (string) config('app.storeId')]);
        $stored = json_decode((string) ShopCart::where('identifier', $customer->id)->where('instance', 'default')->value('content'), true);
        $this->assertCount(2, $stored, 'adding a product keeps the saved one');
    }

    public function test_signing_in_merges_once_even_when_the_site_still_calls_the_merge_itself(): void
    {
        $customer = $this->customer();
        $this->save($customer, $product = $this->makeProduct('ZZ Once', ['stock' => 9]), 2);
        $this->newVisit();
        (new CartService())->instance('default')->add(['id' => (string) $product->id, 'name' => 'ZZ', 'qty' => 1, 'storeId' => (string) config('app.storeId')]);

        auth('customer')->login($customer);
        gp247_cart()->syncCartAfterLogin($customer->id);

        $this->assertSame(3.0, $this->qty());
    }

    public function test_an_unreadable_saved_cart_never_blocks_the_sign_in(): void
    {
        $customer = $this->customer();
        ShopCart::insert(['identifier' => $customer->id, 'instance' => 'default', 'store_id' => config('app.storeId'), 'content' => '[{"broken":1}]', 'created_at' => now()]);
        $this->newVisit();

        auth('customer')->login($customer);

        $this->assertSame((string) $customer->id, (string) auth('customer')->id());
    }

    public function test_the_product_page_refuses_more_than_the_stock_counting_what_the_cart_holds(): void
    {
        $product = $this->makeProduct('ZZ Stock Page', ['stock' => 5]);

        $this->post(route('cart.add'), ['product_id' => (string) $product->id, 'qty' => 4])->assertSessionHas('success');
        $this->post(route('cart.add'), ['product_id' => (string) $product->id, 'qty' => 2])->assertSessionHas('error');
        $this->assertSame(4.0, $this->qty());

        $this->post(route('cart.add'), ['product_id' => (string) $product->id, 'qty' => 1])->assertSessionHas('success');
        $this->assertSame(5.0, $this->qty());
    }

    public function test_the_product_card_and_the_cart_page_follow_the_same_rule(): void
    {
        $product = $this->makeProduct('ZZ Stock Card', ['stock' => 2]);
        $cart = (new CartService())->instance('default');
        $line = $cart->add(['id' => (string) $product->id, 'name' => 'ZZ', 'qty' => 2, 'storeId' => (string) config('app.storeId')]);

        Livewire::test(ProductCard::class, ['productId' => (string) $product->id])->call('addToCart');
        $this->assertSame(2.0, $this->qty());

        Livewire::test(CartManager::class)->call('updateQty', $line->rowId, 3)->assertSet('errorMessage', gp247_language_render('cart.item_over_qty', ['sku' => $product->sku, 'qty' => 3]));
        $this->assertSame(2.0, $this->qty());

        // Stock not managed, or overselling allowed: nothing to refuse.
        $this->setProductStock(false);
        Livewire::test(CartManager::class)->call('updateQty', $line->rowId, 3)->assertSet('errorMessage', '');
        $this->setProductStock(true);
        $this->setBuyOutOfStock(true);
        Livewire::test(CartManager::class)->call('updateQty', $line->rowId, 4)->assertSet('errorMessage', '');
        $this->assertSame(4.0, $this->qty());
    }

    public function test_starting_the_checkout_with_more_than_the_stock_stays_on_the_cart(): void
    {
        $product = $this->makeProduct('ZZ Stock Prepare', ['stock' => 5]);
        $line = (new CartService())->instance('default')->add(['id' => (string) $product->id, 'name' => 'ZZ', 'qty' => 1, 'storeId' => (string) config('app.storeId')]);

        $this->post(route('checkout.prepare'), ['store_id' => (string) $this->storeId(), "qty-{$line->rowId}" => 6])->assertRedirect(route('cart'))->assertSessionHas('error');
        $this->post(route('checkout.prepare'), ['store_id' => (string) $this->storeId(), "qty-{$line->rowId}" => 5])->assertRedirect(route('checkout'));
    }
}
