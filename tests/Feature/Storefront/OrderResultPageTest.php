<?php

namespace GP247\Shop\Tests\Feature\Storefront;

use App\GP247\Plugins\ZzPayPlugin\Controllers\FrontController as FakePay;
use GP247\Core\Models\AdminConfig;
use GP247\Front\Testing\InteractsWithFrontStore;
use GP247\Shop\Models\ShopOrder;
use GP247\Shop\Models\ShopOrderStatus;
use GP247\Shop\Services\Checkout\OrderResult;
use GP247\Shop\Tests\Feature\AdminShell\Support\FakeCollectGateway;
use GP247\Shop\Tests\Feature\AdminShell\Support\PaymentRequestFixtures;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopProducts;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;

require_once __DIR__ . '/Support/FakePayPlugin.php';

/**
 * The page after placing an order says whether it is paid, stays readable, and lets the shopper
 * pay the very order that was left unpaid.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-LW-order-result-page
 * @aidlc-adr storefront_order-result-and-pay-again
 */
class OrderResultPageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithFrontStore;
    use MakesShopProducts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFrontStore();
        FakePay::$opened = [];
        FakePay::$down = false;
        trait_exists(PaymentRequestFixtures::class); // same file as the fake gateway driver
        config(['gp247-config.payment.gateways' => ['ZzPayPlugin' => ['label' => 'ZZ', 'capabilities' => ['collect'], 'driver' => FakeCollectGateway::class]]
            + (array) config('gp247-config.payment.gateways', [])]);
        $this->switchPlugin('1');
    }

    protected function tearDown(): void
    {
        $this->tearDownFrontStore();
        parent::tearDown();
        AdminConfig::forgetMemo();
    }

    private function switchPlugin(string $value): void
    {
        foreach ([(string) GP247_STORE_ID_GLOBAL, (string) $this->storeId()] as $store) {
            AdminConfig::updateOrCreate(['key' => 'ZzPayPlugin', 'store_id' => $store], ['group' => 'Plugins', 'code' => 'Payment', 'value' => $value, 'sort' => 0, 'detail' => '']);
        }
        AdminConfig::forgetMemo();
    }

    /** @param array<string, mixed> $values */
    private function order(array $values = []): ShopOrder
    {
        return ShopOrder::create($values + [
            'customer_id' => 0, 'currency' => 'USD', 'exchange_rate' => 1, 'email' => 'zz-' . uniqid() . '@example.com', 'first_name' => 'ZZ',
            'status' => ShopOrderStatus::NEW, 'payment_status' => 1, 'shipping_status' => 1, 'subtotal' => 10, 'tax' => 0, 'shipping' => 0, 'other_fee' => 0,
            'total' => 10, 'balance' => 10, 'received' => 0, 'payment_method' => 'ZzPayPlugin', 'store_id' => $this->storeId(),
        ]);
    }

    /** Session of a shopper who went to the gateway and pressed Back. */
    private function leftAtGateway(ShopOrder $order): array
    {
        return ['orderID' => $order->id, OrderResult::SESSION_KEY => ['id' => (string) $order->id, 'completed' => false]];
    }

    private function resultPage()
    {
        return $this->get(gp247_route_front('order.success'));
    }

    public function test_placing_the_same_order_again_after_back_shows_it_is_unpaid_with_a_pay_button(): void
    {
        $token = 'zz-token-' . uniqid();
        $order = $this->order(['checkout_token' => $token]);
        $line = ['rowId' => 'zz', 'id' => (string) $this->makeProduct('ZZ Result')->id, 'name' => 'ZZ', 'qty' => 1, 'options' => [], 'storeId' => (string) $this->storeId()];

        $this->withSession(['checkoutToken' => $token, 'dataCheckout' => [$line], 'storeCheckout' => $this->storeId()])
            ->post(route('order.add'), ['_token' => csrf_token()])->assertRedirect(gp247_route_front('order.success'));

        $this->assertSame(1, ShopOrder::where('checkout_token', $token)->count());
        $this->resultPage()->assertOk()->assertSee('data-state="unpaid"', false)->assertSee('storefront-order-result-pay', false)
            ->assertDontSee(gp247_language_render('checkout.order_success_msg'));
        $this->assertSame($order->id, session('orderID'), 'the gateway of another tab still finds its order');
    }

    public function test_pay_now_opens_the_gateway_for_that_order(): void
    {
        $order = $this->order();

        $this->withSession($this->leftAtGateway($order))->post(gp247_route_front('order.pay'), ['_token' => csrf_token()])
            ->assertRedirect('https://pay.example.test/' . $order->id);

        $this->assertSame([(string) $order->id], FakePay::$opened);
        $this->assertSame('ZzPayPlugin', session('paymentMethod'));
        $this->assertSame($order->id, session('orderID'));
    }

    public function test_paying_an_earlier_order_never_mixes_with_the_checkout_started_since(): void
    {
        $order = $this->order();

        $this->withSession([OrderResult::SESSION_KEY => ['id' => (string) $order->id, 'completed' => false],
            'dataCheckout' => [['rowId' => 'zz-new', 'id' => 'zz', 'name' => 'ZZ', 'qty' => 1]], 'totalMethod' => ['ZzCoupon' => 'NEW'], 'checkoutToken' => 'zz-new'])
            ->post(gp247_route_front('order.pay'), ['_token' => csrf_token()])->assertRedirect('https://pay.example.test/' . $order->id);

        $this->assertFalse(session()->has('dataCheckout'));
        $this->assertFalse(session()->has('totalMethod'));
        $this->assertSame($order->id, session('orderID'));
    }

    public function test_a_gateway_that_does_not_open_keeps_the_order_payable(): void
    {
        FakePay::$down = true;
        $order = $this->order();

        $this->withSession($this->leftAtGateway($order))->post(gp247_route_front('order.pay'), ['_token' => csrf_token()])
            ->assertRedirect(gp247_route_front('order.success'))->assertSessionHas('error');

        $this->assertSame(ShopOrderStatus::NEW, (int) $order->fresh()->status);
        $this->resultPage()->assertOk()->assertSee('storefront-order-result-pay', false);
    }

    public function test_giving_up_at_the_first_payment_still_cancels_the_order(): void
    {
        $order = $this->order();
        session($this->leftAtGateway($order));

        app(\GP247\Shop\Controllers\ShopCartController::class)->cancelOrder();

        $this->assertSame(ShopOrderStatus::CANCELED, (int) $order->fresh()->status);
    }

    public function test_no_order_that_must_not_be_charged_can_be_paid_from_the_page(): void
    {
        $refused = [
            'cancelled'      => $this->order(['status' => ShopOrderStatus::CANCELED]),
            'done'           => $this->order(['status' => ShopOrderStatus::DONE]),
            'paid'           => $this->order(['received' => 10, 'balance' => 0]),
            'partly paid'    => $this->order(['received' => 4, 'balance' => 6]),
            'cash'           => $this->order(['payment_method' => 'ZzCash']),
            'nothing to pay' => $this->order(['total' => 0, 'balance' => 0]),
        ];
        foreach ($refused as $case => $order) {
            $this->withSession($this->leftAtGateway($order))->post(gp247_route_front('order.pay'), ['_token' => csrf_token()])
                ->assertRedirect(gp247_route_front('order.success'));
            $this->resultPage()->assertOk()->assertDontSee('storefront-order-result-pay', false);
            $this->assertSame([], FakePay::$opened, $case);
        }

        $order = $this->order();
        $this->switchPlugin('0');
        $this->withSession($this->leftAtGateway($order))->post(gp247_route_front('order.pay'), ['_token' => csrf_token()]);
        $this->assertSame([], FakePay::$opened, 'plugin switched off');
    }

    public function test_an_order_of_another_browser_cannot_be_opened_or_paid(): void
    {
        $order = $this->order();

        $this->resultPage()->assertRedirect(gp247_route_front('front.home'));
        $this->post(gp247_route_front('order.pay'), ['_token' => csrf_token(), 'orderID' => $order->id, 'id' => $order->id]);
        $this->assertSame([], FakePay::$opened);
    }

    public function test_back_from_the_gateway_with_money_on_its_way_never_asks_to_pay_twice(): void
    {
        $order = $this->order();
        $done = [OrderResult::SESSION_KEY => ['id' => (string) $order->id, 'completed' => true]];

        $this->withSession($done)->get(gp247_route_front('order.success'))->assertOk()
            ->assertSee('data-state="confirming"', false)->assertDontSee('storefront-order-result-pay', false);

        $order->recordPayment(10, 'ZzPayPlugin', 'zz-' . $order->id);
        $this->resultPage()->assertOk()->assertSee('data-state="paid"', false);
    }

    public function test_the_result_page_survives_a_reload_with_number_amount_and_state(): void
    {
        $order = $this->order(['payment_method' => 'ZzCash', 'total' => 1234.5, 'balance' => 1234.5]);

        $this->withSession(['orderID' => $order->id, OrderResult::SESSION_KEY => ['id' => (string) $order->id, 'completed' => true]]);
        foreach ([1, 2, 3] as $visit) {
            $this->resultPage()->assertOk()->assertSee('data-state="offline"', false)->assertSee((string) $order->id)
                ->assertSee(gp247_currency_render_symbol(1234.5, 'USD'))->assertSee(gp247_language_render('checkout.order_success_msg'));
            session()->forget('orderID');
        }
        $this->assertFalse(session()->has('orderID'));
    }

    public function test_looking_at_the_cart_while_the_gateway_is_open_does_not_lose_the_order(): void
    {
        $order = $this->order();

        $this->withSession($this->leftAtGateway($order) + ['paymentMethod' => 'ZzPayPlugin', 'checkoutToken' => 'zz'])->get(gp247_route_front('cart'))->assertOk();
        $this->assertSame($order->id, session('orderID'));
        $this->assertSame('ZzPayPlugin', session('paymentMethod'));

        $order->recordPayment(10, 'ZzPayPlugin', 'zz-' . $order->id);
        $this->get(gp247_route_front('cart'))->assertOk();
        $this->assertFalse(session()->has('orderID'), 'nothing left to pay: the cart starts afresh');
    }
}
