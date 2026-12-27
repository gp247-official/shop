<?php

namespace GP247\Shop\Tests\Feature\Storefront;

use GP247\Core\Models\AdminCustomField;
use GP247\Core\Models\AdminCustomFieldDetail;
use GP247\Shop\Models\ShopCustomer;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 * Custom fields on the customer's own profile form: an unticked group is emptied, although a
 * browser sends nothing for it, and a field the form does not show keeps its value.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-custom-field-hardening
 */
class ProfileCustomFieldTest extends TestCase
{
    use DatabaseTransactions;

    private function field(string $code, string $option, int $status = 1): AdminCustomField
    {
        return AdminCustomField::create([
            'type' => (new ShopCustomer)->getTable(), 'code' => $code, 'name' => $code, 'option' => $option,
            'default' => $option === 'checkbox' ? '{"a":"A","b":"B"}' : '', 'required' => 0, 'status' => $status,
        ]);
    }

    public function test_unticking_every_box_empties_the_group_and_leaves_hidden_fields_alone(): void
    {
        AdminCustomField::where('type', (new ShopCustomer)->getTable())->update(['status' => 0]);
        $customer = ShopCustomer::create(['first_name' => 'An', 'email' => 'zz-profile-cf@example.com', 'password' => bcrypt('Secret#123'), 'status' => 1]);
        $boxes = $this->field('zz_boxes', 'checkbox');
        $text = $this->field('zz_text', 'text');
        $hidden = $this->field('zz_hidden', 'text');
        gp247_custom_field_update(['zz_boxes' => ['a', 'b'], 'zz_text' => 'old', 'zz_hidden' => 'kept'], (string) $customer->id, $customer->getTable());
        $hidden->update(['status' => 0]);
        $this->actingAs($customer, 'customer');
        $profile = [
            'first_name' => 'An', 'last_name' => 'Nguyen', 'email' => 'zz-profile-cf@example.com', 'phone' => '0912345678', 'country' => 'VN',
            'address1' => '2 Bach Dang', 'address2' => 'x', 'address3' => 'x', 'city' => 'Da Nang', 'district' => 'x', 'ward' => 'x',
            'postcode' => '50000', 'company' => 'ACME', 'sex' => 1, 'birthday' => '1990-01-01',
        ];

        $this->post(gp247_route_front('customer.post_change_infomation'), $profile + ['fields' => ['zz_text' => 'new']])->assertSessionHasNoErrors();

        $values = AdminCustomFieldDetail::where('rel_id', $customer->id)->pluck('text', 'custom_field_id')->all();
        $this->assertSame('new', $values[$text->id]);
        $this->assertSame('kept', $values[$hidden->id]);
        $this->assertArrayNotHasKey($boxes->id, $values);
    }
}
