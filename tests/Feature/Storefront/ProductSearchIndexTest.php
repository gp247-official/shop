<?php

namespace GP247\Shop\Tests\Feature\Storefront;

use GP247\Shop\Models\ShopBrand;
use GP247\Shop\Models\ShopCategory;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Tests\Feature\Compat\Support\ProductSearchFixtures;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 * The storefront search reads the keyword index: word-prefix matching in the language being viewed, accents and
 * spacing of the shopper's keyword do not matter, Japanese needs no spaces, and best matches come first.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-storefront-product-search-index
 * @aidlc-adr compat-foundation_product-search-db-index
 */
class ProductSearchIndexTest extends TestCase
{
    use DatabaseTransactions;
    use ProductSearchFixtures;

    /**
     * Product ids the storefront search returns for a keyword, in display order.
     *
     * @param string $keyword
     * @param string $lang Language being viewed.
     * @param array<int, mixed>|null $sort Sort the shopper picked, or none.
     * @return array<int, string>
     */
    private function storefrontSearch(string $keyword, string $lang = 'en', ?array $sort = null): array
    {
        app()->setLocale($lang);
        $builder = (new ShopProduct)->setLimit(50)->setPaginate()->setKeyword($keyword);
        if ($sort !== null) {
            $builder->setSort($sort);
        }

        return $builder->getData()->getCollection()->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    public function test_a_word_matches_by_its_beginning_but_not_from_the_middle(): void
    {
        $code = $this->searchCode();
        $kettle = $this->makeSearchProduct(['en' => "Electric kettle {$code}"]);
        $this->searchIndexReady();

        $this->assertContains((string) $kettle->id, $this->storefrontSearch("kett {$code}"));
        $this->assertNotContains((string) $kettle->id, $this->storefrontSearch("ettle {$code}"));
    }

    public function test_every_word_of_the_keyword_must_match(): void
    {
        $code = $this->searchCode();
        $blue = $this->makeSearchProduct(['en' => "Blue kettle {$code}"]);
        $red = $this->makeSearchProduct(['en' => "Red kettle {$code}"]);
        $this->searchIndexReady();

        $found = $this->storefrontSearch("blue kettle {$code}");
        $this->assertContains((string) $blue->id, $found);
        $this->assertNotContains((string) $red->id, $found);
    }

    public function test_a_keyword_without_vietnamese_accents_finds_the_accented_name(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['vi' => "Ấm đun nước {$code}", 'en' => "Kettle {$code}"]);
        $this->searchIndexReady();

        $this->assertContains((string) $product->id, $this->storefrontSearch("am dun nuoc {$code}", 'vi'));
        $this->assertContains((string) $product->id, $this->storefrontSearch("ẤM ĐUN {$code}", 'vi'));
    }

    public function test_japanese_text_is_found_without_spaces(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['ja' => "ステンレス電気ケトル {$code}"]);
        $this->searchIndexReady();

