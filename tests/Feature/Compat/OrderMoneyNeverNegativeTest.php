<?php

namespace GP247\Shop\Tests\Feature\Compat;

use GP247\Shop\Models\ShopOrderTotal;
use GP247\Shop\Tests\TestCase;

/**
 * Order money never goes below zero: not on a line, not on the order.
 *
 * Two edge cases slipped past the existing caps. The rounding remainder of a discount
 * split lands on the last line, and a small last line could receive a negative share
 * (or more than its own amount), so that line was taxed on a negative base. And the
 * storefront totals capped the discount only when splitting it for tax, then still
 * subtracted the full discount, so a coupon bigger than the basket showed a negative
 * total at checkout.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-002
 * @aidlc-adr shop-admin_order-discount-pre-tax
 */
class OrderMoneyNeverNegativeTest extends TestCase
{
    /**
     * Assert every share lies in [0, its line] and the shares add up to the applied discount.
     *
     * @param array<int, float> $lines    Line totals.
     * @param float             $discount Requested discount.
     * @param array<int, float> $shares   Result of gp247_allocate_discount().
     * @return void
     */
    private function assertSharesWithinLines(array $lines, float $discount, array $shares): void
    {
        $this->assertCount(count($lines), $shares);
        $applied = min(max(0.0, $discount), max(0.0, array_sum($lines)));
        foreach ($shares as $index => $share) {
            $this->assertGreaterThanOrEqual(0.0, $share, 'share ' . $index . ' of ' . json_encode($lines) . ' is negative');
            $this->assertLessThanOrEqual(
                round((float) $lines[$index], 2) + 1e-9,
                $share,
                'share ' . $index . ' of ' . json_encode($lines) . ' is larger than its line'
            );
        }
        $this->assertEqualsWithDelta($applied, array_sum($shares), 0.0001, 'shares must add up to the applied discount');
    }

    public function test_a_tiny_last_line_never_receives_a_negative_discount_share(): void
    {
        $shares = gp247_allocate_discount([1, 1, 1, 0.01], 0.50);

        $this->assertSame([0.17, 0.17, 0.16, 0.0], $shares);
    }

    public function test_no_line_receives_more_discount_than_its_own_amount(): void
    {
        $shares = gp247_allocate_discount([0.04, 0.04, 0.04, 0.01], 0.11);

        $this->assertSame([0.03, 0.03, 0.04, 0.01], $shares);
    }

    public function test_every_share_stays_within_its_line_and_the_shares_add_up_to_the_applied_discount(): void
    {
        $cases = [
            [[1, 1, 1, 0.01], 0.50],
            [[0.04, 0.04, 0.04, 0.01], 0.11],
            [[0.01, 0.01, 0.01, 0.01], 0.02],
            [[5, 5, 5, 5, 5, 0.01], 0.07],
            [[0.03, 0.03, 0.03, 0.03, 0.01], 0.12],
            [[10, 10, 10], 10.00],
            [[999.99, 0.01], 123.45],
            [[1980, 3960, 600], 500],
            [[20, 5], 40],
        ];

        foreach ($cases as [$lines, $discount]) {
            $this->assertSharesWithinLines($lines, (float) $discount, gp247_allocate_discount($lines, $discount));
        }
    }

    public function test_a_discount_larger_than_the_goods_never_makes_the_order_total_negative(): void
    {
        $result = ShopOrderTotal::computeTotals(
            [['subtotal' => 20.00, 'rate' => 10]],
            [['code' => 'discount', 'value' => 25.00]]
        );

        $this->assertEqualsWithDelta(20.00, $result['subtotal'], 1e-9);
        $this->assertEqualsWithDelta(0.00, $result['tax'], 1e-9);
        $this->assertEqualsWithDelta(0.00, $result['total'], 1e-9);
    }

    public function test_shipping_is_still_charged_when_the_discount_covers_all_the_goods(): void
    {
        $result = ShopOrderTotal::computeTotals(
            [['subtotal' => 20.00, 'rate' => 10]],
            [['code' => 'discount', 'value' => 25.00], ['code' => 'shipping', 'value' => 5.00]]
        );

        $this->assertEqualsWithDelta(5.00, $result['total'], 1e-9);
    }

    public function test_the_discount_row_shows_the_amount_actually_applied(): void
    {
        $result = ShopOrderTotal::computeTotals(
            [['subtotal' => 20.00, 'rate' => 0], ['subtotal' => 10.00, 'rate' => 0]],
            [['code' => 'discount', 'value' => 25.00], ['code' => 'discount', 'value' => 10.00]]
        );

        $discounts = array_values(array_filter($result['rows'], fn ($row) => $row['code'] === 'discount'));
        $this->assertEqualsWithDelta(25.00, (float) $discounts[0]['value'], 1e-9);
        $this->assertEqualsWithDelta(5.00, (float) $discounts[1]['value'], 1e-9);
        $this->assertEqualsWithDelta(0.00, $result['total'], 1e-9);
    }

    public function test_an_ordinary_basket_totals_exactly_as_before(): void
    {
        $result = ShopOrderTotal::computeTotals(
            [['subtotal' => 100.00, 'rate' => 10], ['subtotal' => 50.00, 'rate' => 8]],
            [['code' => 'discount', 'value' => 15.00], ['code' => 'shipping', 'value' => 7.00], ['code' => 'received', 'value' => 50.00]]
        );

        $this->assertEqualsWithDelta(150.00, $result['subtotal'], 1e-9);
        $this->assertEqualsWithDelta(12.60, $result['tax'], 1e-9);
        $this->assertEqualsWithDelta(154.60, $result['total'], 1e-9);
    }

    public function test_the_storefront_totals_never_go_negative(): void
    {
        session()->forget('dataCheckout');

        $rows = ShopOrderTotal::processDataTotal([
            ['title' => 'Coupon', 'code' => 'discount', 'value' => 10.00, 'text' => '', 'sort' => ShopOrderTotal::POSITION_TOTAL_METHOD],
            ['title' => 'Shipping', 'code' => 'shipping', 'value' => 5.00, 'text' => '', 'sort' => ShopOrderTotal::POSITION_SHIPPING_METHOD],
        ]);

        $byCode = [];
        foreach ($rows as $row) {
            $byCode[$row['code']] = (float) $row['value'];
        }
        $this->assertEqualsWithDelta(0.00, $byCode['discount'], 1e-9);
        $this->assertEqualsWithDelta(5.00, $byCode['total'], 1e-9);
    }
}
