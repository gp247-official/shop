<?php

namespace GP247\Shop\Tests\Feature\Storefront;

use GP247\Front\Testing\InteractsWithFrontStore;
use GP247\Shop\Models\ShopCustomer;
use GP247\Shop\Models\ShopOrder;
use GP247\Shop\Models\ShopOrderTotal;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopProducts;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 * A customer reads every amount of their order, in the currency of that order.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-LW-customer-order-amounts
 */
class CustomerOrderAmountsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithFrontStore;
    use MakesShopProducts;

    private ShopCustomer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFrontStore();
        $this->customer = ShopCustomer::create(['first_name' => 'ZZ', 'email' => 'zz-' . uniqid() . '@example.test', 'password' => bcrypt('Secret-12345'),
            'status' => 1, 'store_id' => $this->storeId(), 'email_verified_at' => now()]);
        $this->actingAs($this->customer, 'customer');
    }

    protected function tearDown(): void
    {
        $this->tearDownFrontStore();
        parent::tearDown();
    }

    /** @param array<string, float> $lines */
    private function order(string $currency, array $lines, array $values = []): ShopOrder
    {
        $order = ShopOrder::create($values + ['customer_id' => $this->customer->id, 'currency' => $currency, 'exchange_rate' => 1, 'email' => $this->customer->email,
            'first_name' => 'ZZ', 'status' => 1, 'payment_status' => 1, 'shipping_status' => 1, 'store_id' => $this->storeId()]
            + $lines + ['balance' => $lines['total'], 'received' => 0]);
        $sort = 0;
        foreach ($lines as $code => $value) {
            ShopOrderTotal::create(['order_id' => $order->id, 'code' => $code, 'title' => 'ZZ ' . $code, 'value' => $value, 'text' => '', 'sort' => ++$sort]);
        }

        return $order;
    }

    public function test_the_order_page_shows_every_amount_in_the_currency_of_the_order(): void
    {
        session(['currency' => 'USD', 'totalMethod' => ['ZzCoupon' => 'CODE']]);
        $order = $this->order('VND', ['subtotal' => 1500000, 'tax' => 150000, 'shipping' => 30000, 'discount' => 80000, 'total' => 1600000], ['received' => 600000, 'balance' => 1000000]);

        $page = $this->get(gp247_route_front('customer.order_detail', ['id' => $order->id]))->assertOk();

        foreach (['subtotal' => 1500000, 'tax' => 150000, 'shipping' => 30000, 'discount' => -80000, 'total' => 1600000, 'received' => 600000, 'balance' => 1000000] as $code => $value) {
            $this->assertMatchesRegularExpression(
                '~order-amount-' . $code . '".*?' . preg_quote(e(gp247_currency_render_symbol($value, 'VND')), '~') . '.*?</tr>~s',
                $page->getContent(),
                $code
            );
        }
    }

    public function test_amounts_without_saved_lines_come_from_the_order_and_a_carrier_keeps_its_name(): void
    {
        $order = $this->order('USD', ['subtotal' => 10, 'tax' => 0, 'shipping' => 4, 'discount' => 0, 'total' => 14]);
        $byCode = array_column($order->load('orderTotal')->amountLines(), null, 'code');
        $this->assertSame('ZZ shipping', $byCode['shipping']['title']);
        $this->assertSame(gp247_language_render('order.totals.total'), $byCode['total']['title']);
        $this->assertArrayNotHasKey('discount', $byCode);

        ShopOrderTotal::where('order_id', $order->id)->delete();
        $byCode = array_column($order->load('orderTotal')->amountLines(), 'value', 'code');
        $this->assertSame(['subtotal' => 10.0, 'tax' => 0.0, 'shipping' => 4.0, 'total' => 14.0, 'balance' => 14.0], $byCode);
    }

    public function test_the_order_history_is_paged_newest_first_with_the_currency(): void
    {
        for ($i = 1; $i <= 21; $i++) {
            $order = $this->order($i % 2 ? 'VND' : 'USD', ['subtotal' => 1000 + $i, 'total' => 1000 + $i]);
            ShopOrder::where('id', $order->id)->update(['created_at' => now()->subDays(30 - $i)]);
        }

        $first = $this->get(gp247_route_front('customer.order_list'))->assertOk();
        $first->assertSee(e(gp247_currency_render_symbol(1021, 'VND')), false)->assertSee(e(gp247_currency_render_symbol(1020, 'USD')), false)
            ->assertDontSee(e(gp247_currency_render_symbol(1001, 'VND')), false);
        $this->get(gp247_route_front('customer.order_list') . '?page=2')->assertOk()->assertSee(e(gp247_currency_render_symbol(1001, 'VND')), false);
    }
}
