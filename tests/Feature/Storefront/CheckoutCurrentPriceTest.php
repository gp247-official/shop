<?php

namespace GP247\Shop\Tests\Feature\Storefront;

use GP247\Core\Models\AdminConfig;
use GP247\Front\Testing\InteractsWithFrontStore;
use GP247\Shop\Front\Livewire\CheckoutWizard;
use GP247\Shop\Models\ShopAttributeGroup;
use GP247\Shop\Models\ShopOrder;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Models\ShopProductAttribute;
use GP247\Shop\Services\CartService;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopProducts;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;

/**
 * The cart sells at today's option surcharge, and a cart of downloads is ordered without a
 * delivery step.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-LW-cart-option-price-current
 * @aidlc-story US-LW-checkout-nothing-to-ship
 */
class CheckoutCurrentPriceTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithFrontStore;
    use MakesShopProducts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFrontStore();
        $off = ['use_shipping', 'use_payment', 'customer_lastname', 'customer_address2', 'customer_address3', 'customer_phone',
            'customer_country', 'customer_postcode', 'customer_company', 'customer_city', 'customer_district', 'customer_ward',
            'customer_name_kana', 'customer_sex', 'customer_birthday', 'customer_group'];
        $this->setConfig(array_fill_keys($off, '0') + ['shop_allow_guest' => '1', 'product_buy_out_of_stock' => '1', 'product_preorder' => '0']);
    }

    protected function tearDown(): void
    {
        $this->tearDownFrontStore();
        parent::tearDown();
        AdminConfig::forgetMemo();
    }

    /** @param array<string, string> $values */
    private function setConfig(array $values): void
    {
        foreach ($values as $key => $value) {
            \DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'admin_config')->where('key', $key)->update(['value' => $value]);
        }
        AdminConfig::forgetMemo();
    }

    private function cart(): CartService
    {
        return (new CartService())->instance('default');
    }

    /** @return array{0: ShopProduct, 1: ShopProductAttribute} */
    private function productWithOption(float $surcharge): array
    {
        $product = $this->makeProduct('ZZ Option', ['price' => 100, 'stock' => 10, 'tax_id' => 0]);
        $group = ShopAttributeGroup::create(['name' => 'ZZ Size', 'status' => 1, 'sort' => 1, 'type' => 'radio']);
        $option = ShopProductAttribute::create(['name' => 'XL', 'attribute_group_id' => $group->id, 'product_id' => $product->id, 'add_price' => $surcharge, 'sort' => 1, 'status' => 1]);

        return [$product, $option];
    }

    private function add(ShopProduct $product, array $options = []): void
    {
        $this->post(route('cart.add'), ['product_id' => (string) $product->id, 'qty' => 1, 'form_attr' => $options])->assertStatus(302);
    }

    private function toConfirm(string $email)
    {
        $line = $this->cart()->content()->first();
        $this->post(route('checkout.prepare'), ['store_id' => (string) $this->storeId(), 'qty-' . $line->rowId => $line->qty])->assertRedirect(route('checkout'));
        $this->get(route('checkout'))->assertOk();
        // The real session stores JSON: the next request reads plain arrays.
        session(['dataCheckout' => json_decode((string) json_encode(session('dataCheckout')), true)]);

        return Livewire::test(CheckoutWizard::class)->set('first_name', 'ZZ Buyer')->set('email', $email)->set('address1', '1 ZZ street')->call('nextStep');
    }

    public function test_the_cart_follows_a_new_surcharge_and_keeps_one_line(): void
    {
        [$product, $option] = $this->productWithOption(20);
        $choice = [$option->attribute_group_id => 'XL__20'];
        $this->add($product, $choice);
        $rowId = $this->cart()->content()->first()->rowId;

        $option->update(['add_price' => 50]);
        $line = $this->cart()->content()->first();
        $this->assertEqualsWithDelta(50, gp247_cart_options_price($line->options), 0.001);
        $this->assertSame($rowId, $line->rowId);

        $this->add($product, $choice);
        $this->assertCount(1, $this->cart()->content());
        $this->assertEquals(2, $this->cart()->content()->first()->qty);
    }

    public function test_a_surcharge_changed_after_the_total_was_shown_is_confirmed_again_then_billed(): void
    {
        [$product, $option] = $this->productWithOption(20);
        $this->add($product, [$option->attribute_group_id => 'XL__20']);
        $email = 'zz-now-' . uniqid() . '@example.com';
        $this->toConfirm($email)->assertSet('step', 'confirm');

        $option->update(['add_price' => 50]);
        $this->post(route('order.add'), ['_token' => csrf_token()]);
        $this->assertSame(0, ShopOrder::where('email', $email)->count(), 'the shopper sees the new total first');

        $this->post(route('order.add'), ['_token' => csrf_token()]);
        $this->assertEqualsWithDelta(150, (float) ShopOrder::where('email', $email)->first()?->total, 0.001);
    }

    public function test_a_cart_of_downloads_is_ordered_without_delivery_or_fee(): void
    {
        $this->setConfig(['use_shipping' => '1']);
        AdminConfig::updateOrCreate(['group' => 'Plugins', 'key' => 'ShippingStandard', 'store_id' => (string) GP247_STORE_ID_GLOBAL], ['code' => 'Shipping', 'value' => '1', 'sort' => 0, 'detail' => 'ShippingStandard']);
        AdminConfig::forgetMemo();
        $this->add($this->makeProduct('ZZ Ebook', ['price' => 30, 'stock' => 10, 'tax_id' => 0, 'product_type' => 'download']));
        $email = 'zz-ebook-' . uniqid() . '@example.com';

        $this->toConfirm($email)->assertSet('step', 'confirm')->call('prevStep')->assertSet('step', 'address')->call('nextStep');
        $this->post(route('order.add'), ['_token' => csrf_token()]);

        $order = ShopOrder::where('email', $email)->first();
        $this->assertNotNull($order);
        $this->assertEqualsWithDelta(30, (float) $order->total, 0.001);
        $this->assertEqualsWithDelta(0, (float) $order->shipping, 0.001);
    }

    public function test_a_cart_with_something_to_deliver_still_asks_for_delivery(): void
    {
        $this->setConfig(['use_shipping' => '1']);
        $this->add($this->makeProduct('ZZ Box', ['price' => 30, 'stock' => 10, 'tax_id' => 0]));

        $this->toConfirm('zz-box@example.com')->assertSet('step', 'shipping');
    }
}
