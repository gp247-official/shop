<?php

namespace GP247\Shop\Tests\Feature\Storefront;

use GP247\Core\Models\AdminStore;
use GP247\Front\Testing\InteractsWithFrontStore;
use GP247\Shop\Models\ShopOrder;
use GP247\Shop\Services\Checkout\OrderResult;
use GP247\Shop\Support\PaymentDuringMaintenance;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * A payment under way can be finished while the store is in maintenance; shopping cannot.
 *
 * @aidlc-unit seo
 * @aidlc-story US-SEO-maintenance-payment-open
 */
class PaymentDuringMaintenanceTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithFrontStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFrontStore();
        AdminStore::query()->whereKey(config('app.storeId'))->update(['active' => 0]);
        self::clearAdminStoreCache();
    }

    protected function tearDown(): void
    {
        $this->tearDownFrontStore();
        self::clearAdminStoreCache();
        parent::tearDown();
    }

    public function test_the_payment_link_and_the_order_result_stay_open_and_the_shop_stays_shut(): void
    {
        $order = ShopOrder::create(['customer_id' => 0, 'currency' => 'USD', 'exchange_rate' => 1, 'email' => 'zz@example.test', 'first_name' => 'ZZ', 'status' => 1,
            'payment_status' => 1, 'shipping_status' => 1, 'subtotal' => 10, 'total' => 10, 'balance' => 10, 'received' => 0, 'payment_method' => 'ZzCash', 'store_id' => config('app.storeId')]);

        // An unknown link is "not found", not "closed for maintenance".
        $this->assertNotSame(503, $this->get(route('payment_request.pay', ['token' => str_repeat('z', 40)]))->getStatusCode());
        $this->withSession([OrderResult::SESSION_KEY => ['id' => (string) $order->id, 'completed' => true]])->get(gp247_route_front('order.success'))->assertOk();

        foreach (['cart', 'checkout', 'front.home'] as $closed) {
            $this->get(gp247_route_front($closed))->assertStatus(503);
        }
        $this->post(route('order.add'), ['_token' => csrf_token()])->assertStatus(503);
    }

    public function test_only_pages_of_an_active_payment_plugin_are_let_through(): void
    {
        foreach (['App\GP247\Plugins\ZzNotInstalled\Controllers\FrontController', 'GP247\Shop\Controllers\ShopCartController', 'App\Other\Controllers\Pay'] as $controller) {
            $request = Request::create('/zz');
            $route = new Route('GET', '/zz', ['uses' => $controller . '@back', 'controller' => $controller . '@back']);
            $request->setRouteResolver(fn () => $route);

            $this->assertFalse(PaymentDuringMaintenance::allows($request), $controller);
        }
    }
}
