<?php

namespace GP247\Shop\Tests\Feature\ShopAdmin;

use GP247\Core\Models\AdminConfig;
use GP247\Core\Models\AdminCustomField;
use GP247\Core\Models\AdminCustomFieldDetail;
use GP247\Core\Testing\InteractsWithAdminUser;
use GP247\Shop\Admin\Livewire\ShopConfigForm;
use GP247\Shop\Admin\Livewire\SubscribeManager;
use GP247\Shop\Admin\Models\AdminSubscribe;
use GP247\Shop\Models\ShopBrand;
use GP247\Shop\Models\ShopCategory;
use GP247\Shop\Models\ShopOrderStatus;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Models\ShopProductDescription;
use GP247\Shop\Models\ShopSupplier;
use GP247\Shop\Services\Catalog\ProductDuplicator;
use GP247\Shop\Services\Catalog\ProductWriter;
use GP247\Shop\Services\Catalog\WriteContext;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopProducts;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopOrders;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;

/**
 * Admin forms refuse, at the field, what would break something elsewhere; what was stored before
 * a rule existed never blocks another change.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-small-form-guards
 */
class SmallFormGuardsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAdminUser;
    use MakesShopProducts;
    use MakesShopOrders {
        MakesShopProducts::storeId insteadof MakesShopOrders;
        MakesShopProducts::makeProduct insteadof MakesShopOrders;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->asUser(administrator: true);
        $this->useAdminStore();
    }

    private function context(): WriteContext
    {
        return new WriteContext((string) $this->storeId());
    }

    public function test_an_order_never_gets_a_status_that_is_not_in_the_list(): void
    {
        $order = $this->makeOrder(['status' => ShopOrderStatus::NEW]);

        $this->assertSame('admin.order.status_unknown', $order->changeStatus(987654));
        $this->assertSame(ShopOrderStatus::NEW, (int) $order->fresh()->status);
        $this->assertNull($order->changeStatus(ShopOrderStatus::PROCESSING));
    }

    public function test_an_email_is_on_the_list_of_a_store_once_and_old_doubles_can_still_be_turned_off(): void
    {
        $make = fn (string $email, $at) => tap(AdminSubscribe::create(['email' => $email, 'status' => 1, 'store_id' => $this->storeId()]), fn ($row) => AdminSubscribe::whereKey($row->id)->toBase()->update(['created_at' => $at]));
        $make('zz-double@example.com', now()->subDay());
        $double = $make('zz-double@example.com', now()->addDay());

        Livewire::test(SubscribeManager::class)->set('form.email', 'ZZ-Double@example.com')->call('save')->assertHasErrors(['form.email']);
        Livewire::test(SubscribeManager::class, ['id' => $double->id])->set('form.status', 0)->call('save')->assertHasNoErrors();
        $this->assertSame(0, (int) $double->fresh()->status);
        $this->assertSame((string) $double->id, (string) Livewire::test(SubscribeManager::class)->viewData('rows')->items()[0]->id, 'newest first');
    }

    public function test_the_default_tax_offers_auto_and_no_tax(): void
    {
        $tax = collect(Livewire::test(ShopConfigForm::class)->viewData('tabs'))->firstWhere('id', 'product');
        $options = collect($tax['fields'])->firstWhere('key', 'product_tax')['options'];

        $this->assertSame(['auto', 'none'], array_map('strval', array_slice(array_keys($options), 0, 2)));
    }

    public function test_rows_per_list_stay_within_what_a_page_can_show(): void
    {
        $value = fn (string $key) => (string) AdminConfig::where('key', $key)->where('store_id', (string) $this->storeId())->first()?->value;
        foreach (['product_list' => '20', 'product_top' => '5000'] as $key => $old) {
            AdminConfig::updateOrCreate(['key' => $key, 'store_id' => (string) $this->storeId()], ['group' => 'gp247_cart', 'code' => 'display_config', 'value' => $old, 'detail' => 'admin.sort']);
        }
        AdminConfig::forgetMemo();

        foreach (['0', '-5', '100000', 'abc', ''] as $bad) {
            Livewire::test(ShopConfigForm::class)->set('values.product_list', $bad)->call('save')->assertHasErrors(['values.product_list']);
        }
        $this->assertSame('20', $value('product_list'));

        Livewire::test(ShopConfigForm::class)->set('values.product_list', '1000')->call('save')->assertHasNoErrors();
        $this->assertSame(['1000', '5000'], [$value('product_list'), $value('product_top')], 'an old value out of range blocks nothing');
    }

    public function test_a_pasted_paragraph_does_not_become_hundreds_of_tags(): void
    {
        $writer = app(ProductWriter::class);
        $product = $this->makeProduct('ZZ Tags');
        $tags = fn (int $n): string => implode(',', array_map(static fn (int $i): string => 'zz tag ' . $i, range(1, $n)));

        $this->assertArrayHasKey('form.tags', $writer->validate($this->context(), ['form' => ['tags' => $tags(51)]], (string) $product->id));
        $this->assertArrayNotHasKey('form.tags', $writer->validate($this->context(), ['form' => ['tags' => $tags(50) . ',zz tag 1']], (string) $product->id));

        $ids = [];
        foreach (range(1, 60) as $i) {
            $ids[] = \GP247\Shop\Models\ShopProductTag::firstOrCreate(['alias' => \GP247\Shop\Models\ShopProductTag::normalizeAlias('zz tag ' . $i)], ['name' => 'zz tag ' . $i, 'status' => 1, 'sort' => 0])->id;
        }
        $product->tags()->sync($ids);
        $this->assertArrayNotHasKey('form.tags', $writer->validate($this->context(), ['form' => ['tags' => $tags(55)]], (string) $product->id), 'removing some of an old long list');
        $this->assertArrayHasKey('form.tags', $writer->validate($this->context(), ['form' => ['tags' => $tags(59) . ',zz brand new']], (string) $product->id));
    }

    public function test_an_enormous_content_is_refused_unless_it_was_already_there(): void
    {
        $writer = app(ProductWriter::class);
        $product = $this->makeProduct('ZZ Content');
        $big = str_repeat('ữ', ProductWriter::CONTENT_MAX + 1);
        $check = fn (string $content): array => $writer->validate($this->context(), ['descriptions' => ['en' => ['name' => 'ZZ', 'content' => $content]]], (string) $product->id);

        $this->assertArrayHasKey('desc.en.content', $check($big));
        $this->assertArrayNotHasKey('desc.en.content', $check(mb_substr($big, 1)));

        ShopProductDescription::where('product_id', $product->id)->where('lang', 'en')->update(['content' => $big]);
        $this->assertArrayNotHasKey('desc.en.content', $check($big));
    }

    public function test_a_copy_of_a_product_with_a_long_name_can_be_saved_again(): void
    {
        $source = $this->makeProduct(str_repeat('ệ', 200));

        $copy = app(ProductDuplicator::class)->duplicate($this->context(), (string) $source->id);

        foreach (ShopProductDescription::where('product_id', $copy->id)->pluck('name') as $name) {
            $this->assertLessThanOrEqual(ProductWriter::NAME_MAX, mb_strlen((string) $name));
            $this->assertStringStartsWith('ệệ', (string) $name);
        }
    }

    public function test_deleting_a_brand_category_or_supplier_deletes_its_custom_values(): void
    {
        $rows = [
            ShopBrand::create(['name' => 'ZZ B', 'alias' => 'zz-b-' . uniqid(), 'status' => 1, 'sort' => 0, 'image' => '', 'url' => '', 'store_id' => $this->storeId()]),
            ShopCategory::create(['alias' => 'zz-c-' . uniqid(), 'parent' => 0, 'status' => 1, 'top' => 0, 'sort' => 0, 'store_id' => $this->storeId()]),
            ShopSupplier::create(['name' => 'ZZ S', 'alias' => 'zz-s-' . uniqid(), 'email' => 'zz-s@example.com', 'phone' => '1', 'status' => 1, 'sort' => 0, 'store_id' => $this->storeId()]),
        ];
        foreach ($rows as $row) {
            $field = AdminCustomField::create(['type' => $row->getTable(), 'name' => 'ZZ', 'code' => 'zz_' . uniqid(), 'option' => 'text', 'default' => '', 'required' => 0, 'status' => 1]);
            gp247_custom_field_update([$field->code => 'kept'], (string) $row->id, $row->getTable());
            $this->assertSame(1, AdminCustomFieldDetail::where('custom_field_id', $field->id)->count(), $row->getTable());

            $row->delete();
            $this->assertSame(0, AdminCustomFieldDetail::where('custom_field_id', $field->id)->count(), $row->getTable());
        }
    }

    public function test_the_custom_field_screen_offers_products_and_customers_first(): void
    {
        $offered = (array) config('gp247-config.admin.custom_field_types');

        $this->assertContains((new ShopProduct)->getTable(), $offered);
        $this->assertContains((new \GP247\Shop\Models\ShopCustomer)->getTable(), $offered);
    }
}
