<?php

namespace GP247\Shop\Tests\Feature\Storefront;

use GP247\Core\Models\AdminConfig;
use GP247\Shop\Models\ShopCurrency;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopOrders;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;

/**
 * The order mail shows the figures of the order: its own currency, every component, and any
 * quantity.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-LW-order-mail-amounts
 */
class OrderMailAmountsTest extends TestCase
{
    use DatabaseTransactions;
    use MakesShopOrders;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['order_success_to_customer' => '1', 'order_success_to_admin' => '1', 'email_action_mode' => '1', 'email_action_queue' => '0'] as $key => $value) {
            foreach ([(string) GP247_STORE_ID_GLOBAL, (string) GP247_STORE_ID_ROOT] as $store) {
                AdminConfig::updateOrCreate(['key' => $key, 'store_id' => $store], ['group' => 'global', 'code' => 'email_action', 'value' => $value, 'sort' => 0]);
            }
        }
        AdminConfig::forgetMemo();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        AdminConfig::forgetMemo();
        ShopCurrency::resetStaticCache();
    }

    /** @return list<string> Bodies of the mails sent. */
    private function sent(array $order, array $line): array
    {
        ShopCurrency::updateOrCreate(['code' => 'ZVN'], ['name' => 'ZZ VN', 'symbol' => 'z', 'exchange_rate' => 25000, 'precision' => 0, 'symbol_first' => 0, 'thousands' => ',', 'status' => 1, 'sort' => 0]);
        ShopCurrency::resetStaticCache();
        ShopCurrency::setCode('ZVN');
        $model = $this->makeOrder(array_merge(['currency' => 'ZVN', 'exchange_rate' => 25000], $order));
        $this->makeOrderItem($model, $line);
        $transport = Mail::mailer()->getSymfonyTransport();
        $transport->flush();

        gp247_order_process_after_success((string) $model->id);

        return $transport->messages()->map(fn ($m) => (string) $m->getOriginalMessage()->getHtmlBody())->values()->all();
    }

    public function test_the_amounts_are_those_of_the_order_with_its_tax_and_other_fee(): void
    {
        $bodies = $this->sent(['subtotal' => 25000, 'tax' => 2500, 'other_fee' => 1300, 'shipping' => 700, 'total' => 29500], ['price' => 12500, 'qty' => 2, 'total_price' => 25000]);

        $this->assertCount(2, $bodies);
        foreach ($bodies as $body) {
            foreach (['12,500', '25,000', '2,500', '1,300', '29,500'] as $figure) {
                $this->assertStringContainsString($figure, $body);
            }
            $this->assertStringNotContainsString('625,000,000', $body, 'the rate is not applied twice');
        }
    }

    public function test_the_note_of_a_guest_goes_to_the_shop_only(): void
    {
        $line = ['price' => 25, 'qty' => 1, 'total_price' => 25];

        $guest = $this->sent(['subtotal' => 25, 'total' => 25, 'customer_id' => 0, 'comment' => 'ZZ visit my site'], $line);
        $this->assertCount(2, $guest);
        $this->assertStringContainsString('ZZ visit my site', $guest[0]);
        $this->assertStringNotContainsString('ZZ visit my site', $guest[1]);

        $member = $this->sent(['subtotal' => 25, 'total' => 25, 'customer_id' => 'CUS-zz', 'comment' => 'ZZ after 6pm'], $line);
        $this->assertStringContainsString('ZZ after 6pm', $member[1]);
    }

    public function test_a_line_of_a_thousand_units_and_a_fractional_one_are_mailed_as_ordered(): void
    {
        $bodies = $this->sent(['subtotal' => 12000, 'total' => 12000], ['price' => 10, 'qty' => 1200, 'total_price' => 12000]);
        $this->assertCount(2, $bodies);
        $this->assertStringContainsString('1200', $bodies[0]);

        $bodies = $this->sent(['subtotal' => 25, 'total' => 25], ['price' => 10, 'qty' => 2.5, 'total_price' => 25]);
        $this->assertStringContainsString('2.5', $bodies[0]);
        $this->assertStringNotContainsString(gp247_language_render('order.totals.other_fee'), $bodies[0], 'no line for a fee of zero');
    }
}
