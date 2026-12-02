<?php

namespace GP247\Shop\Tests\Feature\Compat\Support;

use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Models\ShopProductDescription;
use GP247\Shop\Search\IndexState;
use GP247\Shop\Search\ProductSearch;
use Illuminate\Support\Facades\DB;

/**
 * Fixtures of the product search tests: products with a text per language, the index state, and the end of a request
 * (the index is written after the response, so a test flushes pending updates where a request would have ended).
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-product-search-index-schema
 */
trait ProductSearchFixtures
{
    /**
     * A short code unique to this test, used inside product texts so other rows of the test database never match.
     *
     * @return string Lower-case letters only (a word of its own after tokenization).
     */
    protected function searchCode(): string
    {
        $code = 'q';
        for ($i = 0; $i < 9; $i++) {
            $code .= chr(random_int(97, 122));
        }

        return $code;
    }

    /**
     * Create an active product of the root store with a description per language.
     *
     * @param array<string, array<string, string>|string> $texts lang => name, or lang => [name, keyword, description].
     * @param array<string, mixed> $overrides Product column overrides.
     * @return ShopProduct
     */
    protected function makeSearchProduct(array $texts, array $overrides = []): ShopProduct
    {
        $product = ShopProduct::create(array_merge([
            'sku' => 'ZS-' . strtoupper(uniqid()), 'alias' => 'zs-' . uniqid(), 'price' => 10, 'cost' => 5, 'stock' => 100,
            'status' => 1, 'approve' => 1, 'kind' => 0, 'sort' => 0,
            'store_id' => defined('GP247_STORE_ID_ROOT') ? GP247_STORE_ID_ROOT : 1,
        ], $overrides));
        foreach ($texts as $lang => $text) {
            $text = is_array($text) ? $text : ['name' => $text];
            ShopProductDescription::insert([
                'product_id' => $product->id, 'lang' => $lang, 'name' => $text['name'] ?? '',
                'keyword' => $text['keyword'] ?? '', 'description' => $text['description'] ?? '', 'content' => $text['content'] ?? '',
            ]);
        }
        // WHY touch again: descriptions are written with the query builder after the model save, as the product form
        // does; the writer then touches the product (ProductWriter), which this mirrors.
        ProductSearch::touch([$product->id]);

        return $product;
    }

    /**
     * Make sure the catalog holds at least this many products, so a test that rebuilds in slices does not depend on the
     * products a test database happens to have (a fresh installation has none).
     *
     * @param int $count
     * @return void
     */
    protected function atLeastProducts(int $count): void
    {
        for ($i = ShopProduct::count(); $i < $count; $i++) {
            $this->makeSearchProduct(['en' => 'Catalog filler ' . $this->searchCode()]);
        }
    }

    /**
     * Mark the index ready and write every pending update, as the end of the request would.
     *
     * @return void
     */
    protected function searchIndexReady(): void
    {
        IndexState::set(IndexState::READY);
        ProductSearch::flush();
    }

    /**
     * Mark the index as not built yet (searches fall back to LIKE).
     *
     * @return void
     */
    protected function searchIndexEmpty(): void
    {
        ProductSearch::flush();
        IndexState::set(IndexState::EMPTY);
    }

    /**
     * Refuse every data-changing statement on the configuration table for the rest of the test, the way a read-only
     * database or a guard that keeps an area view-only does.
     *
     * @return \ArrayObject<string, int> `refused` counts the statements turned away.
     */
    protected function refuseConfigWrites(): \ArrayObject
    {
        $seen = new \ArrayObject(['refused' => 0]);
        $table = GP247_DB_PREFIX . 'admin_config';
        DB::connection(GP247_DB_CONNECTION)->beforeExecuting(function (string $sql) use ($seen, $table): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $sql) && str_contains($sql, $table)) {
                $seen['refused']++;
                throw new \RuntimeException('The configuration cannot be written.');
            }
        });

        return $seen;
    }
}
