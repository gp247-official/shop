<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        //Drop table if exist
        $this->down();
        $schema = Schema::connection(GP247_DB_CONNECTION);

        $schema->create(
            GP247_DB_PREFIX.'shop_brand',
            function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('name', 255);
                $table->string('alias', 120)->index();
                $table->string('image', 255)->nullable();
                $table->string('url', 100)->nullable();
                $table->tinyInteger('status')->default(0);
                $table->integer('sort')->default(0);
                // Store ownership: each brand belongs to exactly one store (1-1).
                $table->uuid('store_id')->default(1)->index();
                $table->timestamps();
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_category',
            function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('image', 255)->nullable();
                $table->string('alias', 120)->index();
                $table->uuid('parent')->default(null)->nullable();
                $table->integer('top')->nullable()->default(0);
                $table->tinyInteger('status')->default(0);
                $table->integer('sort')->default(0);
                // Store ownership: each category belongs to exactly one store (1-1).
                $table->uuid('store_id')->default(1)->index();
                $table->timestamps();
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_category_description',
            function (Blueprint $table) {
                $table->uuid('category_id');
                $table->string('lang', 10)->index();
                $table->string('name', 255)->nullable();
                $table->string('keyword', 200)->nullable();
                $table->string('description', 500)->nullable();
                $table->unique(['category_id', 'lang']);
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_currency',
            function (Blueprint $table) {
                $table->increments('id');
                $table->string('name', 255);
                $table->string('code', 10)->unique();
                $table->string('symbol', 10);
                // WHY: decimal(16,6) unifies exchange_rate across all three tables
                // (this, shop_order, shop_order_detail) and keeps rates as small as
                // ~0.00004 exactly — a large currency priced against a small-unit base
                // (e.g. VND base). float was imprecise; shop_order was decimal(15,2)
                // which truncated such rates to 0.00 (ADR compat-foundation_exchange-rate-precision).
                $table->decimal('exchange_rate',16,6);
                $table->tinyInteger('precision')->default(2);
                $table->tinyInteger('symbol_first')->default(0);
                $table->string('thousands')->default(',');
                $table->tinyInteger('status')->default(0);
                // WHY: base (functional) currency is explicit — exactly one row has
                // is_base=1 and every product price/cost/promotion is stored in that
                // unit. Replaces the fragile implicit "exchange_rate=1 means base"
                // convention (ADR currency-base-system-scope).
                $table->tinyInteger('is_base')->default(0);
                $table->integer('sort')->default(0);
                $table->timestamps();
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_order',
            function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('customer_id')->index();
                $table->string('domain')->nullable();
                $table->decimal('subtotal',15,2)->nullable()->default(0);
                $table->decimal('shipping',15,2)->nullable()->default(0);
                $table->decimal('discount',15,2)->nullable()->default(0);
                $table->integer('payment_status')->default(1);
                $table->integer('shipping_status')->default(1);
                $table->integer('status')->default(0);
                // Marks that this order's goods are back in the warehouse. Cancelling
                // returns them; without this, an order cancelled, re-opened and cancelled
                // again would hand the same goods back twice
                // (ADR shop-admin_order-cancel-vs-delete D3).
                $table->timestamp('stock_returned_at')->nullable();
                $table->decimal('tax',15,2)->nullable()->default(0);
                $table->decimal('other_fee',15,2)->nullable()->default(0);
                $table->decimal('total',15,2)->nullable()->default(0);
                $table->string('currency', 10);
                // WHY: decimal(16,6), not the former decimal(15,2), so a small
                // snapshot rate (large currency vs small-unit base, ~0.00004) is not
                // truncated to 0.00 — the order would otherwise lose its exchange rate
                // permanently (RISK-TECH-exchange-rate-truncation, ADR compat-foundation_exchange-rate-precision).
                $table->decimal('exchange_rate',16,6)->nullable();
                $table->decimal('received',15,2)->nullable()->default(0);
                $table->decimal('balance',15,2)->nullable()->default(0);
                $table->string('first_name', 100);
                $table->string('last_name', 100)->nullable();
                $table->string('first_name_kana', 100)->nullable();
                $table->string('last_name_kana', 100)->nullable();
                // WHY: administrative address fields (city/province, district), config-gated
                // and default-off; snapshot columns on the order (US-CMP-address-city-district-schema).
                $table->string('city', 100)->nullable();
                $table->string('district', 100)->nullable();
                $table->string('address1', 100)->nullable();
                $table->string('address2', 100)->nullable();
                $table->string('address3', 100)->nullable();
                $table->text('address_meta')->nullable()->comment('JSON AddressMeta: codes of the address components');
                $table->string('country', 10)->nullable()->default('VN');
                $table->string('company', 100)->nullable();
                $table->string('postcode', 10)->nullable();
                $table->string('phone', 20)->nullable();
                $table->string('email', 150)->nullable();
                $table->string('comment', 300)->nullable();
                $table->string('payment_method', 100)->nullable();
                $table->string('shipping_method', 100)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->string('device_type', 20)->nullable()->default('other')->index();
                $table->string('ip', 100)->nullable();
                $table->string('transaction', 100)->nullable();
                // WHY unique + nullable: identifies one checkout session so a
                // double-submit / Back / refresh cannot create a second order
                // (US-CMP-checkout-token-schema). MySQL allows many NULLs on a unique
                // column, so admin/legacy orders (no token) are unaffected; only
                // storefront orders carry a token and are forced unique.
                $table->string('checkout_token', 64)->nullable()->unique();
                $table->uuid('store_id')->nullable()->default(1)->index();
                $table->timestamps();
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_order_detail',
            function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('order_id');
                $table->uuid('product_id');
                $table->string('name', 255);
                $table->decimal('price',15,2)->default(0);
                $table->decimal('qty',15,2)->default(0);
                $table->uuid('store_id')->default(1);
                $table->decimal('total_price',15,2)->default(0);
                // Line-level discount share and tax rate (ADR shop-admin_order-discount-pre-tax).
                // `total_price` stays the GROSS line amount: the invoice has to print both
                // the original price and the reduction, and subtracting in place would
                // destroy that split irrecoverably (D9).
                $table->decimal('discount',15,2)->default(0);
                $table->decimal('tax',15,2)->default(0);
                // The rate is the durable intent; the amount above is derived from it.
                // Without it, tax cannot be recomputed once a discount moves the base —
                // and an old order's tax would shift whenever the product's tax changed.
                // WHY decimal(8,4), not (5,2): matches shop_tax.value so a fractional
                // rate frozen on the line (e.g. 8.375%) is not truncated to 8.38 and
                // lineTaxFor() can recompute tax exactly on a later edit
                // (US-CMP-tax-rate-precision).
                $table->decimal('tax_rate',8,4)->default(0);
                $table->string('sku', 50);
                $table->string('currency', 10);
                // WHY: decimal(16,6) to match shop_order / shop_currency — one exact
                // type for exchange_rate everywhere (NFR-MAINT-exchange-rate-type-consistency,
                // ADR compat-foundation_exchange-rate-precision).
                $table->decimal('exchange_rate',16,6)->nullable();
                // WHY: stores json_encode(options) whose length grows with the number of
                // attribute groups / long names — a fixed varchar(100) truncates it
                // (RISK-TECH-order-attribute-truncation, ADR storefront_attribute-price-integrity).
                $table->text('attribute')->nullable();
                $table->timestamps();
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_order_history',
            function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('order_id');
                // WHY text, not string(300): audit entries carry full addresses and
                // before→after diffs that overflow 300 chars and were silently truncated
                // (US-SADM-order-audit-trail).
                $table->text('content');
                $table->uuid('admin_id')->default(0);
                $table->uuid('customer_id')->default(0);
                $table->integer('order_status_id')->default(0);
                $table->timestamp('add_date', $precision = 0);
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_order_status',
            function (Blueprint $table) {
                $table->increments('id');
                $table->string('name', 255);
                $table->timestamps();
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_order_total',
            function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('order_id')->index();
                $table->string('title', 255);
                $table->string('code', 100);
                $table->decimal('value',15,2)->default(0);
                $table->string('text', 200)->nullable();
                $table->integer('sort')->default(1);
                $table->timestamps();
            }
        );

        // WHY a ledger and not one more column on shop_order: what the customer owes is a
        // state, what the customer paid is a SEQUENCE — when, how much, by which method,
        // under which gateway reference. A single `received` column could express none of
        // that, so partial refunds, deposits and duplicate gateway callbacks were all
        // impossible to represent (ADR shop_order-payment-ledger).
        $schema->create(
            GP247_DB_PREFIX.'shop_order_transaction',
            function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('order_id')->index();
                // Meaning lives here; `amount` is always a magnitude, mirroring the sign
                // contract of ADR shop-admin_money-sign-convention.
                $table->enum('type', ['payment', 'refund']);
                $table->decimal('amount',15,2);
                // Converted to the BASE currency once, at write time, so aggregate reports
                // never re-convert — and are not silently mixed after a base-currency
                // rebase (ADR currency-rebase-value-preserving).
                $table->decimal('amount_base',15,2)->default(0);
                $table->string('currency', 10)->nullable();
                $table->decimal('exchange_rate',16,6)->nullable();
                $table->string('method', 100)->nullable();
                // Unique so replaying a webhook cannot double-count. Nullable: money taken
                // by hand has no gateway reference, and MySQL allows many NULLs here.
                $table->string('gateway_transaction_id', 100)->nullable()->unique();
                // The day the money actually moved — the time axis every cash-flow report
                // needs, and the one thing a `received` column could never carry.
                $table->dateTime('paid_at')->nullable()->index();
                $table->uuid('admin_id')->nullable();
                $table->uuid('customer_id')->nullable();
                $table->text('note')->nullable();
                $table->timestamps();
                // A financial document is never hard-deleted.
                $table->softDeletes();
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_payment_status',
            function (Blueprint $table) {
                $table->increments('id');
                $table->string('name', 255);
                $table->timestamps();
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_product',
            function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('sku', 50)->index();
                $table->string('upc', 20)->nullable()->comment('upc code');
                $table->string('ean', 20)->nullable()->comment('ean code');
                $table->string('jan', 20)->nullable()->comment('jan code');
                $table->string('isbn', 20)->nullable()->comment('isbn code');
                $table->string('mpn', 64)->nullable()->comment('mpn code');
                $table->string('image', 255)->nullable();
                $table->uuid('brand_id')->nullable()->default(0)->index();
                $table->uuid('supplier_id')->nullable()->default(0)->index();
                $table->decimal('price',15,2)->nullable()->default(0);
                $table->decimal('cost',15,2)->nullable()->nullable()->default(0);
                $table->decimal('stock',15,2)->nullable()->default(0);
                $table->decimal('sold',15,2)->nullable()->default(0);
                $table->decimal('minimum',15,2)->nullable()->default(0);
                $table->string('weight_class')->nullable();
                $table->decimal('weight',15,2)->nullable()->default(0);
                $table->string('length_class')->nullable();
                $table->decimal('length',15,2)->nullable()->default(0);
                $table->decimal('width',15,2)->nullable()->default(0);
                $table->decimal('height',15,2)->nullable()->default(0);
                $table->tinyInteger('kind')->nullable()->default(0)->comment('0:single, 1:bundle, 2:group')->index();
                $table->string('product_type', 50)->nullable()->default('physical')->index();
                $table->string('tax_id', 50)->nullable()->default(0)->comment('0:No-tax, auto: Use tax default')->index();
                $table->tinyInteger('status')->default(0)->index();
                $table->tinyInteger('approve')->default(1)->index();
                $table->integer('sort')->default(0);
                $table->integer('view')->default(0);
                $table->string('alias', 120)->index();
                $table->timestamp('date_lastview', $precision = 0)->nullable();
                $table->date('date_available')->nullable();
                // Store ownership: each product belongs to exactly one store (1-1).
                $table->uuid('store_id')->default(1)->index();
                $table->timestamps();
                // Storefront lists filter and order by these, then stop at the page size
                // (same indexes as upgrade/2026_12_01_215929_index_shop_product_listing.php).
                $table->rawIndex('status, approve, created_at DESC, sort', GP247_DB_PREFIX . 'shop_product_listing_new_index');
                $table->rawIndex('status, approve, sort, created_at DESC', GP247_DB_PREFIX . 'shop_product_listing_sort_index');
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_product_description',
            function (Blueprint $table) {
                $table->uuid('product_id');
                $table->string('lang', 10)->index();
                $table->string('name', 255)->nullable();
                $table->string('keyword', 200)->nullable();
                $table->string('description', 500)->nullable();
                $table->mediumText('content')->nullable();
                $table->unique(['product_id', 'lang']);
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_product_image',
            function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('image', 255);
                $table->uuid('product_id')->default(0)->index();
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_product_build',
            function (Blueprint $table) {
                $table->uuid('build_id');
                $table->uuid('product_id');
                $table->decimal('quantity',15,2)->default(0);
                $table->primary(['build_id', 'product_id']);
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_product_group',
            function (Blueprint $table) {
                $table->uuid('group_id');
                $table->uuid('product_id');
                $table->primary(['group_id', 'product_id']);
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_product_category',
            function (Blueprint $table) {
                $table->uuid('product_id');
                $table->uuid('category_id');
                $table->primary(['product_id', 'category_id']);
                // Products of a category are looked up by category_id, which the primary key cannot serve
                // (US-CMP-product-category-lookup-index); upgrade 2026_11_20_145541 adds it on existing sites.
                $table->index(['category_id', 'product_id']);
            }
        );

        // Keyword tag taxonomy (US-CMP-product-tag-schema, ADR product-tag-storage):
        // first-class tag entity + product<->tag pivot. Independent of `kind` so tags
        // apply to every product type, including combos.
        $schema->create(
            GP247_DB_PREFIX.'shop_product_tag',
            function (Blueprint $table) {
                $table->increments('id');
                $table->string('name', 100);
                $table->string('alias', 120)->unique();
                $table->tinyInteger('status')->default(1)->index();
                $table->integer('sort')->default(0);
                // Store ownership: each product tag belongs to exactly one store (1-1).
                $table->uuid('store_id')->default(1)->index();
                $table->timestamps();
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_product_tag_pivot',
            function (Blueprint $table) {
                $table->uuid('product_id');
                $table->unsignedInteger('tag_id');
                $table->unique(['product_id', 'tag_id']);
                $table->index('tag_id');
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_attribute_group',
            function (Blueprint $table) {
                $table->increments('id');
                $table->string('name', 255);
                $table->tinyInteger('status')->default(0);
                $table->integer('sort')->default(0);
                $table->string('type', 50)->comment('radio,select,checkbox');
                // Store ownership: each attribute group belongs to exactly one store (1-1).
                $table->uuid('store_id')->default(1)->index();
                $table->timestamps();
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_product_attribute',
            function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('name', 255);
                $table->integer('attribute_group_id');
                $table->uuid('product_id');
                $table->decimal('add_price',15,2)->default(0);
                // Optional per-variant slug (kebab-case, allows duplicates, no unique) —
                // authored in the admin product form, snapshotted into orders as the 3rd
                // '__' segment (mod 20260825T135923; US-CMP-product-attribute-slug).
                $table->string('slug', 255)->default('');
                $table->integer('sort')->default(0);
                $table->tinyInteger('status')->default(1);
                $table->index(['product_id', 'attribute_group_id']);
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_shipping_status',
            function (Blueprint $table) {
                $table->increments('id');
                $table->string('name', 255);
                $table->timestamps();
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_shoppingcart',
            function (Blueprint $table) {
                $table->string('identifier', 100);
                $table->string('instance', 100);
                $table->text('content');
                $table->timestamps();
                $table->index(['identifier', 'instance']);
                // WHY: carts past their retention period are deleted by this column (US-personal-data-retention-policies).
                $table->index('updated_at');
                $table->uuid('store_id')->default(1)->index();
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_customer',
            function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('first_name', 100);
                $table->string('last_name', 100)->nullable();
                $table->string('first_name_kana', 100)->nullable();
                $table->string('last_name_kana', 100)->nullable();
                $table->string('email', 150)->nullable();
                $table->tinyInteger('sex')->nullable()->comment('0:women, 1:men');
                $table->date('birthday')->nullable();
                $table->string('password', 100)->nullable();
                $table->uuid('address_id')->default(0)->index();
                $table->string('postcode', 10)->nullable();
                // WHY: administrative address fields (city/province, district), config-gated
                // and default-off (US-CMP-address-city-district-schema).
                $table->string('city', 100)->nullable();
                $table->string('district', 100)->nullable();
                $table->string('address1', 100)->nullable();
                $table->string('address2', 100)->nullable();
                $table->string('address3', 100)->nullable();
                $table->text('address_meta')->nullable()->comment('JSON AddressMeta: codes of the address components');
                $table->string('company', 100)->nullable();
                $table->string('country', 10)->nullable()->default('VN');
                $table->string('phone', 20)->nullable();
                $table->uuid('store_id')->default(1)->index();
                $table->string('remember_token', 100)->nullable();
                $table->tinyInteger('status')->default(1);
                $table->tinyInteger('group')->default(1);
                $table->timestamp('email_verified_at', $precision = 0)->nullable();
                // WHY: finds accounts unused for the retention period (US-personal-data-retention-inactive-accounts).
                $table->timestamp('last_login_at')->nullable();
                $table->timestamps();
                $table->unique(['email']);
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_customer_address',
            function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('customer_id')->index();
                $table->string('first_name', 100);
                $table->string('last_name', 100)->nullable();
                $table->string('first_name_kana', 100)->nullable();
                $table->string('last_name_kana', 100)->nullable();
                $table->string('postcode', 10)->nullable();
                // WHY: administrative address fields (city/province, district), config-gated
                // and default-off (US-CMP-address-city-district-schema).
                $table->string('city', 100)->nullable();
                $table->string('district', 100)->nullable();
                $table->string('address1', 100)->nullable();
                $table->string('address2', 100)->nullable();
                $table->string('address3', 100)->nullable();
                $table->text('address_meta')->nullable()->comment('JSON AddressMeta: codes of the address components');
                $table->string('country', 10)->nullable()->default('VN');
                $table->string('phone', 20)->nullable();
                $table->timestamps();
            }
        );


        $schema->create(
            GP247_DB_PREFIX.'shop_supplier',
            function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('name', 255);
                $table->string('alias', 120)->index();
                $table->string('email', 150)->nullable();
                $table->string('phone', 20)->nullable();
                $table->string('image', 255)->nullable();
                $table->string('address', 100)->nullable();
                $table->string('url', 100)->nullable();
                $table->tinyInteger('status')->default(1);
                $table->uuid('store_id')->default(1)->index();
                $table->integer('sort')->default(0);
                $table->timestamps();
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_tax',
            function (Blueprint $table) {
                $table->increments('id');
                $table->string('name', 255);
                // WHY: decimal (not integer) so tax rates can carry fractional percents
                // such as 8.5% or the US 8.375% (modification 20260803T223543, ADR
                // shop-admin_tax-standardization, decision D1). 8,4 = up to 9999.9999%.
                $table->decimal('value', 8, 4)->default(0);
                // Store ownership: each tax rate belongs to exactly one store (1-1).
                $table->uuid('store_id')->default(1)->index();
                $table->timestamps();
            }
        );
        $schema->create(
            GP247_DB_PREFIX.'shop_product_promotion',
            function (Blueprint $table) {
                $table->uuid('product_id')->primary();
                $table->decimal('price_promotion',15,2);
                $table->timestamp('date_start', $precision = 0)->nullable();
                $table->timestamp('date_end', $precision = 0)->nullable();
                $table->integer('status_promotion')->default(1);
                $table->timestamps();
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_product_download',
            function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('product_id');
                $table->string('path', 255);
            }
        );


        $schema->create(
            GP247_DB_PREFIX.'shop_sessions',
            function ($table) {
                $table->string('id', 100)->unique();
                $table->uuid('customer_id')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->text('user_agent')->nullable();
                $table->text('payload');
                $table->integer('last_activity');
                $table->timestamps();
            }
        );

        $schema->create(
            GP247_DB_PREFIX.'shop_password_resets',
            function (Blueprint $table) {
                $table->string('email', 150);
                $table->string('token', 255);
                $table->timestamp('created_at', $precision = 0);
                $table->index('email');
            }
        );

        // Index used by the changed-since mode of the admin API lists (US-api-sync-changed-since-filter);
        // the upgrade migration 2026_10_31_190000_index_<package>_updated_at adds it on existing sites.
        foreach (['shop_product', 'shop_category', 'shop_brand', 'shop_supplier', 'shop_customer', 'shop_order'] as $name) {
            $schema->table(GP247_DB_PREFIX . $name, fn (Blueprint $table) => $table->index('updated_at'));
        }

        // Product search index: shop_search_term, shop_search_doc, shop_search_posting (US-CMP-product-search-index-schema);
        // upgrade 2026_11_29_120000_create_shop_product_search_tables adds them on existing sites, same definition.
        \GP247\Shop\Search\SearchIndexSchema::create($schema);
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        $schema = Schema::connection(GP247_DB_CONNECTION);
        
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_brand');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_category');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_category_description');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_currency');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_order');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_order_detail');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_order_history');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_order_status');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_order_total');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_order_transaction');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_payment_status');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_product');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_product_description');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_product_image');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_product_build');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_product_attribute');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_attribute_group');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_product_group');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_product_category');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_product_tag_pivot');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_product_tag');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_shipping_status');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_shoppingcart');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_product_promotion');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_customer');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_supplier');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_customer_address');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_password_resets');

        $schema->dropIfExists(GP247_DB_PREFIX.'shop_sessions');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_tax');
        $schema->dropIfExists(GP247_DB_PREFIX.'shop_product_download');
        \GP247\Shop\Search\SearchIndexSchema::drop($schema);

    }
};
