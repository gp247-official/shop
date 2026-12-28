<?php

namespace GP247\Shop\Tests\Feature\AdminShell;

use GP247\Core\AdminShell\Support\NoticeTypes;
use GP247\Core\Models\AdminNotice;
use GP247\Core\Models\AdminUser;
use GP247\Shop\Models\ShopOrder;
use GP247\Shop\Tests\Feature\Compat\Support\ApiFixtures;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 * A new order is announced to the people who can look at it, and the notice opens it.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-admin-shell-notice-right-people
 * @aidlc-adr admin-shell_notice-type-registry
 */
class ShopNoticeTest extends TestCase
{
    use DatabaseTransactions;
    use ApiFixtures;

    private function order(string $store = '1'): ShopOrder
    {
        return ShopOrder::create(['customer_id' => 0, 'currency' => 'USD', 'exchange_rate' => 1, 'email' => 'zz@example.test', 'first_name' => 'ZZ',
            'status' => 1, 'payment_status' => 1, 'shipping_status' => 1, 'subtotal' => 10, 'total' => 10, 'balance' => 10, 'store_id' => $store]);
    }

    public function test_a_new_order_reaches_everybody_who_can_open_orders_and_nobody_else(): void
    {
        $sales = $this->makeAdmin(['admin_order.index']);
        $owner = $this->makeAdmin([], ['administrator']);
        $other = $this->makeAdmin(['admin_product.index']);
        $gone = $this->makeAdmin(['admin_order.index'], [], 0);
        $goneOwner = $this->makeAdmin([], ['administrator'], 0);
        $order = $this->order();

        gp247_listen_order_success($order);

        $told = AdminNotice::where('type', 'Order')->where('type_id', $order->id)->pluck('admin_id')->map('strval')->all();
        $this->assertContains((string) $sales->id, $told);
        $this->assertContains((string) $owner->id, $told);
        foreach ([$other, $gone, $goneOwner] as $admin) {
            $this->assertNotContains((string) $admin->id, $told);
        }
        $this->assertSame($told, array_unique($told));
    }

    public function test_a_multi_store_site_keeps_the_people_of_that_store(): void
    {
        $here = $this->makeAdmin(['admin_order.index']);
        $there = $this->makeAdmin(['admin_order.index']);
        $order = $this->order('zz-store');
        $asked = [];
        config(['gp247-config.admin.notice_store_filter' => function (array $ids, string $store) use ($there, &$asked): array {
            $asked[] = $store;

            return array_diff($ids, [(string) $there->id]);
        }]);

        $told = NoticeTypes::recipients('Order', (string) $order->id);

        $this->assertSame(['zz-store'], $asked);
        $this->assertContains((string) $here->id, $told);
        $this->assertNotContains((string) $there->id, $told);
    }

    public function test_the_notice_opens_the_order_for_who_may_and_the_list_for_who_may_not(): void
    {
        $order = $this->order();
        $sales = $this->makeAdmin(['admin_order.index']);
        $other = $this->makeAdmin(['admin_product.index']);
        foreach ([$sales, $other] as $admin) {
            AdminNotice::create(['type' => 'Order', 'type_id' => $order->id, 'admin_id' => $admin->id, 'admin_created' => '0', 'content' => 'zz']);
        }

        $this->actingAs($sales, 'admin')->post(route('admin_notice.url', ['type' => 'Order', 'typeId' => $order->id]))
            ->assertRedirect(route('admin_order.detail', ['id' => $order->id]));
        $this->assertSame(1, (int) AdminNotice::where('admin_id', $sales->id)->value('status'));
        $this->assertSame(0, (int) AdminNotice::where('admin_id', $other->id)->value('status'), 'only one\'s own notice is read');

        $this->app['auth']->forgetGuards();
        AdminUser::flushRequestCache();
        $this->actingAs($other, 'admin')->post(route('admin_notice.url', ['type' => 'Order', 'typeId' => $order->id]))
            ->assertRedirect(gp247_route_admin('admin_notice.index'));
    }

    public function test_a_type_nobody_declared_works_as_before(): void
    {
        $owner = $this->makeAdmin([], ['administrator']);
        $staff = $this->makeAdmin(['admin_order.index']);
        $this->actingAs($owner, 'admin');

        $told = NoticeTypes::recipients('zz_unknown', '1');

        $this->assertContains((string) $owner->id, $told);
        $this->assertNotContains((string) $staff->id, $told);
        $this->assertNull(NoticeTypes::url('zz_unknown', '1'));
        $this->assertSame('far fa-bell', NoticeTypes::icon('zz_unknown'));
        $this->assertSame('fas fa-cart-plus', NoticeTypes::icon('Order'));
    }

    public function test_a_type_whose_code_fails_never_breaks_the_order(): void
    {
        config(['gp247-config.admin.notice_types.ZzBroken' => ['store' => static fn () => throw new \RuntimeException('zz'), 'url' => static fn () => throw new \RuntimeException('zz')]]);
        $owner = $this->makeAdmin([], ['administrator']);

        $this->assertContains((string) $owner->id, NoticeTypes::recipients('ZzBroken', '1'));
        $this->assertNull(NoticeTypes::url('ZzBroken', '1'));
    }
}
