<?php

namespace GP247\Shop\Tests\Feature\ShopAdmin;

use GP247\Core\Models\AdminCustomField;
use GP247\Core\Testing\InteractsWithAdminUser;
use GP247\Shop\Admin\Livewire\ProductManager;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;

/**
 * The product form checks a custom field by its type, like every other form.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-CMP-custom-field-typed-everywhere
 */
class ProductCustomFieldTypedTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAdminUser;

    public function test_a_number_field_refuses_text_and_takes_a_number(): void
    {
        $this->asUser(administrator: true);
        AdminCustomField::create(['type' => (new ShopProduct)->getTable(), 'code' => 'zz_weight', 'name' => 'ZZ weight', 'option' => 'number', 'required' => 0, 'status' => 1, 'sort' => 0]);

        Livewire::test(ProductManager::class)->set('customFields.zz_weight', 'heavy')->call('save')->assertHasErrors(['customFields.zz_weight']);
        Livewire::test(ProductManager::class)->set('customFields.zz_weight', '12.5')->call('save')->assertHasNoErrors(['customFields.zz_weight']);
    }
}
