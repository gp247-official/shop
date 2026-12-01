<?php

namespace GP247\Shop\Tests\Feature\Storefront;

use GP247\Front\Models\FrontLayoutBlock;
use GP247\Shop\Admin\Database\Seeders\DataShopDefaultSeeder;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The home page lists "new products" once: the shop seeder does not add the block when the
 * template already shows it, the upgrade migration removes the copy older installs got, and
 * the product table has the indexes the storefront lists read by.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-storefront-catalog-listing-scales
 * @aidlc-adr storefront_catalog-listing-query
 */
class ProductHomeBlockOnceTest extends TestCase
{
    use DatabaseTransactions;

    private const CLEANUP = '/src/Admin/Database/Migrations/upgrade/2026_12_01_215930_remove_duplicate_product_home_block.php';

    /**
     * Insert a home-page "new products" block row.
     *
     * @param string $storeId
     * @param string $template
     * @param string $name
     * @param int $status
     * @return string Row id.
     */
    private function block(string $storeId, string $template, string $name, int $status = 1, string $position = 'bottom'): string
    {
        $id = (string) Str::orderedUuid();
        FrontLayoutBlock::insert([
            'id' => $id, 'name' => $name, 'position' => $position, 'page' => 'front_home',
            'text' => 'shop_product_home', 'type' => 'view', 'sort' => 5, 'status' => $status,
            'template' => $template, 'store_id' => $storeId,
        ]);

        return $id;
    }

    /**
     * @param string $storeId
     * @return array<int, string> Names of the store's home-page "new products" blocks.
     */
    private function names(string $storeId): array
    {
        return FrontLayoutBlock::where('store_id', $storeId)->where('text', 'shop_product_home')
            ->where('page', 'front_home')
            ->pluck('name')->sort(SORT_STRING | SORT_FLAG_CASE)->values()->all();
    }

    /**
     * @return void
     */
    private function runCleanup(): void
    {
        $migration = require dirname(__DIR__, 3) . self::CLEANUP;
        $migration->up();
    }

    public function test_the_shop_seeder_does_not_add_the_block_when_the_template_already_shows_it(): void
    {
        $template = \GP247\Core\Models\AdminStore::find(GP247_STORE_ID_ROOT)->template;
        FrontLayoutBlock::where('store_id', GP247_STORE_ID_ROOT)->where('text', 'shop_product_home')->delete();
        $this->block(GP247_STORE_ID_ROOT, $template, 'Product home (' . $template . ')');

        (new DataShopDefaultSeeder())->run();

        $this->assertSame(['Product home (' . $template . ')'], $this->names(GP247_STORE_ID_ROOT));
    }

    public function test_the_shop_seeder_adds_the_block_when_the_template_does_not_show_it(): void
    {
        FrontLayoutBlock::where('store_id', GP247_STORE_ID_ROOT)->where('text', 'shop_product_home')->delete();

        (new DataShopDefaultSeeder())->run();

        $this->assertSame(['Product Home (Shop Package)'], $this->names(GP247_STORE_ID_ROOT));
    }

    public function test_the_upgrade_removes_the_shop_copy_and_keeps_the_template_block(): void
    {
        $this->block('zz-store-dup', 'ZZTheme', 'Product home (ZZTheme)');
        $this->block('zz-store-dup', 'ZZTheme', 'Product Home (Shop Package)');
        $this->block('zz-store-top', 'ZZTheme', 'New products', 1, 'top');
        $this->block('zz-store-top', 'ZZTheme', 'Product Home (Shop Package)');

        $this->runCleanup();
        $this->assertSame(['Product home (ZZTheme)'], $this->names('zz-store-dup'));
        $this->assertSame(['New products'], $this->names('zz-store-top'), 'a template block in another position also counts');

        $this->runCleanup();
        $this->assertSame(['Product home (ZZTheme)'], $this->names('zz-store-dup'), 'running it again changes nothing');
    }

    public function test_the_upgrade_keeps_the_shop_block_when_it_is_the_only_one_shown(): void
    {
        $this->block('zz-store-alone', 'ZZTheme', 'Product Home (Shop Package)');
        $this->block('zz-store-off', 'ZZTheme', 'Product home (ZZTheme)', 0);
        $this->block('zz-store-off', 'ZZTheme', 'Product Home (Shop Package)');
        $this->block('zz-store-other', 'ZZTheme', 'Product Home (Shop Package)');
        $this->block('zz-store-other', 'OtherTheme', 'Product home (OtherTheme)');

        $this->runCleanup();

        $this->assertSame(['Product Home (Shop Package)'], $this->names('zz-store-alone'));
        $this->assertSame(['Product Home (Shop Package)', 'Product home (ZZTheme)'], $this->names('zz-store-off'), 'a disabled template block does not count');
        $this->assertSame(['Product home (OtherTheme)', 'Product Home (Shop Package)'], $this->names('zz-store-other'), 'another template does not count');
    }

    public function test_the_product_table_has_the_listing_indexes(): void
    {
        $table = GP247_DB_PREFIX . 'shop_product';
        $schema = Schema::connection(GP247_DB_CONNECTION);

        $this->assertTrue($schema->hasIndex($table, GP247_DB_PREFIX . 'shop_product_listing_new_index'));
        $this->assertTrue($schema->hasIndex($table, GP247_DB_PREFIX . 'shop_product_listing_sort_index'));
    }
}
