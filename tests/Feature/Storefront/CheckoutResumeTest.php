<?php

namespace GP247\Shop\Tests\Feature\Storefront;

use GP247\Core\Models\AdminConfig;
use GP247\Front\Testing\InteractsWithFrontStore;
use GP247\Shop\Front\Livewire\CheckoutWizard;
use GP247\Shop\Models\ShopOrder;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Services\CartService;
use GP247\Shop\Services\Checkout\CheckoutService;
use GP247\Shop\Services\Checkout\OrderResult;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\ConfiguresQtyDecimal;
use GP247\Shop\Shipping\RateService;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopProducts;
use GP247\Shop\Tests\Feature\ShopShipping\Support\FakeCarrier;
use GP247\Shop\Tests\Feature\ShopShipping\Support\FakeShippingRegistry;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;

/**
 * Reloading the checkout keeps the step and what was typed; a finished checkout leaves nothing
 * that traps the next one; other tabs do not break the order being completed.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-LW-checkout-resume
 */
class CheckoutResumeTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithFrontStore;
    use MakesShopProducts;
    use ConfiguresQtyDecimal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFrontStore();
        $this->resetQtyDecimalCache();
        $this->setQtyDecimalEnabled(false);
        $off = ['use_shipping', 'use_payment', 'customer_lastname', 'customer_address2', 'customer_address3', 'customer_phone',
            'customer_country', 'customer_postcode', 'customer_company', 'customer_city', 'customer_district', 'customer_ward',
            'customer_name_kana', 'customer_sex', 'customer_birthday', 'customer_group'];
        $this->setConfig(array_fill_keys($off, '0') + ['shop_allow_guest' => '1', 'product_stock' => '1', 'product_buy_out_of_stock' => '0']);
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
        $table = \DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'admin_config');
        foreach ($values as $key => $value) {
            $table->clone()->where('key', $key)->update(['value' => $value]);
        }
        AdminConfig::forgetMemo();
    }

    private function openCheckout(ShopProduct $product, int $qty = 1): string
    {
        $this->post(route('cart.add'), ['product_id' => (string) $product->id, 'qty' => $qty])->assertStatus(302);
        $rowId = (string) (new CartService())->instance('default')->content()->first()->rowId;
        $this->post(route('checkout.prepare'), ['store_id' => (string) $this->storeId(), "qty-{$rowId}" => $qty])->assertRedirect(route('checkout'));
        $this->get(route('checkout'))->assertOk();

        return $rowId;
    }

    private function typeAddress()
    {
        return Livewire::test(CheckoutWizard::class)->set('first_name', 'ZZ Resume')->set('email', 'zz-resume@example.test')
            ->set('address1', '9 ZZ street')->set('comment', 'Ring twice');
    }

    public function test_a_guest_who_reloads_keeps_the_step_the_address_and_the_note(): void
    {
        $this->openCheckout($this->makeProduct('ZZ Resume', ['stock' => 5]));
        $this->typeAddress()->call('nextStep')->assertSet('step', 'confirm');

        $reloaded = Livewire::test(CheckoutWizard::class);

        $reloaded->assertSet('step', 'confirm')->assertSet('first_name', 'ZZ Resume')->assertSet('address1', '9 ZZ street')->assertSet('comment', 'Ring twice');
        $this->assertNotEmpty(session('dataTotal'));
        $this->assertNotEmpty(session('checkoutToken'));

        // Back one step, then reload: that step, still filled in.
        $reloaded->call('prevStep')->assertSet('step', 'address');
        Livewire::test(CheckoutWizard::class)->assertSet('step', 'address')->assertSet('address1', '9 ZZ street');
    }

    public function test_reloading_the_page_itself_at_the_delivery_step_keeps_the_rates_and_the_choice(): void
    {
        $this->setConfig(['use_shipping' => '1']);
        $carrier = FakeCarrier::withServices(['road' => 12, 'fly' => 20], 'MultiFake', (string) (gp247_currency_code() ?: 'USD'));
        FakeShippingRegistry::bind(['MultiFake' => $carrier]);
        $this->openCheckout($this->makeProduct('ZZ Resume Ship', ['stock' => 5]));
        $wizard = $this->typeAddress()->call('nextStep')->assertSet('step', 'shipping');

        // The whole page, not only the component: the lines are staged by the same request.
        $this->get(route('checkout'))->assertOk()->assertSee('checkout-shipping-rate-MultiFake:fly', false);

        $wizard->call('selectShipping', 'MultiFake:fly');
        $this->get(route('checkout'))->assertOk();
        Livewire::test(CheckoutWizard::class)->assertSet('step', 'shipping')->assertSet('shippingMethod', 'MultiFake:fly')
            ->call('nextStep')->assertSet('step', 'confirm');
        $this->get(route('checkout'))->assertOk()->assertSee('9 ZZ street');
        $this->assertSame('MultiFake', session('shippingMethod'));

        // The carrier stops offering that service: the shopper chooses again.
        FakeShippingRegistry::bind(['MultiFake' => FakeCarrier::withServices(['road' => 12], 'MultiFake', (string) (gp247_currency_code() ?: 'USD'))]);
        session()->forget(RateService::SESSION_QUOTES);
        Livewire::test(CheckoutWizard::class)->assertSet('step', 'shipping')->assertSet('shippingMethod', '')->assertSet('address1', '9 ZZ street');
    }

    public function test_a_payment_method_no_longer_offered_sends_the_shopper_back_to_choose(): void
    {
        $this->openCheckout($this->makeProduct('ZZ Resume Pay', ['stock' => 5]));
        $this->typeAddress()->call('nextStep');
        $this->setConfig(['use_payment' => '1']);
        session(['checkoutDraft' => ['paymentMethod' => 'ZzGone'] + session('checkoutDraft')]);

        Livewire::test(CheckoutWizard::class)->assertSet('step', 'payment')->assertSet('address1', '9 ZZ street');
    }

    public function test_a_refused_address_step_leaves_nothing_behind(): void
    {
        $this->openCheckout($this->makeProduct('ZZ Resume None', ['stock' => 5]));
        Livewire::test(CheckoutWizard::class)->set('first_name', 'ZZ')->call('nextStep')->assertSet('step', 'address');

        $this->assertFalse(session()->has('checkoutDraft'));
    }

    public function test_the_next_checkout_starts_at_the_address_even_after_a_price_change_notice(): void
    {
        $product = $this->makeProduct('ZZ Resume Next', ['stock' => 9, 'price' => 20]);
        $this->openCheckout($product);
        $this->typeAddress()->call('nextStep');
        $product->update(['price' => 30]);
        $this->post(route('order.add'), ['_token' => csrf_token()])->assertRedirect(route('checkout.confirm'));
        $this->assertSame('checkout.confirm', session('step'));
        $this->post(route('order.add'), ['_token' => csrf_token()])->assertRedirect(route('order.success'));

        $this->assertFalse(session()->has('step'));
        $this->assertFalse(session()->has('checkoutDraft'));
        $this->openCheckout($product);
        Livewire::test(CheckoutWizard::class)->assertSet('step', 'address');
    }

    public function test_an_order_completes_when_another_tab_already_removed_its_line(): void
    {
        $rowId = $this->openCheckout($this->makeProduct('ZZ Two Tabs', ['stock' => 5]));
        $this->typeAddress()->call('nextStep');
        (new CartService())->instance('default')->remove($rowId);

        $this->post(route('order.add'), ['_token' => csrf_token()])->assertRedirect(route('order.success'));

        $this->assertTrue(session(OrderResult::SESSION_KEY)['completed']);
        $this->get(route('order.success'))->assertOk();
    }

    public function test_fewer_than_the_minimum_at_submit_places_no_order_and_names_the_product(): void
    {
        $product = $this->makeProduct('ZZ Minimum', ['stock' => 9, 'minimum' => 1, 'sku' => 'ZZ-MIN-' . uniqid()]);
        $this->openCheckout($product);
        $this->typeAddress()->call('nextStep');
        $token = session('checkoutToken');
        $product->update(['minimum' => 3]);

        $this->post(route('order.add'), ['_token' => csrf_token()])->assertRedirect(route('cart'));

        $this->assertSame(0, ShopOrder::where('checkout_token', $token)->count());
        $this->assertStringContainsString($product->sku, (string) session('error'));
        $this->assertStringContainsString('3', (string) session('error'));
    }

    public function test_the_end_of_a_checkout_forgets_the_wizard(): void
    {
        session(['step' => 'checkout.confirm', 'checkoutDraft' => ['step' => 'confirm', 'fields' => []], 'shippingAddress' => ['first_name' => 'ZZ']]);

        app(CheckoutService::class)->clear();

        $this->assertFalse(session()->has('step'));
        $this->assertFalse(session()->has('checkoutDraft'));
    }
}
