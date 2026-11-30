<?php

namespace GP247\Shop\Search;

/**
 * Contract of a product search driver: the built-in `database` index, or an external engine a plugin registers in
 * `gp247-config.shop.search_drivers` (['key' => …, 'label' => …, 'class' => <this interface>]).
 *
 * A driver only proposes product ids: the core filters them again in the database (store, status, stock, language)
 * before anything is shown, falls back to the `database` driver when `search()` throws or is too slow, and builds
 * every document a driver receives — public product fields only. Public API, kept compatible within a major version.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-product-search-driver-contract
 * @aidlc-adr compat-foundation_product-search-driver-contract
 */
interface ProductSearchDriver
{
    /**
     * Find products for a query: at most `$query->limit` product ids, best match first, plus a total for reference.
     *
     * @param ProductSearchQuery $query
     * @return ProductSearchResult Build it with ProductSearchResult::ids().
     */
    public function search(ProductSearchQuery $query): ProductSearchResult;

    /**
     * Store or replace documents (a product was saved, or the index is being rebuilt).
     *
     * @param array<int, SearchDocument> $documents
     * @return void
     */
    public function sync(array $documents): void;

    /**
     * Remove products (deleted).
     *
     * @param array<int, string> $productIds
     * @return void
     */
    public function remove(array $productIds): void;
}
