<?php

namespace GP247\Shop\Tests\Feature\Storefront;

use GP247\Core\Models\AdminUser;
use GP247\Front\Testing\InteractsWithFrontStore;
use GP247\Shop\Models\ShopCustomer;
use GP247\Shop\Services\CartService;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopProducts;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Only the shopper, on this site, empties a list or signs out; an administrator trying the shop
 * in the same browser stays signed in to the admin area.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-LW-shopper-state-same-site
 * @aidlc-adr storefront_shopper-state-same-site
 */
class ShopperStateSameSiteTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithFrontStore;
    use MakesShopProducts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFrontStore();
    }

    protected function tearDown(): void
    {
        $this->tearDownFrontStore();
        parent::tearDown();
    }

    /** @return string Row id of the product put into the list. */
    private function rowIn(string $instance): string
    {
        $product = $this->makeProduct('ZZ Same Site ' . $instance);

        return (string) (new CartService())->instance($instance)
            ->add(['id' => (string) $product->id, 'name' => 'ZZ', 'qty' => 1, 'storeId' => (string) $this->storeId()])->rowId;
    }

    private function rows(string $instance): int
    {
        return (new CartService())->instance($instance)->content()->count();
    }

    private function signedIn(): ShopCustomer
    {
        $customer = ShopCustomer::create(['first_name' => 'ZZ', 'email' => 'zz-' . uniqid() . '@example.com', 'password' => bcrypt('Secret-12345'), 'status' => 1, 'store_id' => $this->storeId()]);
        $this->actingAs($customer, 'customer');

        return $customer;
    }

    /** @return array<string, array{0: array<string, string>, 1: bool}> Headers of a GET => does it count. */
    public static function links(): array
    {
        return [
            'picture on another site' => [['Sec-Fetch-Site' => 'cross-site', 'Referer' => 'https://other.example/'], false],
            'another subdomain' => [['Sec-Fetch-Site' => 'same-site'], false],
            'typed address' => [['Sec-Fetch-Site' => 'none'], false],
            'prefetch' => [['Sec-Fetch-Site' => 'same-origin', 'Sec-Purpose' => 'prefetch'], false],
            'old browser, other page' => [['Referer' => 'https://other.example/x'], false],
            'old browser, no page' => [[], false],
            'link of this site' => [['Sec-Fetch-Site' => 'same-origin'], true],
            'old browser, link of this site' => [['Referer' => 'SELF'], true],
        ];
    }

    #[DataProvider('links')]
    public function test_a_link_counts_only_when_followed_on_this_site(array $headers, bool $counts): void
    {
        $remove = gp247_route_front('cart.remove', ['instance' => 'wishlist', 'id' => $this->rowIn('wishlist')]);
        $headers = array_map(static fn (string $v): string => $v === 'SELF' ? $remove : $v, $headers);

        $this->get($remove, $headers)->assertRedirect(gp247_route_front('cart.wishlist'));
        $this->assertSame($counts ? 0 : 1, $this->rows('wishlist'));

        $this->rowIn('compare');
        $this->get(gp247_route_front('cart.clear', ['instance' => 'compare']), $headers)->assertRedirect(gp247_route_front('cart.compare'));
        $this->assertSame($counts ? 0 : 1, $this->rows('compare'));

        $this->signedIn();
        $this->get(gp247_route_front('customer.logout'), $headers);
        $this->assertSame(!$counts, Auth::guard('customer')->check());
    }

    public function test_the_buttons_send_a_form(): void
    {
        $this->post(gp247_route_front('cart.remove', ['instance' => 'wishlist', 'id' => $this->rowIn('wishlist')]))->assertRedirect(gp247_route_front('cart.wishlist'));
        $this->rowIn('default');
        $this->post(gp247_route_front('cart.clear', ['instance' => 'cart']));
        $this->assertSame([0, 0], [$this->rows('wishlist'), $this->rows('default')]);

        $this->signedIn();
        $this->post(gp247_route_front('customer.logout'));
        $this->assertFalse(Auth::guard('customer')->check());
    }

    public function test_the_wishlist_and_compare_pages_show_a_form_with_its_token(): void
    {
        foreach (['wishlist', 'compare'] as $list) {
            $action = gp247_route_front('cart.remove', ['instance' => $list, 'id' => $this->rowIn($list)]);
            $html = (string) $this->get(gp247_route_front('cart.' . $list))->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/<form method="POST" action="' . preg_quote(e($action), '/') . '".*?name="_token"/s', $html);
        }
    }

    public function test_an_administrator_stays_signed_in_when_the_customer_signs_out(): void
    {
        $admin = AdminUser::create(['id' => 'AU-SAME-SITE', 'username' => 'zz_same_site', 'name' => 'ZZ', 'email' => 'zz-admin@example.com', 'password' => bcrypt('x'), 'status' => 1]);
        Auth::guard('admin')->login($admin);
        $this->signedIn();
        $this->rowIn('default');
        session(['shippingAddress' => ['first_name' => 'ZZ'], 'orderResult' => ['id' => 'x'], 'dataCheckout' => ['x'], 'zz_plugin' => 'x', 'adminStoreId' => '1', 'mfa_verified' => ['admin' => 'a', 'customer' => 'c']]);
        config(['gp247-config.shop.customer_session_keys' => ['zz_plugin']]);
        $id = session()->getId();

        $this->post(gp247_route_front('customer.logout'))->assertRedirect(gp247_route_front('customer.login'));

        $this->assertTrue(Auth::guard('admin')->check());
        $this->assertFalse(Auth::guard('customer')->check());
        $this->assertSame('1', session('adminStoreId'));
        $this->assertSame(['admin' => 'a'], session('mfa_verified'), 'the second step is asked again of the customer only');
        foreach (['cart', 'shippingAddress', 'orderResult', 'dataCheckout', 'zz_plugin'] as $key) {
            $this->assertFalse(session()->has($key), $key . ' belongs to the customer');
        }
        $this->assertNotSame($id, session()->getId());
    }

    public function test_without_anybody_else_the_whole_session_ends(): void
    {
        $this->signedIn();
        session(['anything' => 'x']);

        $this->post(gp247_route_front('customer.logout'));

        $this->assertFalse(session()->has('anything'));
    }
}
