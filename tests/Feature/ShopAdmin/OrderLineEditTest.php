<?php

namespace GP247\Shop\Tests\Feature\ShopAdmin;

use GP247\Core\Testing\InteractsWithAdminUser;
use GP247\Shop\Admin\Livewire\OrderManager;
use GP247\Shop\Models\ShopOrder;
use GP247\Shop\Models\ShopOrderDetail;
use GP247\Shop\Models\ShopOrderStatus;
use GP247\Shop\Models\ShopOrderTotal;
use GP247\Shop\Models\ShopOrderTransaction;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Models\ShopProductBuild;
use GP247\Shop\Shipping\Models\ShopShipment;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\ConfiguresStockPolicy;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopOrders;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;

/**
 * Editing a saved order: the tax percent of a line survives a new quantity or price, every
 * edit is saved whole or not at all, and goods move once.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-order-discount-pre-tax
 * @aidlc-story US-SADM-order-stock-parity
 * @aidlc-story US-SADM-order-cancel-restock
 * @aidlc-story US-SADM-order-payment-ledger
 * @aidlc-story US-SADM-order-delete-money-guard
 * @aidlc-story US-CMP-atomic-stock-movement
 */
class OrderLineEditTest extends TestCase
{
    use ConfiguresStockPolicy;
    use DatabaseTransactions;
    use InteractsWithAdminUser;
    use MakesShopOrders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setProductStock(true);
        $this->setBuyOutOfStock(false);
    }

    private function screen(ShopOrder $order)
    {
        $this->asUser(slugs: ['admin_order']);

        return Livewire::test(OrderManager::class, ['id' => (string) $order->id]);
    }

    /**
     * @param array<string, mixed> $line
     * @return array{0: ShopOrder, 1: ShopOrderDetail, 2: ShopProduct}
     */
    private function orderWithLine(array $line = [], array $order = [], array $product = []): array
    {
        $product = $this->makeProduct(array_merge(['stock' => 100, 'sold' => 0], $product));
        $order = $this->makeOrder($order);
        $detail = $this->makeOrderItem($order, array_merge([
            'product_id' => $product->id, 'qty' => 1, 'price' => 100, 'total_price' => 100, 'tax' => 8.38, 'tax_rate' => 8.375,
        ], $line));

        return [$order, $detail, $product];
    }

    // --- Tax percent --------------------------------------------------------

    public function test_a_new_quantity_keeps_the_tax_percent(): void
    {
        [$order, $detail] = $this->orderWithLine();

        $this->screen($order)->call('editItem', (string) $detail->id)->set('itemForm.qty', 2)->call('saveItem')->assertHasNoErrors();

        $detail->refresh();
        $this->assertEqualsWithDelta(8.375, (float) $detail->tax_rate, 0.00001);
        $this->assertEqualsWithDelta(16.75, (float) $detail->tax, 0.001);
        $this->assertEqualsWithDelta(216.75, (float) $order->fresh()->total, 0.001);
    }

    public function test_a_new_price_keeps_the_tax_percent(): void
    {
        [$order, $detail] = $this->orderWithLine();

        $this->screen($order)->call('editItem', (string) $detail->id)->set('itemForm.price', 200)->call('saveItem')->assertHasNoErrors();

        $this->assertEqualsWithDelta(8.375, (float) $detail->fresh()->tax_rate, 0.00001);
        $this->assertEqualsWithDelta(16.75, (float) $detail->fresh()->tax, 0.001);
    }

    public function test_the_tax_on_the_form_follows_the_quantity_until_it_is_typed(): void
    {
        [$order, $detail] = $this->orderWithLine(['tax' => 10, 'tax_rate' => 10]);

        $this->screen($order)->call('editItem', (string) $detail->id)
            ->set('itemForm.qty', 3)->assertSet('itemForm.tax', 30.0)
            ->set('itemForm.tax', 12)
            ->set('itemForm.qty', 2)->assertSet('itemForm.tax', 12);
    }

    public function test_a_typed_tax_amount_sets_a_new_percent_with_four_decimals(): void
    {
        [$order, $detail] = $this->orderWithLine();

        $this->screen($order)->call('editItem', (string) $detail->id)
            ->set('itemForm.qty', 3)->set('itemForm.tax', 25)->call('saveItem')->assertHasNoErrors();

        $this->assertEqualsWithDelta(8.3333, (float) $detail->fresh()->tax_rate, 0.00001);
        $this->assertEqualsWithDelta(25, (float) $detail->fresh()->tax, 0.001);
    }

    public function test_a_line_written_before_the_percent_column_keeps_its_percent(): void
    {
        [$order, $detail] = $this->orderWithLine(['tax' => 10, 'tax_rate' => 0]);

        $this->screen($order)->call('editItem', (string) $detail->id)->set('itemForm.qty', 2)->call('saveItem')->assertHasNoErrors();

        $this->assertEqualsWithDelta(20, (float) $detail->fresh()->tax, 0.001);
    }

    // --- Whole or not at all ------------------------------------------------

    /** @return array{0: ShopProduct, 1: ShopProduct} A build whose second component has no stock. */
    private function buildWithMissingPart(): array
    {
        $build = $this->makeProduct(['kind' => GP247_PRODUCT_BUILD, 'stock' => 50]);
        $first = $this->makeProduct(['stock' => 50]);
        $short = $this->makeProduct(['stock' => 0]);
        foreach ([$first, $short] as $part) {
            ShopProductBuild::insert(['build_id' => $build->id, 'product_id' => $part->id, 'quantity' => 1]);
        }

        return [$build, $first];
    }

    public function test_a_build_with_a_missing_part_moves_no_stock_at_all(): void
    {
        [$build, $first] = $this->buildWithMissingPart();

        $this->assertFalse(ShopProduct::updateStock($build->id, 1));

        $this->assertEqualsWithDelta(50, (float) $build->fresh()->stock, 0.0001);
        $this->assertEqualsWithDelta(50, (float) $first->fresh()->stock, 0.0001);
    }

    public function test_a_line_that_cannot_be_taken_from_stock_is_not_added(): void
    {
        [$build] = $this->buildWithMissingPart();
        [$order] = $this->orderWithLine();

        $this->screen($order)->set('itemForm.product_id', (string) $build->id)
            ->set('itemForm.qty', 1)->set('itemForm.price', 10)->call('saveItem');

        $this->assertSame(1, ShopOrderDetail::where('order_id', $order->id)->count());
        $this->assertEqualsWithDelta(50, (float) $build->fresh()->stock, 0.0001);
    }

    public function test_an_edit_whose_totals_cannot_be_saved_is_undone_and_said(): void
    {
        [$order, $detail, $product] = $this->orderWithLine();
        $fail = true;
        ShopOrderTotal::saving(function () use (&$fail): void {
            if ($fail) {
                throw new \LogicException('injected');
            }
        });

        try {
            $this->screen($order)->call('editItem', (string) $detail->id)->set('itemForm.qty', 5)->call('saveItem')
                ->assertDispatched('notify', fn ($name, $params) => ($params['type'] ?? '') === 'error');
        } finally {
            $fail = false;
        }

        $this->assertEqualsWithDelta(1, (float) $detail->fresh()->qty, 0.0001);
        $this->assertEqualsWithDelta(100, (float) $product->fresh()->stock, 0.0001);
    }

    public function test_an_order_without_total_rows_still_gets_its_figures(): void
    {
        [$order, $detail] = $this->orderWithLine(['tax' => 0, 'tax_rate' => 0]);
        ShopOrderTotal::where('order_id', $order->id)->delete();

        $this->screen($order)->call('editItem', (string) $detail->id)->set('itemForm.qty', 2)->call('saveItem')->assertHasNoErrors();

        $this->assertEqualsWithDelta(200, (float) $order->fresh()->total, 0.001);
    }

    // --- Goods move once ----------------------------------------------------

    public function test_two_people_cancelling_at_the_same_time_return_the_goods_once(): void
    {
        [$order, , $product] = $this->orderWithLine(['qty' => 2, 'total_price' => 200]);
        $first = ShopOrder::find($order->id);
        $second = ShopOrder::find($order->id);

        $first->changeStatus(ShopOrderStatus::CANCELED);
        $second->changeStatus(ShopOrderStatus::CANCELED);

        $this->assertEqualsWithDelta(102, (float) $product->fresh()->stock, 0.0001);
        $this->assertSame(1, $order->history()->where('order_status_id', ShopOrderStatus::CANCELED)->count());
    }

    public function test_lines_of_an_imported_order_never_move_stock(): void
    {
        [$order, $detail, $product] = $this->orderWithLine(['qty' => 5, 'total_price' => 500], ['stock_returned_at' => gp247_time_now()]);
        $screen = $this->screen($order);

        $screen->call('editItem', (string) $detail->id)->set('itemForm.qty', 2)->call('saveItem')->assertHasNoErrors();
        $this->assertEqualsWithDelta(100, (float) $product->fresh()->stock, 0.0001, 'edit');

        $screen->set('itemForm.product_id', (string) $product->id)->set('itemForm.qty', 1)->set('itemForm.price', 10)->call('saveItem')->assertHasNoErrors();
        $this->assertSame(2, ShopOrderDetail::where('order_id', $order->id)->count());
        $this->assertEqualsWithDelta(100, (float) $product->fresh()->stock, 0.0001, 'add');

        $screen->call('deleteItem', (string) $detail->id);
        $this->assertSame(1, ShopOrderDetail::where('order_id', $order->id)->count());
        $this->assertEqualsWithDelta(100, (float) $product->fresh()->stock, 0.0001, 'delete');
    }

    public function test_the_sold_counter_never_goes_below_zero(): void
    {
        $product = $this->makeProduct(['stock' => 10, 'sold' => 1]);

        ShopProduct::updateStock($product->id, -3);

        $this->assertEqualsWithDelta(13, (float) $product->fresh()->stock, 0.0001);
        $this->assertEqualsWithDelta(0, (float) $product->fresh()->sold, 0.0001);
    }

    // --- Money and deletion -------------------------------------------------

    public function test_a_refund_typed_by_hand_cannot_exceed_what_was_received(): void
    {
        [$order] = $this->orderWithLine([], ['total' => 300]);
        $order->recordPayment(100, 'Cash');
        $screen = $this->screen($order);

        $screen->call('recordRefund', 1000);
        $this->assertEqualsWithDelta(100, (float) $order->fresh()->received, 0.001);

        $screen->call('recordRefund', 100);
        $this->assertEqualsWithDelta(0, (float) $order->fresh()->received, 0.001);
    }

    public function test_a_refund_reported_by_a_gateway_is_always_recorded(): void
    {
        [$order] = $this->orderWithLine([], ['total' => 300]);

        $this->assertNotNull($order->recordRefund(50, 'Gateway', 'ZZ-REF-' . uniqid()));

        $this->assertSame(1, ShopOrderTransaction::where('order_id', $order->id)->count());
    }

    public function test_an_order_with_a_shipment_that_is_not_cancelled_cannot_be_deleted(): void
    {
        [$order, , $product] = $this->orderWithLine();
        $shipment = ShopShipment::create([
            'order_id' => $order->id, 'store_id' => (string) $order->store_id, 'plugin_key' => 'manual',
            'tracking_number' => 'ZZ1', 'status' => 'pending', 'currency' => 'USD',
        ]);

        $this->assertSame('has_shipment', $order->fresh()->deleteBlockReason());
        $this->assertFalse((bool) $order->fresh()->delete());
        $this->assertEqualsWithDelta(100, (float) $product->fresh()->stock, 0.0001);

        $shipment->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        $this->assertNull($order->fresh()->deleteBlockReason());
    }
}
