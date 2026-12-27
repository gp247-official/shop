<?php

namespace GP247\Shop\Tests\Feature\ShopAdmin;

use GP247\Core\Models\AdminConfig;
use GP247\Core\Testing\InteractsWithAdminUser;
use GP247\Shop\Admin\Livewire\TaxManager;
use GP247\Shop\Models\ShopTax;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopOrders;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;

/**
 * A tax that is in use cannot be deleted: the orders placed afterwards would carry no tax.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-tax-delete-guard
 * @aidlc-adr shop-admin_tax-delete-guard
 */
class TaxDeleteGuardTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAdminUser;
    use MakesShopOrders;

    private function tax(): ShopTax
    {
        return ShopTax::create(['name' => 'ZZ Guard Tax', 'value' => 10]);
    }

    public function test_the_default_tax_of_any_store_cannot_be_deleted(): void
    {
        $tax = $this->tax();
        AdminConfig::updateOrCreate(['key' => 'product_tax', 'store_id' => 'zz-other-store'], ['group' => 'gp247_cart', 'code' => 'product_config', 'value' => (string) $tax->id, 'sort' => 0]);

        $this->assertSame('default', $tax->deleteBlockReason());
        $this->asUser(slugs: ['admin_tax']);
        Livewire::test(TaxManager::class)->call('delete', $tax->id);
        $this->assertNotNull(ShopTax::find($tax->id));
    }

    public function test_a_tax_used_by_a_product_cannot_be_deleted(): void
    {
        $tax = $this->tax();
        $this->makeProduct(['tax_id' => (string) $tax->id]);

        $this->assertSame('in_use', $tax->deleteBlockReason());
        $this->assertFalse((bool) $tax->delete(), 'the model refuses on every path');
        $this->assertNotNull(ShopTax::find($tax->id));
    }

    public function test_an_unused_tax_is_deleted(): void
    {
        $tax = $this->tax();
        $this->asUser(slugs: ['admin_tax']);

        Livewire::test(TaxManager::class)->call('delete', $tax->id);

        $this->assertNull(ShopTax::find($tax->id));
    }

    public function test_a_tax_takes_four_decimals_and_has_an_upper_limit(): void
    {
        $this->asUser(slugs: ['admin_tax']);

        Livewire::test(TaxManager::class)->assertSeeHtml('step="any"')
            ->set('form.name', 'ZZ Fine')->set('form.value', 8.375)->call('save')->assertHasNoErrors();
        $this->assertEqualsWithDelta(8.375, (float) ShopTax::where('name', 'ZZ Fine')->value('value'), 0.00001);

        Livewire::test(TaxManager::class)->set('form.name', 'ZZ Huge')->set('form.value', 10000)->call('save')->assertHasErrors('form.value');
    }
}
