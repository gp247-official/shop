<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Product search index tables on an existing site: shop_search_term, shop_search_doc, shop_search_posting — the same
 * definition as a fresh install (GP247\Shop\Search\SearchIndexSchema). Add-only and idempotent: a table already there
 * is left as it is, no existing table or row is touched, nothing is inserted. The index stays empty until the owner
 * rebuilds it (Configuration › Search, or `php artisan gp247:shop-search-index`); searches use the former LIKE meanwhile.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-product-search-index-schema
 * @aidlc-adr compat-foundation_product-search-db-index, compat-foundation_public-release-migration-policy
 */
return new class extends Migration
{
    /**
     * Create the missing index tables.
     *
     * @return void
     */
    public function up()
    {
        \GP247\Shop\Search\SearchIndexSchema::create(Schema::connection(GP247_DB_CONNECTION));
    }

    /**
     * Drops only the three index tables (they hold derived data: a rebuild recreates it).
     *
     * @return void
     */
    public function down()
    {
        \GP247\Shop\Search\SearchIndexSchema::drop(Schema::connection(GP247_DB_CONNECTION));
    }
};
