<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes on `shop_product` that match the two orders of the storefront product lists: newest
 * first (`created_at` desc, then `sort`) and the default order (`sort`, then `created_at` desc),
 * after the visibility filter (`status`, `approve`). With them a list reads the first rows of the
 * index and stops at the page size instead of sorting the whole catalog.
 *
 * Idempotent and add-only: no data is touched; a missing table or an index already there is left
 * as it is. MySQL 8 and MariaDB 10.8+ use the descending column; older servers accept the syntax
 * and build an ascending index (lists still filter by it, the sort is done in memory). InnoDB
 * builds it online; run it out of peak hours on a very large shop.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-storefront-catalog-listing-scales
 * @aidlc-adr storefront_catalog-listing-query
 */
return new class extends Migration
{
    /**
     * Index name suffix => [columns as SQL, column names].
     *
     * @return array<string, array{0: string, 1: string[]}>
     */
    private function indexes(): array
    {
        return [
            'shop_product_listing_new_index' => ['status, approve, created_at DESC, sort', ['status', 'approve', 'created_at', 'sort']],
            'shop_product_listing_sort_index' => ['status, approve, sort, created_at DESC', ['status', 'approve', 'sort', 'created_at']],
        ];
    }

    /**
     * Add the listing indexes when the table exists and does not have them yet.
     *
     * @return void
     */
    public function up()
    {
        $schema = Schema::connection(GP247_DB_CONNECTION);
        $table = GP247_DB_PREFIX . 'shop_product';
        if (!$schema->hasTable($table)) {
            return;
        }
        foreach ($this->indexes() as $name => [$sql, $columns]) {
            if (!$schema->hasIndex($table, GP247_DB_PREFIX . $name) && !$schema->hasIndex($table, $columns)) {
                $schema->table($table, fn (Blueprint $blueprint) => $blueprint->rawIndex($sql, GP247_DB_PREFIX . $name));
            }
        }
    }

    /**
     * Drops only the indexes added here (no data is touched).
     *
     * @return void
     */
    public function down()
    {
        $schema = Schema::connection(GP247_DB_CONNECTION);
        $table = GP247_DB_PREFIX . 'shop_product';
        if (!$schema->hasTable($table)) {
            return;
        }
        foreach (array_keys($this->indexes()) as $name) {
            if ($schema->hasIndex($table, GP247_DB_PREFIX . $name)) {
                $schema->table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex(GP247_DB_PREFIX . $name));
            }
        }
    }
};
