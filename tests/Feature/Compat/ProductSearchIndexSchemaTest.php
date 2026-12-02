<?php

namespace GP247\Shop\Tests\Feature\Compat;

use GP247\Shop\Admin\Models\AdminProduct;
use GP247\Shop\Models\ShopBrand;
use GP247\Shop\Models\ShopCategory;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Models\ShopProductDescription;
use GP247\Shop\Search\DatabaseDriver;
use GP247\Shop\Search\IndexState;
use GP247\Shop\Search\ProductSearch;
use GP247\Shop\Search\ProductSearchQuery;
use GP247\Shop\Search\SearchIndexer;
use GP247\Shop\Services\Catalog\ProductDuplicator;
use GP247\Shop\Services\Catalog\ProductWriter;
use GP247\Shop\Services\Catalog\WriteContext;
use GP247\Shop\Tests\Feature\Compat\Support\ProductSearchFixtures;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The product keyword index lives in three tables of gp247/shop and follows every known way a product is written.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-product-search-index-schema
 * @aidlc-adr compat-foundation_product-search-db-index
 */
class ProductSearchIndexSchemaTest extends TestCase
{
    use DatabaseTransactions;
    use ProductSearchFixtures;

    private function t(string $name): string
    {
        return GP247_DB_PREFIX . $name;
    }

    /**
     * Postings of a product: lang => term => weight.
     *
     * @param string $productId
     * @return array<string, array<string, int>>
     */
    private function postings(string $productId): array
    {
        $rows = DB::connection(GP247_DB_CONNECTION)->table($this->t('shop_search_posting') . ' as p')
            ->join($this->t('shop_search_doc') . ' as d', 'd.id', '=', 'p.doc_id')
            ->join($this->t('shop_search_term') . ' as t', 't.id', '=', 'p.term_id')
            ->where('d.product_id', $productId)->get(['p.lang', 't.term', 'p.weight']);
        $out = [];
        foreach ($rows as $row) {
            $out[$row->lang][$row->term] = (int) $row->weight;
        }

        return $out;
    }

    /**
     * Product ids a keyword finds through the search service (all languages).
     *
     * @param string $keyword
     * @return array<int, string>
     */
    private function found(string $keyword): array
    {
        app()->setLocale('en');
        return (new ShopProduct)->setLimit(50)->setPaginate()->setKeyword($keyword)->getData()->getCollection()
            ->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    public function test_the_three_index_tables_exist_with_their_keys(): void
    {
        $schema = Schema::connection(GP247_DB_CONNECTION);
        $this->assertTrue($schema->hasColumns($this->t('shop_search_term'), ['id', 'term']));
        $this->assertTrue($schema->hasColumns($this->t('shop_search_doc'), ['id', 'product_id', 'indexed_at', 'stale']));
        $this->assertTrue($schema->hasColumns($this->t('shop_search_posting'), ['term_id', 'doc_id', 'lang', 'weight']));
        $this->assertTrue($schema->hasIndex($this->t('shop_search_term'), ['term'], 'unique'));
        $this->assertTrue($schema->hasIndex($this->t('shop_search_doc'), ['product_id'], 'unique'));
        $this->assertTrue($schema->hasIndex($this->t('shop_search_posting'), ['term_id', 'lang', 'doc_id'], 'primary'));
        $this->assertTrue($schema->hasIndex($this->t('shop_search_posting'), ['doc_id']));
    }

    public function test_the_upgrade_migration_only_creates_missing_tables(): void
    {
        $root = dirname(__DIR__, 3) . '/src';
        $files = glob($root . '/Admin/Database/Migrations/upgrade/*_create_shop_product_search_tables.php');
        $this->assertCount(1, $files);
        // Install and upgrade share one definition, so both get the same columns and indexes.
        $this->assertStringContainsString('SearchIndexSchema::create', (string) file_get_contents($files[0]));
        $this->assertStringContainsString('SearchIndexSchema::create', (string) file_get_contents($root . '/Admin/Database/Migrations/00_00_00_create_tables_shop.php'));
        $definition = (string) file_get_contents($root . '/Search/SearchIndexSchema.php');
        foreach (['shop_search_term', 'shop_search_doc', 'shop_search_posting'] as $table) {
            $this->assertStringContainsString("hasTable(GP247_DB_PREFIX . '{$table}')", $definition);
        }
        // Tables are already there: running up() again changes nothing and throws nothing.
        (require $files[0])->up();
        $this->assertTrue(Schema::connection(GP247_DB_CONNECTION)->hasTable($this->t('shop_search_posting')));
    }

    public function test_a_product_is_indexed_per_language_with_the_highest_field_weight(): void
    {
        $code = $this->searchCode();
        $words = implode(' ', array_map(fn ($i) => "w{$i}", range(1, 80)));
        $product = $this->makeSearchProduct([
            'en' => ['name' => "Kettle {$code}", 'keyword' => "kettle, steel{$code}", 'description' => "kettle {$words}", 'content' => "<p>body{$code}</p>"],
            'vi' => ['name' => "Ấm đun {$code}"],
        ], ['sku' => "SK-{$code}-9", 'alias' => "slug-{$code}"]);
        $this->searchIndexReady();

        $postings = $this->postings((string) $product->id);
        $this->assertSame(10, $postings['en']['kettle']);
        $this->assertSame(6, $postings['en']["steel{$code}"]);
        $this->assertSame(8, $postings['en']['sk']);
        $this->assertSame(8, $postings['en']["sk{$code}9"]);
        $this->assertSame(8, $postings['vi']['slug']);
        $this->assertSame(10, $postings['vi']['dun']);
        $this->assertArrayHasKey('w63', $postings['en']);
        $this->assertArrayNotHasKey('w64', $postings['en']);
        $this->assertArrayNotHasKey("body{$code}", $postings['en']);
        $this->assertArrayNotHasKey('ja', $postings);
    }

    public function test_saving_through_the_product_writer_reindexes_the_product(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['en' => "Oldname{$code}"]);
        $this->searchIndexReady();

        app(ProductWriter::class)->save(new WriteContext((string) $product->store_id), [
            'descriptions' => ['en' => ['name' => "Newname{$code}", 'keyword' => '', 'description' => '']],
        ], (string) $product->id, ['validated' => true]);
        ProductSearch::flush();

        $this->assertSame([(string) $product->id], $this->found("newname{$code}"));
        $this->assertSame([], $this->found("oldname{$code}"));
    }

