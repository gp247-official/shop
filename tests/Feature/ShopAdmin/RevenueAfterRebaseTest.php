<?php

namespace GP247\Shop\Tests\Feature\ShopAdmin;

use GP247\Shop\Admin\Models\AdminOrder;
use GP247\Shop\Models\ShopCurrency;
use GP247\Shop\Models\ShopOrder;
use GP247\Shop\Models\ShopOrderStatus;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopOrders;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 * After the base currency changes, the revenue charts read older orders in the new base
 * instead of adding two currencies together.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-revenue-semantics
 * @aidlc-story US-CMP-base-currency-explicit
 * @aidlc-adr shop-admin_revenue-semantics
 */
class RevenueAfterRebaseTest extends TestCase
{
    use DatabaseTransactions;
    use MakesShopOrders;

    private function currency(string $code, float $rate, int $base): void
    {
        ShopCurrency::create([
            'name' => 'ZZ ' . $code, 'code' => $code, 'symbol' => '$', 'exchange_rate' => $rate, 'precision' => 2,
            'symbol_first' => 0, 'thousands' => ',', 'status' => 1, 'sort' => 0, 'is_base' => $base,
        ]);
    }

    private function monthTotal(): float
    {
        return (float) collect(AdminOrder::getSumOrderTotalInMonth())->sum('total_amount');
    }

    private function placed(string $code, float $total, float $rate, string $at): void
    {
        $order = $this->makeOrder(['status' => ShopOrderStatus::DONE, 'currency' => $code, 'total' => $total, 'exchange_rate' => $rate]);
        ShopOrder::where('id', $order->id)->update(['created_at' => $at]);
    }

    public function test_orders_placed_before_the_change_are_counted_in_the_new_base(): void
    {
        ShopOrder::query()->update(['status' => ShopOrderStatus::CANCELED]);
        ShopCurrency::query()->update(['is_base' => 0]);
        ShopCurrency::resetStaticCache();
        $this->currency('ZBA', 1, 1);
        $this->currency('ZBB', 20000, 0);
        $this->placed('ZBA', 5, 1, now()->subDays(3)->toDateTimeString());
        $this->placed('ZBB', 40000, 20000, now()->subDays(3)->toDateTimeString());
        $this->assertEqualsWithDelta(7, $this->monthTotal(), 0.001, '5 + 2 in the first base');

        ShopCurrency::rebase('ZBB', 1 / 20000);
        $this->placed('ZBB', 60000, 1, now()->addSeconds(5)->toDateTimeString());

        $this->assertEqualsWithDelta(200000, $this->monthTotal(), 0.01, '(5 + 2) x 20000 + 60000 in the new base');
        $this->assertEqualsWithDelta(200000, (float) collect(AdminOrder::getSumOrderTotalInYear())->sum('total_amount'), 0.01);
    }

    public function test_the_order_itself_is_not_changed(): void
    {
        ShopCurrency::query()->update(['is_base' => 0]);
        ShopCurrency::resetStaticCache();
        $this->currency('ZBA', 1, 1);
        $this->currency('ZBB', 20000, 0);
        $order = $this->makeOrder(['currency' => 'ZBA', 'total' => 5, 'exchange_rate' => 1]);

        ShopCurrency::rebase('ZBB', 1 / 20000);

        $this->assertEqualsWithDelta(5, (float) $order->fresh()->total, 0.001);
        $this->assertEqualsWithDelta(1, (float) $order->fresh()->exchange_rate, 0.0001);
    }
}
