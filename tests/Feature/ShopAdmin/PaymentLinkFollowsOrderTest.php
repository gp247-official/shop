<?php

namespace GP247\Shop\Tests\Feature\ShopAdmin;

use GP247\Core\Models\AdminNotice;
use GP247\Shop\Models\ShopOrder;
use GP247\Shop\Models\ShopOrderStatus;
use GP247\Shop\Models\ShopPaymentStatus;
use GP247\Shop\Payment\Models\PaymentMovement;
use GP247\Shop\Payment\Models\PaymentRequest;
use GP247\Shop\Payment\PaymentRequestService;
use GP247\Shop\Tests\Feature\AdminShell\Support\FakeCollectGateway;
use GP247\Shop\Tests\Feature\AdminShell\Support\PaymentRequestFixtures;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopOrders;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;

/**
 * A payment link stops taking money when its order no longer needs it, an order is not
 * deleted while money may be on its way, and money that arrives anyway is kept and announced.
 *
 * @aidlc-unit payment-request
 * @aidlc-story US-payment-request-public-pay-link
 * @aidlc-story US-payment-request-public-pay-page
 * @aidlc-story US-payment-request-admin-screen
 * @aidlc-story US-payment-request-gateway-refund
 * @aidlc-story US-payment-request-movement-ledger
 * @aidlc-story US-payment-request-confirmed-money
 * @aidlc-story US-SADM-order-delete-money-guard
 * @aidlc-story US-SADM-payment-status-float-tolerance
 */