    public function test_a_duplicated_product_is_indexed(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['en' => "Twin{$code}"]);
        $this->searchIndexReady();

        $copy = app(ProductDuplicator::class)->duplicate(new WriteContext((string) $product->store_id), (string) $product->id);
        $copy->update(['status' => 1]);
        ProductSearch::flush();

        $this->assertEqualsCanonicalizing([(string) $product->id, (string) $copy->id], $this->found("twin{$code}"));
    }

    public function test_texts_written_by_the_legacy_admin_model_are_indexed(): void
    {
        $code = $this->searchCode();
        $this->searchIndexReady();
        $product = AdminProduct::createProductAdmin(['sku' => "LG-{$code}", 'alias' => "lg-{$code}", 'price' => 1, 'status' => 1, 'approve' => 1, 'store_id' => 1]);
        AdminProduct::insertDescriptionAdmin([['product_id' => $product->id, 'lang' => 'en', 'name' => "Legacy{$code}", 'keyword' => '', 'description' => '', 'content' => '']]);
        ProductSearch::flush();

        $this->assertSame([(string) $product->id], $this->found("legacy{$code}"));
    }

    public function test_a_deleted_product_leaves_the_index(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['en' => "Gone{$code}"]);
        $this->searchIndexReady();
        $id = (string) $product->id;

        $product->delete();
        ProductSearch::flush();

        $this->assertSame(0, DB::connection(GP247_DB_CONNECTION)->table($this->t('shop_search_doc'))->where('product_id', $id)->count());
        $this->assertSame([], $this->postings($id));
    }

    public function test_renaming_a_brand_marks_its_products_and_a_search_reindexes_a_slice(): void
    {
        $code = $this->searchCode();
        $brand = ShopBrand::create(['name' => "Oldbrand{$code}", 'alias' => "ob-{$code}", 'status' => 1, 'sort' => 0, 'store_id' => 1]);
        $product = $this->makeSearchProduct(['en' => 'Plain'], ['brand_id' => $brand->id]);
        $this->searchIndexReady();

        $brand->update(['name' => "Newbrand{$code}"]);
        $stale = DB::connection(GP247_DB_CONNECTION)->table($this->t('shop_search_doc'))->where('product_id', $product->id)->value('stale');
        $this->assertSame(1, (int) $stale);

        $this->found("anything{$code}");
        ProductSearch::flush();
        $this->assertSame([(string) $product->id], $this->found("newbrand{$code}"));
    }

    public function test_renaming_a_category_marks_its_products_stale(): void
    {
        $code = $this->searchCode();
        $category = ShopCategory::create(['alias' => "c-{$code}", 'status' => 1, 'sort' => 0, 'store_id' => 1]);
        $product = $this->makeSearchProduct(['en' => 'Plain']);
        $product->categories()->attach($category->id);
        ProductSearch::touch([$product->id]);
        $this->searchIndexReady();

        $category->descriptions()->create(['lang' => 'en', 'name' => "Renamed{$code}", 'keyword' => '', 'description' => '']);

        $stale = DB::connection(GP247_DB_CONNECTION)->table($this->t('shop_search_doc'))->where('product_id', $product->id)->value('stale');
        $this->assertSame(1, (int) $stale);
    }

    public function test_an_indexing_failure_never_fails_the_save_and_marks_the_product(): void
    {
        $code = $this->searchCode();
        $this->searchIndexReady();
        $this->app->instance(SearchIndexer::class, new class extends SearchIndexer {
            public function index(array $productIds): array
            {
                throw new \RuntimeException('index down');
            }
        });

        $product = $this->makeSearchProduct(['en' => "Saved{$code}"]);
        ProductSearch::flush();

        $this->assertTrue(ShopProduct::whereKey($product->id)->exists());
        $stale = DB::connection(GP247_DB_CONNECTION)->table($this->t('shop_search_doc'))->where('product_id', $product->id)->value('stale');
        $this->assertSame(1, (int) $stale);
    }

    public function test_the_state_is_inferred_when_never_written(): void
    {
        IndexState::forget();
        $products = ShopProduct::count();
        $docs = DB::connection(GP247_DB_CONNECTION)->table($this->t('shop_search_doc'))->count();

        $this->assertSame($docs >= $products ? IndexState::READY : IndexState::EMPTY, IndexState::state());
    }

    public function test_the_state_is_answered_even_when_it_cannot_be_stored(): void
    {
        IndexState::forget();
        $products = ShopProduct::count();
        $docs = DB::connection(GP247_DB_CONNECTION)->table($this->t('shop_search_doc'))->count();
        $expected = $docs >= $products ? IndexState::READY : IndexState::EMPTY;
        $seen = $this->refuseConfigWrites();

        $this->assertSame($expected, IndexState::state());
        $this->assertSame($expected, IndexState::state());
        // The inferred value is kept for the request: one attempt to store it, not one per read.
        $this->assertSame(1, $seen['refused']);
    }

    public function test_the_state_says_how_many_products_are_indexed(): void
    {
        $code = $this->searchCode();
        $this->makeSearchProduct(['en' => "Counted{$code}"]);
        $this->searchIndexReady();

        $status = app(SearchIndexer::class)->status();
        $this->assertSame(IndexState::READY, $status['state']);
        $this->assertSame(ShopProduct::count(), $status['products']);
        $this->assertGreaterThanOrEqual(1, $status['indexed']);
        $this->assertArrayHasKey('stale', $status);
        $this->assertArrayHasKey('built_at', $status);
    }

    public function test_a_cjk_run_is_indexed_as_pairs_and_single_characters(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['ja' => "緑茶 {$code}"]);
        $this->searchIndexReady();

        $postings = $this->postings((string) $product->id)['ja'];
        foreach (['緑茶', '緑', '茶'] as $term) {
            $this->assertSame(10, $postings[$term] ?? null, $term);
        }
    }

    /**
     * Rows (product_id => score) the database driver answers for a keyword.
     *
     * @param DatabaseDriver $driver
     * @param string         $keyword
     * @param string         $context
     * @return array<string, int>
     */
    private function driverRows(DatabaseDriver $driver, string $keyword, string $context): array
    {
        $result = $driver->search(ProductSearchQuery::make($keyword, 'en', null, $context));
        $rows = $result->subquery ? $result->subquery->get() : collect();
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->product_id] = (int) $row->score;
        }
        ksort($out);

        return $out;
    }

    public function test_a_rare_word_with_a_common_word_finds_the_same_products_and_scores_as_the_full_query(): void
    {
        $rare = $this->searchCode();
        $common = $this->searchCode();
        for ($i = 0; $i < 4; $i++) {
            $this->makeSearchProduct(['en' => "Kettle {$common}"]);
        }
        $both = $this->makeSearchProduct(['en' => ['name' => "{$rare} lamp", 'keyword' => $common]]);
        // The common word only in the SKU (indexed in every language and in the neutral one the admin also reads).
        $bySku = $this->makeSearchProduct(['en' => "{$rare} desk"], ['sku' => strtoupper($common) . '-7']);
        $this->searchIndexReady();

        // A cap of 2: the rare word (2 postings) restricts the common one (5 or more).
        $restricting = new class extends DatabaseDriver {
            public const RARE_TERM_CAP = 2;
        };
        // A cap of 0: no word is ever rare — the full query of every branch.
        $full = new class extends DatabaseDriver {
            public const RARE_TERM_CAP = 0;
        };
        $expected = [
            ProductSearchQuery::CONTEXT_STOREFRONT => [(string) $both->id, (string) $bySku->id],
            ProductSearchQuery::CONTEXT_ADMIN => [(string) $both->id, (string) $bySku->id],
        ];
        foreach ($expected as $context => $ids) {
            $sql = [];
            DB::connection(GP247_DB_CONNECTION)->listen(function ($query) use (&$sql) {
                $sql[] = strtolower($query->sql);
            });
            $rows = $this->driverRows($restricting, "{$rare} {$common}", $context);
            $restricted = array_filter($sql, fn ($q) => str_contains($q, 'use index'));
            $sql = [];

            sort($ids);
            $this->assertSame($ids, array_keys($rows), $context);
            $this->assertSame($this->driverRows($full, "{$rare} {$common}", $context), $rows, "{$context}: same scores as the full query");
            if (in_array(DB::connection(GP247_DB_CONNECTION)->getDriverName(), ['mysql', 'mariadb'], true)) {
                $this->assertNotEmpty($restricted, "{$context}: the common word is read only for the rare word's products");
            }
        }
    }
}
