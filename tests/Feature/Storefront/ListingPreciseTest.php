<?php

namespace GP247\Shop\Tests\Feature\Storefront;

use GP247\Front\Testing\InteractsWithFrontStore;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Search\IndexState;
use GP247\Shop\Search\ProductSearchHealthCheck;
use GP247\Shop\Search\SearchIndexer;
use GP247\Shop\Search\Tokenizer;
use GP247\Shop\Tests\Feature\Compat\Support\ProductSearchFixtures;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopProducts;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Product lists answer exactly what was asked: open price ranges, pages that never repeat a
 * product, codes with one-character parts, a search queue one bad product cannot block, and a
 * "recently viewed" cookie of bounded size.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-storefront-listing-precise
 */
class ListingPreciseTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithFrontStore;
    use MakesShopProducts;
    use ProductSearchFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFrontStore();
        Cache::forget(SearchIndexer::FAILED_KEY);
        Cache::forget(SearchIndexer::STALE_FLAG);
    }

    protected function tearDown(): void
    {
        Cache::forget(SearchIndexer::FAILED_KEY);
        Cache::forget(SearchIndexer::STALE_FLAG);
        $this->tearDownFrontStore();
        parent::tearDown();
    }

    /** @return array<int, string> */
    private function listed(string $brand, ?string $range = null, int $page = 1, int $limit = 50): array
    {
        request()->merge(['page' => $page]);
        $query = (new ShopProduct)->getProductToBrand([$brand]);
        if ($range !== null) {
            $query->setRangePrice($range);
        }

        return $query->buildQuery()->forPage($page, $limit)->get()->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    public function test_either_end_of_a_price_range_filters_on_its_own(): void
    {
        $brand = (string) \Illuminate\Support\Str::uuid();
        [$low, $mid, $high] = array_map(fn ($price) => (string) $this->makeProduct('ZZ Price', ['price' => $price, 'brand_id' => $brand])->id, [50, 150, 900]);

        $this->assertEqualsCanonicalizing([$mid, $high], $this->listed($brand, '100__0'));
        $this->assertEqualsCanonicalizing([$mid, $high], $this->listed($brand, '100__'));
        $this->assertEqualsCanonicalizing([$low, $mid], $this->listed($brand, '0__200'));
        $this->assertEqualsCanonicalizing([$mid], $this->listed($brand, '100__200'));
        $this->assertCount(3, $this->listed($brand, 'x__y'));
    }

    public function test_pages_of_products_imported_in_the_same_second_neither_repeat_nor_miss_any(): void
    {
        $brand = (string) \Illuminate\Support\Str::uuid();
        $ids = [];
        for ($i = 0; $i < 9; $i++) {
            $ids[] = (string) $this->makeProduct('ZZ Same Second', ['brand_id' => $brand, 'sort' => 0])->id;
        }
        ShopProduct::whereIn('id', $ids)->update(['created_at' => '2026-01-01 00:00:00']);
        sort($ids);

        $this->assertSame($ids, [...$this->listed($brand, null, 1, 4), ...$this->listed($brand, null, 2, 4), ...$this->listed($brand, null, 3, 4)]);
    }

    public function test_a_code_with_one_character_parts_finds_that_code(): void
    {
        $this->assertSame('sample21', Tokenizer::codeTerm('SAMPLE-2-1'));
        foreach (['t-shirt', 'SAMPLE 2 1', 'ZZ-BYSKU-001', 'sample', '7'] as $words) {
            $this->assertNull(Tokenizer::codeTerm($words), $words);
        }
        if (!IndexState::available()) {
            $this->markTestSkipped('search tables missing');
        }
        IndexState::set(IndexState::READY);
        $code = strtoupper($this->searchCode());
        $wanted = $this->makeSearchProduct(['en' => 'Alpha'], ['sku' => $code . '-2-1']);
        $other = $this->makeSearchProduct(['en' => 'Beta'], ['sku' => $code . '-3-4']);
        \GP247\Shop\Search\ProductSearch::flush();

        $this->assertSame([(string) $wanted->id], $this->found($code . '-2-1'));
        // No such code: every product with the words, as before.
        $this->assertEqualsCanonicalizing([(string) $wanted->id, (string) $other->id], $this->found($code . '-9-9'));
    }

    /** @return array<int, string> */
    private function found(string $keyword): array
    {
        app()->setLocale('en');

        return (new ShopProduct)->setKeyword($keyword)->buildQuery()->get()->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    public function test_a_product_that_cannot_be_indexed_does_not_block_the_others_and_is_reported(): void
    {
        if (!IndexState::available()) {
            $this->markTestSkipped('search tables missing');
        }
        IndexState::set(IndexState::READY);
        $docs = DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'shop_search_doc');
        $bad = (string) $this->makeProduct('ZZ Bad')->id;
        $good = (string) $this->makeProduct('ZZ Good')->id;
        \GP247\Shop\Search\ProductSearch::flush();
        $docs->clone()->update(['stale' => 0]);
        $indexer = new class ($bad) extends SearchIndexer {
            /** @var array<int, array<int, string>> */
            public array $calls = [];

            public function __construct(private readonly string $bad)
            {
            }

            public function index(array $productIds): array
            {
                $this->calls[] = $productIds;
                if (in_array($this->bad, $productIds, true)) {
                    throw new \RuntimeException('bad text');
                }

                return parent::index($productIds);
            }
        };
        $indexer->markStale([$bad, $good]);

        $done = $indexer->indexStaleIds();

        $this->assertSame([$good], $done['indexed']);
        $this->assertSame(1, $docs->clone()->where('stale', 1)->count());
        $this->assertSame(1, $indexer->failedCount());
        $this->assertTrue($indexer->hasStale(), 'it is tried again later');

        // Not again right away: it waits, and new changes go through.
        $indexer->calls = [];
        $indexer->markStale([$good]);
        $this->assertSame([$good], $indexer->indexStaleIds()['indexed']);
        $this->assertSame([[$good]], $indexer->calls);

        $alert = (new ProductSearchHealthCheck())->evaluate();
        $this->assertStringContainsString('1 product(s) could not be indexed', json_encode($alert->toArray()));

        // Saved again and indexed: no longer reported.
        (new SearchIndexer())->index([$bad]);
        $this->assertSame(0, $indexer->failedCount());
    }

    public function test_trouble_with_the_whole_batch_is_not_blamed_on_the_products(): void
    {
        if (!IndexState::available()) {
            $this->markTestSkipped('search tables missing');
        }
        $indexer = new class extends SearchIndexer {
            public function index(array $productIds): array
            {
                throw new \RuntimeException('database gone');
            }
        };
        $indexer->markStale([(string) $this->makeProduct('ZZ A')->id, (string) $this->makeProduct('ZZ B')->id]);

        try {
            $indexer->indexStaleIds();
            $this->fail('the failure must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('database gone', $e->getMessage());
        }
        $this->assertSame([], (array) Cache::get(SearchIndexer::FAILED_KEY, []));
    }

    public function test_the_recently_viewed_cookie_keeps_twelve_products_and_shortens_an_old_one(): void
    {
        $product = $this->makeProduct('ZZ Viewed');
        $long = [];
        for ($i = 0; $i < 40; $i++) {
            $long[(string) \Illuminate\Support\Str::uuid()] = sprintf('2026-01-01 00:%02d:00', $i);
        }

        $response = $this->withCookie('productsLastView', json_encode($long))->get($product->getUrl())->assertOk();

        $kept = json_decode($response->getCookie('productsLastView')->getValue(), true);
        $this->assertCount(12, $kept);
        $this->assertSame((string) $product->id, array_key_first($kept));
        $this->assertSame(array_slice(array_reverse(array_keys($long)), 0, 11), array_slice(array_keys($kept), 1));
    }
}
