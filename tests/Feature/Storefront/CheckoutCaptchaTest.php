<?php

namespace GP247\Shop\Tests\Feature\Storefront;

use GP247\Core\Models\AdminConfig;
use GP247\Front\Testing\InteractsWithFrontStore;
use GP247\Shop\Front\Livewire\CheckoutWizard;
use GP247\Shop\Models\ShopOrder;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Services\CartService;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\ConfiguresQtyDecimal;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopProducts;
use GP247\Shop\Tests\Feature\Storefront\Support\FakeCheckoutCaptcha;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;

/**
 * A shop that asks for a captcha at checkout gets no order without a right answer; a template
 * whose confirm step does not show the captcha sends the shopper to a page that does.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-storefront-checkout-captcha
 */
class CheckoutCaptchaTest extends TestCase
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
        $this->setConfig(array_fill_keys($off, '0') + ['shop_allow_guest' => '1']);
        view()->addNamespace('zz-checkout-captcha', __DIR__ . '/Support/captcha-views');
        $this->askForCaptcha(['checkout']);
    }

    protected function tearDown(): void
    {
        $this->tearDownFrontStore();
        parent::tearDown();
        AdminConfig::forgetMemo();
    }

    /**
     * Set admin_config values (every store row of each key) inside the test transaction.
     *
     * @param array<string, string> $values
     * @return void
     */
    private function setConfig(array $values): void
    {
        $table = \DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'admin_config');
        foreach ($values as $key => $value) {
            $table->clone()->where('key', $key)->update(['value' => $value]);
        }
        foreach (['getAllGlobal' => null, 'getAllConfigOfStore' => []] as $name => $empty) {
            $prop = new \ReflectionProperty(\GP247\Core\Models\AdminConfig::class, $name);
            $prop->setValue(null, $empty);
        }
    }

    /**
     * Run the storefront checkout up to the confirm step; returns the cart row id.
     *
     * @param ShopProduct $product
     * @param string      $email
     * @return string
     */
    private function reachConfirm(ShopProduct $product, string $email): string
    {
        $this->post(route('cart.add'), ['product_id' => (string) $product->id, 'qty' => 2])->assertStatus(302);
        $rowId = (string) (new CartService())->instance('default')->content()->first()->rowId;

        $this->post(route('checkout.prepare'), ['store_id' => (string) $this->storeId(), "qty-{$rowId}" => 2])
            ->assertRedirect(route('checkout'));
        $this->get(route('checkout'))->assertOk();
        $this->assertCount(1, session('dataCheckout'), 'GET checkout stages the store lines as dataCheckout');

        Livewire::test(CheckoutWizard::class)
            ->set('first_name', 'ZZ Buyer')
            ->set('email', $email)
            ->set('address1', '1 ZZ street')
            ->call('nextStep')
            ->assertSet('step', 'confirm');

        $this->assertCount(1, session('dataCheckout') ?? [], 'dataCheckout survives the wizard');
        $this->assertNotEmpty(session('checkoutToken'), 'the wizard stamps the idempotency token');
        $this->assertSame('ZZ Buyer', session('shippingAddress')['first_name']);
        $this->assertTrue(session()->has('dataTotal'));

        return $rowId;
    }

    /** @param list<string> $pages Forms the shop protects. */
    private function askForCaptcha(array $pages): void
    {
        $values = ['captcha_mode' => '1', 'captcha_method' => FakeCheckoutCaptcha::class, 'captcha_page' => json_encode($pages), FakeCheckoutCaptcha::CONFIG_KEY => '1'];
        foreach ($values as $key => $value) {
            foreach ([(string) GP247_STORE_ID_GLOBAL, (string) $this->storeId()] as $store) {
                AdminConfig::updateOrCreate(['key' => $key, 'store_id' => $store], ['group' => 'zz_test', 'code' => 'zz_test', 'value' => $value, 'sort' => 0, 'detail' => '']);
            }
        }
        AdminConfig::forgetMemo();
    }

    private function orders(string $token): int
    {
        return ShopOrder::where('checkout_token', $token)->count();
    }

    public function test_an_order_without_a_right_answer_is_not_placed_and_the_page_asks_again(): void
    {
        $this->reachConfirm($this->makeProduct('ZZ Captcha Product', ['price' => 25, 'stock' => 10, 'tax_id' => 0]), 'zz-captcha@example.test');
        $token = session('checkoutToken');

        foreach ([[], ['zz_captcha_answer' => 'wrong'], ['zz_captcha_answer' => ['right']], ['zz_captcha_answer' => 'down']] as $answer) {
            $this->post(route('order.add'), $answer + ['_token' => csrf_token()])->assertRedirect(route('checkout.captcha'));
        }
        $this->assertSame(0, $this->orders($token));

        $this->get(route('checkout.captcha'))->assertOk()->assertSee('zz-captcha', false)->assertSee(route('order.add'), false);
        $this->post(route('order.add'), ['_token' => csrf_token(), 'zz_captcha_answer' => 'right'])->assertRedirect(route('order.success'));
        $this->assertSame(1, $this->orders($token));
    }

    public function test_the_confirm_step_shows_the_captcha_inside_the_order_form(): void
    {
        $html = Livewire::test(CheckoutWizard::class)->assertDontSeeHtml('checkout-confirm-captcha')->set('step', 'confirm')->html();

        $this->assertMatchesRegularExpression('~<form[^>]+order-add.*?checkout-confirm-captcha.*?zz-captcha.*?</form>~s', $html);
    }

    public function test_a_shop_that_does_not_ask_at_checkout_is_not_affected(): void
    {
        $this->askForCaptcha(['register']);
        $this->reachConfirm($this->makeProduct('ZZ Captcha Product', ['price' => 25, 'stock' => 10, 'tax_id' => 0]), 'zz-captcha@example.test');

        $this->get(route('checkout.captcha'))->assertRedirect(route('checkout'));
        $this->post(route('order.add'), ['_token' => csrf_token()])->assertRedirect(route('order.success'));
    }

    public function test_an_order_already_placed_is_shown_again_without_a_new_answer(): void
    {
        $this->reachConfirm($this->makeProduct('ZZ Captcha Product', ['price' => 25, 'stock' => 10, 'tax_id' => 0]), 'zz-captcha@example.test');
        $staged = array_intersect_key(session()->all(), array_flip(['dataCheckout', 'dataTotal', 'checkoutToken', 'storeCheckout', 'shippingAddress']));
        $this->post(route('order.add'), ['_token' => csrf_token(), 'zz_captcha_answer' => 'right'])->assertRedirect(route('order.success'));

        $this->withSession($staged)->post(route('order.add'), ['_token' => csrf_token()])->assertRedirect(route('order.success'));
        $this->assertSame(1, $this->orders($staged['checkoutToken']));
    }
}
