<?php

namespace GP247\Shop\Tests\Feature\ShopAddress;

use GP247\Shop\Address\AddressForm;
use GP247\Shop\Address\AddressService;
use GP247\Shop\Models\ShopCustomer;
use GP247\Shop\Models\ShopCustomerAddress;
use GP247\Shop\Models\ShopOrder;
use GP247\Shop\Tests\Feature\ShopAddress\Support\FakeAddressProvider;
use GP247\Shop\Tests\Feature\ShopAddress\Support\FakeAddressRegistry;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 * A country nobody chose is stored as no country, and an address moved to another country
 * does not keep the codes of the old one.
 *
 * @aidlc-unit shop-address
 * @aidlc-story US-shop-address-structured-meta
 */
class AddressCountryTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_country_that_was_not_asked_is_stored_empty(): void
    {
        $customer = ShopCustomer::create(['first_name' => 'An', 'email' => 'zz-country-' . uniqid() . '@example.com', 'password' => 'x', 'status' => 1]);
        $address = ShopCustomerAddress::create(['customer_id' => $customer->id, 'first_name' => 'An', 'address1' => '1 ZZ']);
        $order = ShopOrder::create(['customer_id' => 0, 'first_name' => 'An', 'email' => 'zz@example.com', 'currency' => 'USD', 'exchange_rate' => 1, 'status' => 1, 'country' => '', 'total' => 0]);

        $this->assertNull($customer->fresh()->country);
        $this->assertNull($address->fresh()->country);
        $this->assertNull($order->fresh()->country);
        $this->assertSame('JP', ShopOrder::create(['customer_id' => 0, 'first_name' => 'An', 'email' => 'zz@example.com', 'currency' => 'USD', 'exchange_rate' => 1, 'status' => 1, 'country' => 'JP', 'total' => 0])->fresh()->country);
    }

    public function test_sending_only_a_new_country_drops_the_old_codes(): void
    {
        FakeAddressRegistry::bind(['FakeAddress' => new FakeAddressProvider()]);
        $service = AddressService::make();
        $current = ['country' => 'VN', 'city' => 'Đà Nẵng', 'address1' => '1 ZZ'];
        foreach (['US', 'VN'] as $country) {
            $set = AddressForm::make()->resolve(null, $country, AddressForm::CONTEXT_CHECKOUT);
            [, $data] = $service->applyToMapping($set, ['country' => $country], [], ['country' => $country], $current);

            $this->assertSame($country === 'US', array_key_exists('address_meta', $data), $country);
        }
    }
}
