<?php

namespace GP247\Shop\Tests\Feature\ShopAdmin;

use GP247\Core\Testing\InteractsWithAdminUser;
use GP247\Shop\Admin\Livewire\CustomerManager;
use GP247\Shop\Models\ShopCustomer;
use GP247\Shop\Services\Catalog\CustomerWriter;
use GP247\Shop\Services\Catalog\WriteContext;
use GP247\Shop\Tests\Feature\Compat\Support\ApiFixtures;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;

/**
 * The customer form stores what was typed: an emptied field is emptied, "women" is a value, and
 * every field the shop turned on is on the screen.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-customer-form-faithful
 */
class CustomerFormFaithfulTest extends TestCase
{
    use ApiFixtures;
    use DatabaseTransactions;
    use InteractsWithAdminUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useMinimalCustomerForm();
        $this->setStoreConfig(['customer_email_required' => '0', 'customer_phone' => '1', 'customer_phone_required' => '0', 'customer_company' => '1',
            'customer_company_required' => '0', 'customer_sex' => '1', 'customer_sex_required' => '0', 'customer_group' => '1',
            'customer_group_required' => '0', 'customer_name_kana' => '1', 'customer_name_kana_required' => '0']);
        $this->asUser(administrator: true);
    }

    private function customer(array $values = []): ShopCustomer
    {
        return ShopCustomer::createCustomer($values + ['first_name' => 'ZZ', 'address1' => 'ZZ street', 'email' => 'zz-' . uniqid() . '@example.com', 'password' => bcrypt('zz-Secret#1'),
            'phone' => '0912345678', 'company' => 'ZZ Co', 'sex' => 1, 'group' => 1, 'status' => 1, 'store_id' => GP247_STORE_ID_ROOT]);
    }

    public function test_fields_emptied_on_the_form_are_emptied_and_the_group_is_kept(): void
    {
        $customer = $this->customer();

        Livewire::test(CustomerManager::class, ['id' => (string) $customer->id])
            ->set('form.phone', '')->set('form.company', '')->set('form.email', '')->set('form.sex', '')->set('form.group', '')
            ->call('save')->assertHasNoErrors();

        $row = $customer->fresh();
        $this->assertNull($row->email);
        $this->assertNull($row->sex);
        $this->assertSame('', (string) $row->phone);
        $this->assertSame('', (string) $row->company);
        $this->assertSame(1, (int) $row->group);
        $this->assertSame($customer->password, $row->password, 'an empty password keeps the one in use');
    }

    public function test_the_form_offers_sex_group_and_kana_and_stores_them(): void
    {
        $screen = Livewire::test(CustomerManager::class)->assertSeeHtml('data-testid="admin-customer-sex"')->assertSeeHtml('data-testid="admin-customer-group"');

        $screen->set('form.first_name', 'ZZ New')->set('form.address1', 'ZZ street')->set('form.email', 'zz-new@example.com')->set('form.sex', '0')->set('form.group', '1')
            ->set('form.first_name_kana', 'カナ')->call('save')->assertHasNoErrors();

        $row = ShopCustomer::where('email', 'zz-new@example.com')->firstOrFail();
        $this->assertSame('0', (string) $row->sex);
        $this->assertSame('カナ', $row->first_name_kana);
        $this->assertNull($row->password, 'no password typed: none is stored');
    }

    public function test_a_new_password_must_be_typed_twice(): void
    {
        $customer = $this->customer();

        Livewire::test(CustomerManager::class, ['id' => (string) $customer->id])->set('form.password', 'zz-Other#22')->set('form.password_confirmation', 'zz-Other#23')
            ->call('save')->assertHasErrors(['form.password']);
        $this->assertSame($customer->password, $customer->fresh()->password);
    }

    public function test_an_address_longer_than_the_column_is_refused_not_an_error_page(): void
    {
        Livewire::test(CustomerManager::class)->set('form.first_name', 'ZZ')->set('form.email', str_repeat('z', 60) . '@' . str_repeat(str_repeat('z', 50) . '.', 2) . 'com')
            ->call('save')->assertHasErrors(['form.email']);
    }

    public function test_a_required_phone_is_required(): void
    {
        $this->setStoreConfig(['customer_phone_required' => '1']);

        Livewire::test(CustomerManager::class)->set('form.first_name', 'ZZ')->set('form.email', 'zz-nophone@example.com')->call('save')->assertHasErrors(['form.phone']);
    }

    public function test_the_register_page_opens_with_the_group_turned_on(): void
    {
        $this->app['auth']->forgetGuards();

        $this->get(gp247_route_front('customer.register'))->assertOk()->assertSee('name="group"', false);
    }

    public function test_an_app_that_leaves_a_field_out_changes_nothing_there_but_may_empty_it(): void
    {
        $customer = $this->customer();

        $mapped = gp247_customer_data_edit_mapping(['id' => $customer->id, 'first_name' => 'ZZ', 'phone' => '']);

        $this->assertArrayNotHasKey('company', $mapped['dataUpdate']);
        $this->assertArrayHasKey('phone', $mapped['dataUpdate']);
        $this->assertSame('', (string) $mapped['dataUpdate']['phone']);
    }

    public function test_an_empty_cell_of_an_import_file_keeps_what_the_shop_has(): void
    {
        $customer = $this->customer();

        (new CustomerWriter)->save(new WriteContext((string) GP247_STORE_ID_ROOT, WriteContext::ACTOR_IMPORT), ['first_name' => 'ZZ Imported', 'address1' => 'ZZ street', 'phone' => '', 'company' => ''], (string) $customer->id);

        $this->assertSame('ZZ Imported', $customer->fresh()->first_name);
        $this->assertSame('0912345678', $customer->fresh()->phone);
        $this->assertSame('ZZ Co', $customer->fresh()->company);
    }

    public function test_the_address_book_asks_for_a_last_name_only_when_the_shop_does(): void
    {
        $this->setStoreConfig(['customer_lastname' => '1', 'customer_lastname_required' => '0']);
        $this->assertStringContainsString('nullable', implode('|', (array) gp247_customer_address_mapping(['first_name' => 'ZZ'])['validate']['last_name']));

        $this->setStoreConfig(['customer_lastname_required' => '1']);
        $this->assertStringContainsString('required', implode('|', (array) gp247_customer_address_mapping(['first_name' => 'ZZ'])['validate']['last_name']));
    }
}
