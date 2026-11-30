<?php

namespace GP247\Shop\Tests\Feature\ShopAdmin;

use GP247\Core\Models\AdminStore;
use GP247\Shop\Admin\Livewire\ProductManager;
use GP247\Shop\Models\ShopCategory;
use GP247\Shop\Models\ShopProductDescription;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use GP247\Core\Testing\InteractsWithAdminUser;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopProducts;
use GP247\Shop\Tests\TestCase;
use GP247\Shop\Tests\Feature\Compat\Support\ProductSearchFixtures;
use GP247\Shop\Search\ProductSearch;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

/**
 * Finding a product on the admin product LIST: the search box also matches the
 * product name in the admin's current language, and the category filter is a
 * searchable select. With the search index built, each typed word matches the
 * beginning of a word, accents ignored.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-product-list-find
 */
class ProductListFindTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAdminUser;
    use MakesShopProducts;
    use ProductSearchFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->asUser(slugs: ['admin_product']);
        $this->useAdminStore();
    }

    public function test_the_keyword_finds_a_product_by_its_name_in_the_admin_language(): void
    {
        $code = strtoupper(substr(uniqid(), -6));
        $this->makeProduct('ZZ Blue Kettle ' . $code, ['sku' => 'ZZ-KETTLE-' . $code]);
        $this->makeProduct('ZZ Red Teapot ' . $code, ['sku' => 'ZZ-TEAPOT-' . $code]);
        app()->setLocale('en');

        Livewire::test(ProductManager::class)
            ->set('keyword', '  blue kettle ' . $code . ' ')
            ->assertSee('ZZ-KETTLE-' . $code)
            ->assertDontSee('ZZ-TEAPOT-' . $code);
    }

    public function test_a_name_only_written_in_another_language_does_not_match(): void
    {
        $code = strtoupper(substr(uniqid(), -6));
        $product = $this->makeProduct('ZZ Common Name ' . $code, ['sku' => 'ZZ-LANG-' . $code]);
        ShopProductDescription::where('product_id', $product->id)->where('lang', 'vi')
            ->update(['name' => 'ZZ Am xanh ' . $code]);

        app()->setLocale('en');
        Livewire::test(ProductManager::class)
            ->set('keyword', 'Am xanh ' . $code)
            ->assertDontSee('ZZ-LANG-' . $code);

        app()->setLocale('vi');
        Livewire::test(ProductManager::class)
            ->set('keyword', 'Am xanh ' . $code)
            ->assertSee('ZZ-LANG-' . $code);
    }

    public function test_sku_and_slug_are_still_searched(): void
    {
        $code = strtoupper(substr(uniqid(), -6));
        $this->makeProduct('ZZ Plain ' . $code, ['sku' => 'ZZ-BYSKU-' . $code]);
        $this->makeProduct('ZZ Plain ' . $code, ['sku' => 'ZZ-BYSLUG-' . $code, 'alias' => 'zz-find-slug-' . strtolower($code)]);

        Livewire::test(ProductManager::class)
            ->set('keyword', 'ZZ-BYSKU-' . $code)
            ->assertSee('ZZ-BYSKU-' . $code)
            ->assertDontSee('ZZ-BYSLUG-' . $code)
            ->set('keyword', 'zz-find-slug-' . strtolower($code))
            ->assertSee('ZZ-BYSLUG-' . $code)
            ->assertDontSee('ZZ-BYSKU-' . $code);
    }

    public function test_the_search_hint_names_sku_slug_and_name(): void
    {
        $component = Livewire::test(ProductManager::class);

        $labels = $component->instance()->searchColumnLabels();
        $this->assertSame([
            (string) gp247_language_render('product.sku'),
            (string) gp247_language_render('admin.search.col_alias'),
            (string) gp247_language_render('product.name'),
        ], $labels);
        $component->assertSee($component->instance()->searchHint());
    }

    public function test_a_name_search_never_shows_another_stores_product_to_a_store_admin(): void
    {
        $code = strtoupper(substr(uniqid(), -6));
        $this->makeProduct('ZZ Shared Name ' . $code, ['sku' => 'ZZ-ROOTSTORE-' . $code]);
        $suffix = uniqid();
        $store = AdminStore::create([
            'language' => 'en', 'currency' => 'USD', 'template' => 'GP247Front',
            'code' => 'lf' . substr($suffix, -10), 'domain' => 'lf-' . $suffix . '.local', 'status' => 1,
        ]);
        $this->makeProduct('ZZ Shared Name ' . $code, ['sku' => 'ZZ-OWNSTORE-' . $code, 'store_id' => $store->id]);
        session(['adminStoreId' => $store->id]);
        app()->setLocale('en');

        Livewire::test(ProductManager::class)
            ->set('keyword', 'Shared Name ' . $code)
            ->assertSee('ZZ-OWNSTORE-' . $code)
            ->assertDontSee('ZZ-ROOTSTORE-' . $code);
    }

    public function test_the_category_filter_is_a_searchable_select_that_filters_and_clears(): void
    {
        $code = strtoupper(substr(uniqid(), -6));
        $category = ShopCategory::create(['alias' => 'zz-lf-cat-' . strtolower($code), 'status' => 1, 'sort' => 0, 'store_id' => $this->storeId()]);
        $inCat = $this->makeProduct('ZZ In ' . $code, ['sku' => 'ZZ-IN-' . $code]);
        $inCat->categories()->attach($category->id);
        $this->makeProduct('ZZ Out ' . $code, ['sku' => 'ZZ-OUT-' . $code]);

        $component = Livewire::test(ProductManager::class);
        $component->assertSeeHtml('data-testid="admin-product-list-filter-category"')
            ->assertDontSeeHtml('wire:model.live="filterCategory"');

        $component->set('filterCategory', (string) $category->id)
            ->assertSee('ZZ-IN-' . $code)
            ->assertDontSee('ZZ-OUT-' . $code)
            // The searchable select clears to null ("all categories").
            ->set('filterCategory', null)
            ->assertSee('ZZ-IN-' . $code)
            ->assertSee('ZZ-OUT-' . $code);
    }

    public function test_with_the_index_built_an_unaccented_keyword_finds_the_accented_name(): void
    {
        $code = strtolower(substr(uniqid(), -6)) . 'k';
        $product = $this->makeProduct('ZZ Ấm đun nước ' . $code, ['sku' => 'ZZ-VIAC-' . $code]);
        ProductSearch::touch([$product->id]);
        $this->searchIndexReady();
        app()->setLocale('en');

        Livewire::test(ProductManager::class)
            ->set('keyword', 'am dun ' . $code)
            ->assertSee('ZZ-VIAC-' . $code);
    }

    public function test_with_the_index_built_a_word_matches_by_its_beginning_and_a_sku_by_its_start(): void
    {
        $code = strtolower(substr(uniqid(), -6)) . 'k';
        $product = $this->makeProduct('ZZ Kettle ' . $code, ['sku' => 'ZZ-PREF-' . $code . '-001']);
        ProductSearch::touch([$product->id]);
        $this->searchIndexReady();
        app()->setLocale('en');

        Livewire::test(ProductManager::class)
            ->set('keyword', 'kett ' . $code)
            ->assertSee('ZZ-PREF-' . $code)
            ->set('keyword', 'ettle ' . $code)
            ->assertDontSee('ZZ-PREF-' . $code . '-001')
            ->set('keyword', 'ZZ-PREF-' . $code)
            ->assertSee('ZZ-PREF-' . $code . '-001');
    }

    public function test_with_the_index_built_a_sku_is_found_even_without_a_text_in_the_admin_language(): void
    {
        $code = strtoupper(substr(uniqid(), -6)) . 'K';
        $product = $this->makeProduct('ZZ Only english ' . $code, ['sku' => 'ZZ-NOLANG-' . $code]);
        ShopProductDescription::where('product_id', $product->id)->where('lang', '!=', 'en')->delete();
        ProductSearch::touch([$product->id]);
        $this->searchIndexReady();
        app()->setLocale('vi');

        Livewire::test(ProductManager::class)
            // Typed in lower case: the box echoes the keyword, the list shows the SKU as stored.
            ->set('keyword', strtolower('ZZ-NOLANG-' . $code))
            ->assertSee('ZZ-NOLANG-' . $code);
    }

    /**
     * Three products sharing one search word, the index built, and a limit of 2 postings so that word is "broad".
     *
     * @return string The shared word.
     */
    private function broadCatalog(): string
    {
        $word = strtolower(substr(uniqid(), -6)) . 'k';
        foreach (['A', 'B', 'C'] as $n) {
            $product = $this->makeProduct("ZZ Lamp {$word}", ['sku' => "ZZ-BROAD-{$word}-{$n}"]);
            ProductSearch::touch([$product->id]);
        }
        $this->searchIndexReady();
        config(['gp247-config.shop.search_admin_exact_count_limit' => 2]);
        app()->setLocale('en');

        return $word;
    }

    public function test_a_very_broad_search_shows_the_rows_first_and_the_total_once_counted(): void
    {
        $word = $this->broadCatalog();

        $list = Livewire::test(ProductManager::class)->set('perPage', 2)->set('keyword', $word);
        $rows = $list->viewData('rows');
        $this->assertNotInstanceOf(LengthAwarePaginator::class, $rows, 'no total before counting');
        $this->assertCount(2, $rows->items());
        $list->assertSeeHtml('data-testid="admin-pagination-counting"')
            ->assertSeeHtml('wire:init="countSearchTotal"');

        $list->call('countSearchTotal');
        $rows = $list->viewData('rows');
        $this->assertInstanceOf(LengthAwarePaginator::class, $rows);
        $this->assertSame(3, $rows->total());
        $list->assertDontSeeHtml('data-testid="admin-pagination-counting"');
    }

    public function test_turning_the_page_keeps_the_total_and_a_new_keyword_counts_again(): void
    {
        $word = $this->broadCatalog();

        $list = Livewire::test(ProductManager::class)->set('perPage', 2)->set('keyword', $word)->call('countSearchTotal');
        $list->call('nextPage');
        $rows = $list->viewData('rows');
        $this->assertInstanceOf(LengthAwarePaginator::class, $rows, 'the page turn keeps the counted total');
        $this->assertSame(3, $rows->total());
        $this->assertCount(1, $rows->items());

        $list->set('keyword', 'lamp ' . $word);
        $this->assertNotInstanceOf(LengthAwarePaginator::class, $list->viewData('rows'), 'another keyword is counted again');
    }

    public function test_a_search_below_the_limit_shows_its_total_at_once(): void
    {
        $word = $this->broadCatalog();
        config(['gp247-config.shop.search_admin_exact_count_limit' => 50000]);

        $rows = Livewire::test(ProductManager::class)->set('perPage', 2)->set('keyword', $word)->viewData('rows');
        $this->assertInstanceOf(LengthAwarePaginator::class, $rows);
        $this->assertSame(3, $rows->total());
    }

    public function test_the_counted_total_cannot_be_set_by_the_browser(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(ProductManager::class)->set('searchTotal', 999);
    }
}