class PaymentLinkFollowsOrderTest extends TestCase
{
    use DatabaseTransactions;
    use MakesShopOrders;
    use PaymentRequestFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPaymentRequest();
        $this->bootPublicLink();
    }

    private function service(): PaymentRequestService
    {
        return app(PaymentRequestService::class);
    }

    private function order(array $overrides = []): ShopOrder
    {
        return ShopOrder::find($this->makeOrder(array_merge(['subtotal' => 100, 'total' => 100, 'balance' => 100], $overrides))->id);
    }

    private function link(ShopOrder $order, float $amount = 100): PaymentRequest
    {
        return $this->service()->create([
            'direction' => 'in', 'purpose' => 'order.balance', 'amount' => $amount, 'currency' => $order->currency,
            'subject_type' => 'shop_order', 'subject_id' => (string) $order->id, 'store_id' => (string) $order->store_id,
        ]);
    }

    /** @return array<string, mixed> */
    private function gatewayMoney(float $amount, string $ref): array
    {
        return ['type' => PaymentMovement::TYPE_COLLECT, 'amount' => $amount, 'gateway' => 'test.fakepay', 'gateway_ref' => $ref, 'confirmed' => true];
    }

    private function notices(ShopOrder $order): int
    {
        return AdminNotice::where('type', 'Order')->where('type_id', (string) $order->id)->distinct()->count('content');
    }

    // --- The link follows the order -----------------------------------------

    public function test_cancelling_the_order_closes_its_unpaid_links(): void
    {
        $order = $this->order();
        $request = $this->link($order);

        $order->changeStatus(ShopOrderStatus::CANCELED);

        $this->assertTrue($request->fresh()->isCancelled());
        $this->assertFalse($this->service()->isPayable($request->fresh()));
    }

    public function test_an_order_paid_in_full_closes_its_other_links_and_keeps_the_one_that_holds_money(): void
    {
        $order = $this->order();
        $first = $this->link($order, 100);
        $second = $this->link($order, 100);

        $this->service()->recordMovement($first, $this->gatewayMoney(100, 'zz-full-' . $order->id));

        $this->assertTrue($first->fresh()->isSettled());
        $this->assertTrue($second->fresh()->isCancelled());
    }

    public function test_a_link_asking_for_more_than_the_order_still_owes_takes_no_money(): void
    {
        $order = $this->order();
        $request = $this->link($order, 100);
        $order->recordPayment(60, null, null, null, 'by hand');

        $this->assertFalse($this->service()->isPayable($request->fresh()));
        $this->expectException(\DomainException::class);
        $this->service()->startCollect($request->fresh(), 'test.fakepay');
    }

    public function test_a_link_for_part_of_what_is_owed_still_works(): void
    {
        $order = $this->order();
        $request = $this->link($order, 40);
        $order->recordPayment(60, null, null, null, 'by hand');

        $this->assertTrue($this->service()->isPayable($request->fresh()));
    }

    public function test_an_owner_that_says_nothing_keeps_its_links_payable(): void
    {
        $request = $this->service()->create(['direction' => 'in', 'purpose' => 'test.recording', 'amount' => 10, 'currency' => 'USD', 'store_id' => (string) $this->storeId()]);

        $this->assertTrue($this->service()->isPayable($request));
    }

    // --- Money that arrives anyway --------------------------------------------

    public function test_gateway_money_for_a_cancelled_order_is_kept_and_announced_once(): void
    {
        $order = $this->order();
        $request = $this->link($order);
        $order->changeStatus(ShopOrderStatus::CANCELED);

        $this->service()->recordMovement($request->fresh(), $this->gatewayMoney(100, 'zz-late-' . $order->id));
        $this->service()->recordMovement($request->fresh(), $this->gatewayMoney(100, 'zz-late-' . $order->id));

        $this->assertEqualsWithDelta(100, (float) $order->fresh()->received, 0.001);
        $this->assertSame(1, $this->notices($order));
    }

    public function test_a_second_payment_that_overpays_the_order_is_announced(): void
    {
        $order = $this->order();
        $order->recordPayment(100, 'GatewayA', 'zz-a-' . $order->id);
        $this->assertSame(0, $this->notices($order), 'a payment in full is no news');

        $order->recordPayment(100, 'GatewayB', 'zz-b-' . $order->id);

        $this->assertEqualsWithDelta(200, (float) $order->fresh()->received, 0.001);
        $this->assertSame(1, $this->notices($order));
    }

    public function test_a_gateway_reference_used_by_another_request_is_not_lost_silently(): void
    {
        $first = $this->order();
        $second = $this->order();
        $ref = 'zz-same-' . uniqid();
        $this->service()->recordMovement($this->link($first), $this->gatewayMoney(100, $ref));
        $other = $this->link($second);

        $this->service()->recordMovement($other, $this->gatewayMoney(100, $ref));

        $this->assertSame(1, AdminNotice::where('type', 'PaymentRequest')->where('type_id', (string) $other->id)->distinct()->count('content'));
    }

    // --- Refund and edit ------------------------------------------------------

    public function test_two_refunds_of_the_same_payment_never_run_together(): void
    {
        $order = $this->order();
        $request = $this->link($order);
        $paid = $this->service()->recordMovement($request, $this->gatewayMoney(100, 'zz-ref-' . $order->id));
        $running = Cache::lock(PaymentRequestService::refundLockKey('test.fakepay', (string) $paid->gateway_ref), 60);
        $this->assertTrue($running->get());

        try {
            $this->service()->refundViaGateway($request->fresh(), $paid, 30);
            $this->fail('a second refund started while the first was running');
        } catch (\DomainException) {
            $this->assertSame([], FakeCollectGateway::$refundCalls, 'the gateway is not called');
        } finally {
            $running->release();
        }

        $this->service()->refundViaGateway($request->fresh(), $paid, 30);
        $this->assertCount(1, FakeCollectGateway::$refundCalls);
    }

    public function test_a_request_that_holds_money_stays_with_its_order(): void
    {
        $order = $this->order();
        $other = $this->order();
        $request = $this->link($order, 100);
        $this->service()->recordMovement($request, $this->gatewayMoney(40, 'zz-part-' . $order->id));

        $this->service()->update($request->fresh(), ['description' => 'note', 'purpose' => 'order.balance', 'subject_type' => 'shop_order', 'subject_id' => (string) $order->id]);
        $this->assertSame('note', $request->fresh()->description);

        foreach ([['subject_id' => (string) $other->id], ['purpose' => 'free']] as $change) {
            try {
                $this->service()->update($request->fresh(), $change);
                $this->fail('changed: ' . json_encode($change));
            } catch (\LogicException) {
                $this->assertSame((string) $order->id, $request->fresh()->subject_id);
            }
        }
    }

    // --- Deleting an order ----------------------------------------------------

    public function test_an_order_with_an_open_link_cannot_be_deleted(): void
    {
        $order = $this->order();
        $request = $this->link($order);

        $this->assertSame('has_payment_request', $order->fresh()->deleteBlockReason());
        $this->assertFalse((bool) $order->fresh()->delete());

        $this->service()->cancel($request);
        $this->assertNull($order->fresh()->deleteBlockReason());
    }

    public function test_an_unpaid_order_sent_to_a_gateway_today_cannot_be_deleted_yet(): void
    {
        $order = $this->order(['payment_method' => 'test.fakepay']);
        $this->assertSame('payment_pending', $order->deleteBlockReason());

        ShopOrder::where('id', $order->id)->update(['created_at' => now()->subHours(25)]);
        $this->assertNull($order->fresh()->deleteBlockReason());
        $this->assertNull($this->order(['payment_method' => 'CashOnDelivery'])->deleteBlockReason(), 'paid by hand');
    }

    // --- Paid in full, in the currency of the order ---------------------------

    public function test_a_payment_in_whole_units_settles_an_order_with_a_rounding_remainder(): void
    {
        $this->assertSame(ShopPaymentStatus::PAID, ShopPaymentStatus::deriveFrom(13333, -0.4, 'VND'));
        $this->assertSame(ShopPaymentStatus::PAID, ShopPaymentStatus::deriveFrom(13332, 0.4, 'VND'));
        $this->assertSame(ShopPaymentStatus::PARTIAL, ShopPaymentStatus::deriveFrom(13331, 1.4, 'VND'));
        $this->assertSame(ShopPaymentStatus::REFUND, ShopPaymentStatus::deriveFrom(13334, -1.4, 'VND'));
        $this->assertSame(ShopPaymentStatus::PARTIAL, ShopPaymentStatus::deriveFrom(99.6, 0.4, 'USD'));

        config(['gp247-config.payment.currencies' => fn () => ['VND' => 0, 'USD' => 2]]);
        $order = $this->order(['currency' => 'VND', 'total' => 13332.6, 'balance' => 13332.6]);
        $order->recordPayment(13333, 'GatewayA', 'zz-vnd-' . $order->id);
        $this->assertSame(ShopPaymentStatus::PAID, (int) $order->fresh()->payment_status);
        $this->assertSame(0, $this->notices($order), 'a rounding remainder is not an overpayment');
    }
}