        $this->assertContains((string) $product->id, $this->storefrontSearch("電気ケトル {$code}", 'ja'));
        $this->assertContains((string) $product->id, $this->storefrontSearch("ケ {$code}", 'ja'));
        $this->assertNotContains((string) $product->id, $this->storefrontSearch("炊飯 {$code}", 'ja'));
    }

    public function test_half_width_katakana_and_full_width_katakana_find_each_other(): void
    {
        $code = $this->searchCode();
        $halfWidth = $this->makeSearchProduct(['ja' => "ｽﾃﾝﾚｽｹﾄﾙ {$code}"]);
        $fullWidth = $this->makeSearchProduct(['ja' => "電気ケトル {$code}"]);
        $voiced = $this->makeSearchProduct(['ja' => "ﾃﾞﾝｷﾎﾟｯﾄ {$code}"]);
        $this->searchIndexReady();

        $this->assertContains((string) $halfWidth->id, $this->storefrontSearch("ケトル {$code}", 'ja'));
        $this->assertContains((string) $fullWidth->id, $this->storefrontSearch("ｹﾄﾙ {$code}", 'ja'));
        $this->assertContains((string) $voiced->id, $this->storefrontSearch("デンキポット {$code}", 'ja'));
    }

    public function test_hiragana_finds_katakana_and_back(): void
    {
        $code = $this->searchCode();
        $katakana = $this->makeSearchProduct(['ja' => "ケトル {$code}"]);
        $hiragana = $this->makeSearchProduct(['ja' => "おちゃわん {$code}"]);
        $this->searchIndexReady();

        $this->assertContains((string) $katakana->id, $this->storefrontSearch("けとる {$code}", 'ja'));
        $this->assertContains((string) $hiragana->id, $this->storefrontSearch("オチャワン {$code}", 'ja'));
        $this->assertNotContains((string) $hiragana->id, $this->storefrontSearch("けとる {$code}", 'ja'));
    }

    public function test_one_cjk_character_finds_every_product_containing_it(): void
    {
        $code = $this->searchCode();
        $greenTea = $this->makeSearchProduct(['ja' => "緑茶 {$code}"]);
        $teaBowl = $this->makeSearchProduct(['ja' => "茶碗 {$code}"]);
        $kettle = $this->makeSearchProduct(['ja' => "電気ケトル {$code}"]);
        $this->searchIndexReady();

        $found = $this->storefrontSearch("茶 {$code}", 'ja');
        $this->assertContains((string) $greenTea->id, $found);
        $this->assertContains((string) $teaBowl->id, $found);
        $this->assertNotContains((string) $kettle->id, $found);
    }

    public function test_full_width_space_separates_words(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['en' => "Blue kettle {$code}"]);
        $this->searchIndexReady();

        $this->assertContains((string) $product->id, $this->storefrontSearch("blue\u{3000}kettle\u{00A0}{$code}"));
    }

    public function test_only_the_language_being_viewed_is_searched(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['en' => "Kettle {$code}", 'vi' => "Ấm đun {$code}"]);
        $this->searchIndexReady();

        $this->assertNotContains((string) $product->id, $this->storefrontSearch("kettle {$code}", 'vi'));
        $this->assertContains((string) $product->id, $this->storefrontSearch("kettle {$code}", 'en'));
    }

    public function test_sku_keyword_brand_category_and_short_description_are_searched(): void
    {
        $code = $this->searchCode();
        $brand = ShopBrand::create(['name' => "Brandy{$code}", 'alias' => "brandy-{$code}", 'status' => 1, 'sort' => 0, 'store_id' => 1]);
        $category = ShopCategory::create(['alias' => "cat-{$code}", 'status' => 1, 'sort' => 0, 'store_id' => 1]);
        $category->descriptions()->create(['lang' => 'en', 'name' => "Kitchenware{$code}", 'keyword' => '', 'description' => '']);
        $bySku = $this->makeSearchProduct(['en' => 'Plain one'], ['sku' => "SKU-{$code}-001"]);
        $byKeyword = $this->makeSearchProduct(['en' => ['name' => 'Plain two', 'keyword' => "teapot{$code}"]]);
        $byBrand = $this->makeSearchProduct(['en' => 'Plain three'], ['brand_id' => $brand->id]);
        $byCategory = $this->makeSearchProduct(['en' => 'Plain four']);
        $byCategory->categories()->attach($category->id);
        \GP247\Shop\Search\ProductSearch::touch([$byCategory->id]);
        $byDescription = $this->makeSearchProduct(['en' => ['name' => 'Plain five', 'description' => "Made of glass{$code} and steel"]]);
        $this->searchIndexReady();

        $this->assertSame([(string) $bySku->id], $this->storefrontSearch("sku-{$code}"));
        $this->assertSame([(string) $byKeyword->id], $this->storefrontSearch("teapot{$code}"));
        $this->assertSame([(string) $byBrand->id], $this->storefrontSearch("brandy{$code}"));
        $this->assertSame([(string) $byCategory->id], $this->storefrontSearch("kitchenware{$code}"));
        $this->assertSame([(string) $byDescription->id], $this->storefrontSearch("glass{$code}"));
    }

    public function test_long_content_is_not_searched(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['en' => ['name' => 'Plain', 'content' => "<p>Hidden{$code}</p>"]]);
        $this->searchIndexReady();

        $this->assertNotContains((string) $product->id, $this->storefrontSearch("hidden{$code}"));
    }

    public function test_without_a_chosen_sort_name_matches_come_before_description_matches(): void
    {
        $code = $this->searchCode();
        $inDescription = $this->makeSearchProduct(['en' => ['name' => "Other {$code}", 'description' => 'A mug for tea']], ['sort' => 0]);
        $inName = $this->makeSearchProduct(['en' => "Tea mug {$code}"], ['sort' => 9]);
        $this->searchIndexReady();

        $this->assertSame([(string) $inName->id, (string) $inDescription->id], $this->storefrontSearch("mug {$code}"));
    }

    public function test_a_sort_the_shopper_chose_wins_over_relevance(): void
    {
        $code = $this->searchCode();
        $cheap = $this->makeSearchProduct(['en' => ['name' => "Other {$code}", 'description' => 'A mug']], ['price' => 5]);
        $dear = $this->makeSearchProduct(['en' => "Tea mug {$code}"], ['price' => 50]);
        $this->searchIndexReady();

        $this->assertSame([(string) $cheap->id, (string) $dear->id], $this->storefrontSearch("mug {$code}", 'en', ['price', 'asc']));
    }

    public function test_search_combines_with_brand_filter_and_hides_disabled_products(): void
    {
        $code = $this->searchCode();
        $brand = ShopBrand::create(['name' => "B{$code}", 'alias' => "b-{$code}", 'status' => 1, 'sort' => 0, 'store_id' => 1]);
        $withBrand = $this->makeSearchProduct(['en' => "Mug {$code}"], ['brand_id' => $brand->id]);
        $this->makeSearchProduct(['en' => "Mug {$code}"]);
        $this->makeSearchProduct(['en' => "Mug {$code}"], ['brand_id' => $brand->id, 'status' => 0]);
        $this->searchIndexReady();

        app()->setLocale('en');
        $ids = (new ShopProduct)->setLimit(50)->setPaginate()->setKeyword("mug {$code}")->getProductToBrand([$brand->id])
            ->getData()->getCollection()->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->assertSame([(string) $withBrand->id], $ids);
    }

    public function test_without_a_sort_or_filter_only_the_most_relevant_products_are_listed(): void
    {
        config(['gp247-config.shop.search_relevance_window' => 2]);
        $code = $this->searchCode();
        $inName = $this->makeSearchProduct(['en' => "Mug {$code}"]);
        $inKeyword = $this->makeSearchProduct(['en' => ['name' => "Plain {$code}", 'keyword' => 'mug']]);
        $this->makeSearchProduct(['en' => ['name' => "Other {$code}", 'description' => 'a mug']]);
        $this->searchIndexReady();

        app()->setLocale('en');
        $page = (new ShopProduct)->setLimit(50)->setPaginate()->setKeyword("mug {$code}")->getData();
        $this->assertSame([(string) $inName->id, (string) $inKeyword->id], $page->getCollection()->pluck('id')->map(fn ($id) => (string) $id)->all());
        $this->assertSame(2, $page->total());
    }

    public function test_equal_relevance_in_the_window_follows_admin_sort_then_newest(): void
    {
        $code = $this->searchCode();
        $ids = [];
        foreach (['one', 'two', 'three'] as $word) {
            $ids[] = (string) $this->makeSearchProduct(['en' => "Mug {$code} {$word}"])->id;
        }
        // WHY roles by id order: the window used to break ties by product id; giving the lowest id the "older" role
        // makes the expected order differ from the id order whatever ids were generated.
        sort($ids, SORT_STRING);
        [$older, $pinned, $newer] = $ids;
        $table = (new ShopProduct)->getTable();
        $products = \Illuminate\Support\Facades\DB::connection(GP247_DB_CONNECTION)->table($table);
        (clone $products)->where('id', $older)->update(['sort' => 0, 'created_at' => now()->subDays(2)]);
        (clone $products)->where('id', $newer)->update(['sort' => 0, 'created_at' => now()->subDay()]);
        (clone $products)->where('id', $pinned)->update(['sort' => -1, 'created_at' => now()->subDays(3)]);
        $this->searchIndexReady();

        $this->assertSame([$pinned, $newer, $older], $this->storefrontSearch("mug {$code}"));
    }

    public function test_a_brand_filter_or_a_chosen_sort_still_lists_every_match(): void
    {
        config(['gp247-config.shop.search_relevance_window' => 1]);
        $code = $this->searchCode();
        $brand = ShopBrand::create(['name' => "W{$code}", 'alias' => "w-{$code}", 'status' => 1, 'sort' => 0, 'store_id' => 1]);
        $cheap = $this->makeSearchProduct(['en' => "Mug {$code}"], ['brand_id' => $brand->id, 'price' => 5]);
        $dear = $this->makeSearchProduct(['en' => ['name' => "Plain {$code}", 'description' => 'a mug']], ['brand_id' => $brand->id, 'price' => 50]);
        $this->searchIndexReady();

        app()->setLocale('en');
        $byBrand = (new ShopProduct)->setLimit(50)->setPaginate()->setKeyword("mug {$code}")->getProductToBrand([$brand->id])
            ->getData()->getCollection()->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->assertEqualsCanonicalizing([(string) $cheap->id, (string) $dear->id], $byBrand);
        $this->assertSame([(string) $cheap->id, (string) $dear->id], $this->storefrontSearch("mug {$code}", 'en', ['price', 'asc']));
    }

    public function test_an_index_not_built_yet_falls_back_to_the_old_contains_search(): void
    {
        $code = $this->searchCode();
        $kettle = $this->makeSearchProduct(['en' => "Electric kettle{$code}"]);
        $this->searchIndexEmpty();

        $this->assertContains((string) $kettle->id, $this->storefrontSearch("ettle{$code}"));
    }

    public function test_percent_and_underscore_are_plain_characters_in_the_fallback(): void
    {
        $code = $this->searchCode();
        $this->makeSearchProduct(['en' => "Mug {$code}"]);
        $this->searchIndexEmpty();

        $this->assertSame([], $this->storefrontSearch('%'));
        $this->assertSame([], $this->storefrontSearch('_'));
    }

    public function test_a_keyword_of_punctuation_only_is_like_no_keyword(): void
    {
        $code = $this->searchCode();
        $this->makeSearchProduct(['en' => "Mug {$code}"]);
        $this->searchIndexReady();

        app()->setLocale('en');
        $all = (new ShopProduct)->setLimit(1)->setPaginate()->getData()->total();
        $this->assertSame($all, (new ShopProduct)->setLimit(1)->setPaginate()->setKeyword('?!…')->getData()->total());
    }

    public function test_only_the_first_eight_words_are_used(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['en' => "alpha bravo charlie delta echo foxtrot golf {$code}"]);
        $this->searchIndexReady();

        // Words nine and ten match nothing, but only the first eight are used.
        $this->assertContains((string) $product->id, $this->storefrontSearch("alpha bravo charlie delta echo foxtrot golf {$code} nomatchone nomatchtwo"));
        $this->assertNotContains((string) $product->id, $this->storefrontSearch("alpha bravo charlie delta echo foxtrot nomatchone {$code}"));
    }

    public function test_the_search_page_still_renders_its_results(): void
    {
        $code = $this->searchCode();
        $product = $this->makeSearchProduct(['en' => "Searchpage mug {$code}", 'vi' => "Searchpage mug {$code}", 'ja' => "Searchpage mug {$code}"]);
        $this->searchIndexReady();

        $this->get(gp247_route_front('front.search', ['keyword' => "searchpage {$code}"]))
            ->assertOk()
            ->assertSee("Searchpage mug {$code}");
    }
}

