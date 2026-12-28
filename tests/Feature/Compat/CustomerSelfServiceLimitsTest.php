<?php

namespace GP247\Shop\Tests\Feature\Compat;

use GP247\Shop\Models\ShopCustomer;
use GP247\Shop\Models\ShopCustomerAddress;
use GP247\Shop\Services\Checkout\CheckoutService;
use GP247\Shop\Services\CustomerAccountService;
use GP247\Shop\Tests\Feature\Compat\Support\ApiFixtures;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 * What customers create themselves stays usable and within bounds.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-customer-self-service-limits
 */
class CustomerSelfServiceLimitsTest extends TestCase
{
    use DatabaseTransactions;
    use ApiFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useMinimalCustomerForm();
    }

    public function test_an_account_nobody_could_sign_in_to_is_not_created(): void
    {
        // The shop does not ask its staff for the e-mail; a visitor signing up still needs one.
        foreach ([(string) GP247_STORE_ID_GLOBAL, (string) GP247_STORE_ID_ROOT] as $store) {
            \GP247\Core\Models\AdminConfig::updateOrCreate(['key' => 'customer_email_required', 'store_id' => $store], ['group' => 'zz', 'code' => 'zz', 'value' => '0', 'detail' => '']);
        }
        \GP247\Core\Models\AdminConfig::forgetMemo();
        $payload = ['first_name' => 'ZZ No Mail', 'address1' => '1 ZZ street', 'password' => 'Secret#123', 'password_confirmation' => 'Secret#123'];

        foreach ([$payload, $payload + ['email' => '']] as $body) {
            $this->apiCall('POST', $this->v2Front() . '/register', null, $body)->assertStatus(422)->assertJsonValidationErrors(['email']);
        }
        $this->assertFalse(ShopCustomer::where('first_name', 'ZZ No Mail')->exists());
        $this->assertTrue(app(CustomerAccountService::class)->registerValidator($payload + ['email' => 'zz-' . uniqid() . '@example.com'])->passes());
    }

    public function test_a_full_address_book_takes_no_more_but_can_be_changed(): void
    {
        config(['gp247-config.shop.customer_address_max' => 2]);
        $customer = $this->makeCustomer();
        $token = $this->tokenFor($customer, ['user']);
        $add = fn () => $this->apiCall('POST', $this->v2Front() . '/member/address', $token, ['first_name' => 'ZZ', 'address1' => '1 ZZ road']);

        $id = $add()->assertStatus(201)->json('data.id');
        $add()->assertStatus(201);
        $add()->assertStatus(422)->assertJsonValidationErrors(['address']);

        $this->apiCall('PUT', $this->v2Front() . '/member/address/' . $id, $token, ['first_name' => 'ZZ', 'address1' => '2 ZZ road'])->assertOk();
        $this->apiCall('DELETE', $this->v2Front() . '/member/address/' . $id, $token)->assertOk();
        $add()->assertStatus(201);
    }

    public function test_an_order_is_placed_even_when_its_address_cannot_be_kept(): void
    {
        config(['gp247-config.shop.customer_address_max' => 1]);
        $customer = $this->makeCustomer();
        $save = fn () => (new \ReflectionMethod(CheckoutService::class, 'saveNewAddress'))->invoke(app(CheckoutService::class), $customer->id, ['first_name' => 'ZZ', 'address1' => '1 ZZ road']);

        $save();
        $save();

        $this->assertSame(1, ShopCustomerAddress::where('customer_id', $customer->id)->count());
    }

    public function test_fifty_is_the_default(): void
    {
        $this->assertSame(50, CustomerAccountService::addressMax());
    }
}
