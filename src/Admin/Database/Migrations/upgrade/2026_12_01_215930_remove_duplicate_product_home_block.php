<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Removes the second "New products" block of the home page.
 *
 * What it does : the shop seeder and the GP247Front template both registered the layout block
 *                `shop_product_home` for the home page, so the section showed twice and its
 *                list was queried twice. This deletes the row the shop seeder added
 *                ("Product Home (Shop Package)") only where the same store and template already
 *                have another active `shop_product_home` view block for the same page (in any position).
 * Target       : the `front_layout_block` table (skipped when gp247/front is not installed).
 * Recoverable  : no — the removed row was a copy of the block that stays; a site owner can add a
 *                block again on the Layout Block screen. Idempotent: a second run deletes nothing.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-storefront-catalog-listing-scales
 * @aidlc-adr storefront_catalog-listing-query
 */
return new class extends Migration
{
    /** Name the shop seeder gave its copy of the block. */
    private const SHOP_COPY = 'Product Home (Shop Package)';

    /**
     * Delete the shop's copy where another active copy of the block exists.
     *
     * @return void
     */
    public function up()
    {
        $table = GP247_DB_PREFIX . 'front_layout_block';
        if (!Schema::connection(GP247_DB_CONNECTION)->hasTable($table)) {
            return;
        }
        $db = DB::connection(GP247_DB_CONNECTION);
        $copies = $db->table($table)->where('name', self::SHOP_COPY)->where('text', 'shop_product_home')->get();
        foreach ($copies as $copy) {
            $kept = $db->table($table)
                ->where('id', '!=', $copy->id)
                ->where('text', 'shop_product_home')
                ->where('type', 'view')
                ->where('status', 1)
                ->where('store_id', $copy->store_id)
                ->where('template', $copy->template)
                ->where('page', $copy->page)
                ->exists();
            if ($kept) {
                $db->table($table)->where('id', $copy->id)->delete();
            }
        }
    }

    /**
     * Irreversible: the removed rows are not restored (they were duplicates).
     *
     * @return void
     */
    public function down()
    {
        // Irreversible — see up().
    }
};
