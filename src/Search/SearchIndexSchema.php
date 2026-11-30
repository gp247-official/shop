<?php

namespace GP247\Shop\Search;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/**
 * Definition of the three product search index tables, shared by the install migration and the upgrade migration so
 * a fresh install and an upgraded site get the same columns and indexes (MC-fresh-install-upgrade-equivalence).
 *
 * - shop_search_term    : dictionary — term (unique, binary collation on MySQL / MariaDB so `ア`, `あ` and `a`, `á`
 *                         stay distinct terms) → numeric id;
 * - shop_search_doc     : product_id (unique) → numeric id, indexed_at, stale flag;
 * - shop_search_posting : (term_id, lang, doc_id) primary key, weight; index (doc_id) to replace a product's postings.
 *
 * Numeric keys keep the postings small (NFR-SCAL-product-search-index-size). Creates only what is missing; drops only
 * these three tables.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-product-search-index-schema
 * @aidlc-adr compat-foundation_product-search-db-index
 */
final class SearchIndexSchema
{
    public const TABLES = ['shop_search_term', 'shop_search_doc', 'shop_search_posting'];

    /**
     * Create the tables that do not exist yet.
     *
     * @param Builder $schema Schema builder of the GP247 connection.
     * @return void
     */
    public static function create(Builder $schema): void
    {
        $mysql = in_array($schema->getConnection()->getDriverName(), ['mysql', 'mariadb'], true);
        if (!$schema->hasTable(GP247_DB_PREFIX . 'shop_search_term')) {
            $schema->create(GP247_DB_PREFIX . 'shop_search_term', function (Blueprint $table) use ($mysql) {
                $table->increments('id');
                $term = $table->string('term', Tokenizer::MAX_TERM);
                if ($mysql) {
                    $term->charset('utf8mb4')->collation('utf8mb4_bin');
                }
                $table->unique('term');
            });
        }
        if (!$schema->hasTable(GP247_DB_PREFIX . 'shop_search_doc')) {
            $schema->create(GP247_DB_PREFIX . 'shop_search_doc', function (Blueprint $table) {
                $table->increments('id');
                $table->string('product_id', 36)->unique();
                $table->dateTime('indexed_at')->nullable();
                $table->tinyInteger('stale')->default(0)->index();
            });
        }
        if (!$schema->hasTable(GP247_DB_PREFIX . 'shop_search_posting')) {
            $schema->create(GP247_DB_PREFIX . 'shop_search_posting', function (Blueprint $table) {
                $table->unsignedInteger('term_id');
                $table->string('lang', 10);
                $table->unsignedInteger('doc_id');
                $table->unsignedTinyInteger('weight')->default(0);
                $table->primary(['term_id', 'lang', 'doc_id']);
                $table->index('doc_id');
            });
        }
        IndexState::refresh();
    }

    /**
     * Drop the three tables (nothing else).
     *
     * @param Builder $schema
     * @return void
     */
    public static function drop(Builder $schema): void
    {
        foreach (array_reverse(self::TABLES) as $name) {
            $schema->dropIfExists(GP247_DB_PREFIX . $name);
        }
        IndexState::refresh();
    }
}
