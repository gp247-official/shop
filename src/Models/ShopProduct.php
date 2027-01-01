<?php
namespace GP247\Shop\Models;

use GP247\Shop\Exceptions\OutOfStockException;
use GP247\Shop\Models\ShopAttributeGroup;
use GP247\Shop\Models\ShopCategory;
use GP247\Shop\Models\ShopProductCategory;
use GP247\Shop\Models\ShopProductDescription;
use GP247\Shop\Models\ShopProductGroup;
use GP247\Shop\Models\ShopProductPromotion;
use GP247\Shop\Models\ShopProductTag;
use GP247\Shop\Models\ShopTax;
use GP247\Core\Models\AdminStore;
use GP247\Core\Models\AdminCustomFieldDetail;
use Illuminate\Database\Eloquent\Model;


class ShopProduct extends Model
{
    use \GP247\Core\Models\ModelTrait {
        getData as private listData;
    }
    use \GP247\Core\Models\UuidTrait;
    use \GP247\Shop\Models\Concerns\ListsCatalogPerRequest;

    public $table = GP247_DB_PREFIX.'shop_product';
    protected $guarded = [];

    protected $connection = GP247_DB_CONNECTION;

    protected $gp247_kind = []; // 0:single, 1:bundle, 2:group
    protected $gp247_tag = 'all'; // 0:physical, 1:download, 2:only view, 3: Service
    protected $gp247_promotion = 0; // 1: only produc promotion,
    protected $gp247_store_info_id = 0;
    protected $gp247_array_ID = []; // array ID product
    protected $gp247_category = []; // array category id
    protected $gp247_category_vendor = []; // array category id
    protected $gp247_brand = []; // array brand id
    protected $gp247_supplier = []; // array supplier id
    protected $gp247_range_price = null; // min__max
    protected $gp247_tag_keyword = null; // keyword-tag alias filter (US-LW-product-tag-filter)
    protected static $storeCode = null;

    
    public function brand()
    {
        return $this->belongsTo(ShopBrand::class, 'brand_id', 'id');
    }

    public function supplier()
    {
        return $this->belongsTo(ShopSupplier::class, 'supplier_id', 'id');
    }

    public function categories()
    {
        return $this->belongsToMany(ShopCategory::class, ShopProductCategory::class, 'product_id', 'category_id');
    }
    public function groups()
    {
        return $this->hasMany(ShopProductGroup::class, 'group_id', 'id');
    }
    /**
     * The store that owns this product (1-1 ownership).
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     *
     * @aidlc-unit compat-foundation
     * @aidlc-story US-CMP-store-1to1-schema
     * @aidlc-adr multi-store_one-to-one-store-ownership
     */
    public function store()
    {
        return $this->belongsTo(AdminStore::class, 'store_id', 'id');
    }
    public function builds()
    {
        return $this->hasMany(ShopProductBuild::class, 'build_id', 'id');
    }
    public function images()
    {
        return $this->hasMany(ShopProductImage::class, 'product_id', 'id');
    }

    public function descriptions()
    {
        return $this->hasMany(ShopProductDescription::class, 'product_id', 'id');
    }

    public function promotionPrice()
    {
        return $this->hasOne(ShopProductPromotion::class, 'product_id', 'id');
    }
    public function attributes()
    {
        return $this->hasMany(ShopProductAttribute::class, 'product_id', 'id');
    }
    public function downloadPath()
    {
        return $this->hasOne(ShopProductDownload::class, 'product_id', 'id');
    }

    /**
     * Keyword tags attached to this product (many-to-many via shop_product_tag_pivot).
     * Applies to every product kind, including combos (pivot keys on product_id only).
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     *
     * @aidlc-unit compat-foundation
     * @aidlc-story US-CMP-product-tag-schema
     * @aidlc-adr shop-admin_product-tag-storage
     */
    public function tags()
    {
        return $this->belongsToMany(
            ShopProductTag::class,
            GP247_DB_PREFIX.'shop_product_tag_pivot',
            'product_id',
            'tag_id'
        );
    }

    //Function get text description
    public function getText()
    {
        return $this->descriptions()->where('lang', gp247_get_locale())->first();
    }
    public function getName()
    {
        return $this->getText()->name?? '';
    }
    public function getDescription()
    {
        return $this->getText()->description ?? '';
    }
    public function getKeyword()
    {
        return $this->getText()->keyword?? '';
    }
    public function getContent()
    {
        return $this->getText()->content ?? '';
    }
    //End  get text description

    /**
     * Search sellable products for the admin order product picker, shared by the
     * create-order (Alpine) and edit-order (Livewire) screens so both match sku /
     * alias / name (current locale). A "group" container (kind=2, non-sellable,
     * price always 0) is excluded; results are capped to $limit.
     *
     * @param string          $term    Raw search term (sku / alias / name fragment).
     * @param int             $limit   Maximum rows to return.
     * @param int|string|null $storeId When given, restrict to that store's products
     *                                 (admin store scope — an order belongs to one store,
     *                                 so its lines must come from that store's catalog).
     * @return \Illuminate\Support\Collection Matching products (empty when term < 2 chars).
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-003
     */
    public static function searchForAdminOrderPicker(string $term, int $limit = 15, $storeId = null)
    {
        $term = trim($term);
        if (strlen($term) < 2) {
            return collect();
        }

        $needle = '%' . $term . '%';
        $productTable = (new static)->getTable();
        $descTable = (new ShopProductDescription)->getTable();

        return static::where('kind', '!=', GP247_PRODUCT_GROUP)
            // WHY: scope to the order's store when one is chosen (1-1 ownership — each
            // product belongs to exactly one store_id). Null = no scope (single-store /
            // root before a store is picked).
            ->when($storeId !== null && $storeId !== '', fn ($q) => $q->where($productTable . '.store_id', $storeId))
            // WHY: the product name lives on the per-language description table, not
            // shop_product, so join it (current locale only, to avoid duplicate rows)
            // to make name searchable alongside sku/alias.
            ->leftJoin($descTable, $descTable . '.product_id', $productTable . '.id')
            ->where($descTable . '.lang', gp247_get_locale())
            ->where(function ($query) use ($needle, $productTable, $descTable) {
                $query->where($productTable . '.sku', 'like', $needle)
                    ->orWhere($productTable . '.alias', 'like', $needle)
                    ->orWhere($descTable . '.name', 'like', $needle);
            })
            ->limit($limit)
            // WHY: the join pulls in description columns that collide with product
            // columns (id, etc.) — select only the product table so id/sku stay correct.
            ->select($productTable . '.*')
            ->get();
    }

    /*
    *Get final price
    */
    public function getFinalPrice()
    {
        return $this->applyPriceResolvers($this->getRetailPrice());
    }

    /**
     * The price a walk-in customer pays: the promotion when one is running, the
     * list price otherwise — before any extension has an opinion.
     *
     * Exposed because a screen that prices ON BEHALF of someone (a shop typing an
     * order for a customer) needs the shop's own price as the ceiling, while
     * getFinalPrice() answers for whoever is signed in — which on an admin screen
     * is nobody.
     *
     * @return float
     */
    public function getRetailPrice(): float
    {
        $promotion = $this->processPromotionPrice();

        return (float) ($promotion != -1 ? $promotion : $this->price);
    }

    /**
     * Let an installed extension price this product for the current buyer.
     *
     * WHY a seam and not a feature: "what this particular customer pays" is a
     * marketplace/B2B concept (dealer groups, negotiated rates) that does not
     * belong in the shop core, but it HAS to be answered here — this method is
     * the single place every price comes from, including the one written to
     * shop_order_detail at checkout. A resolver that answered only on a product
     * page would show one number and charge another.
     *
     * A resolver returns null to mean "no opinion"; the lowest opinion wins, so
     * an extension can never make a customer pay MORE than the shop's own price.
     * Registration mirrors the storefront plugin hooks:
     *
     *   config(['gp247-config.shop.price_resolvers' => [
     *       ['key' => 'MyPlugin', 'callback' => [MyPricer::class, 'resolve']],
     *   ]]);
     *
     * The callback receives ($product, $retailPrice) and returns ?float.
     *
     * @param float $price The price a walk-in customer would pay.
     * @return float
     */
    protected function applyPriceResolvers(float $price): float
    {
        $resolvers = config('gp247-config.shop.price_resolvers', []);
        if (!is_array($resolvers) || $resolvers === []) {
            return $price;
        }

        foreach ($resolvers as $resolver) {
            $callback = $resolver['callback'] ?? null;
            if (!is_callable($callback)) {
                continue;
            }
            try {
                $resolved = $callback($this, $price);
            } catch (\Throwable $e) {
                // A broken extension must not take the storefront's prices down.
                gp247_report(msg: 'Price resolver failed ('.($resolver['key'] ?? '?').'): '.$e->getMessage(), channel: null);
                continue;
            }
            if ($resolved !== null && (float) $resolved < $price) {
                $price = (float) $resolved;
            }
        }

        return $price;
    }

    /*
    *Get final price with tax
    */
    public function getFinalPriceTax()
    {
        return gp247_tax_price($this->getFinalPrice(), $this->getTaxValue());
    }


    /**
     * [showPrice description]
     * @return [type]           [description]
     */
    public function showPrice()
    {
        if (!gp247_config('product_price', config('app.storeId'))) {
            return false;
        }
        $price = $this->price;
        $priceFinal = $this->getFinalPrice();
        // Process with tax
        $subPath = 'common.shop_show_price';
        $view = gp247_shop_process_view('GP247TemplatePath::' . gp247_store_info('template'),$subPath);
        gp247_check_view($view);
        return  view(
            $view,
            [
                'price' => $price,
                'priceFinal' => $priceFinal,
                'kind' => $this->kind,
            ]
        )->render();
    }

    /**
     * [showPriceDetail description]
     *
     *
     * @return  [type]             [return description]
     */
    public function showPriceDetail()
    {
        if (!gp247_config('product_price', config('app.storeId'))) {
            return false;
        }
        $price = $this->price;
        $priceFinal = $this->getFinalPrice();
        // Process with tax
        $subPath = 'common.shop_show_price_detail';
        $view = gp247_shop_process_view('GP247TemplatePath::' . gp247_store_info('template'),$subPath);
        gp247_check_view($view);
        return  view(
            $view,
            [
                'price' => $price,
                'priceFinal' => $priceFinal,
                'kind' => $this->kind,
            ]
        )->render();
    }

    /**
     * Get the list, and remember its products for the product cards of the same page.
     *
     * WHY: each product card is a Livewire component that used to load its product again
     * (getDetail(): product, texts, images, promotion, store — 4 to 5 queries per card). The
     * list already holds those rows; the cards of the same request reuse them. A paginated list
     * counts its total once per request (the page and its filter component build the same list).
     *
     * @param array $action See ModelTrait::getData().
     * @return mixed
     *
     * @aidlc-unit storefront
     * @aidlc-story US-storefront-catalog-listing-scales
     * @aidlc-adr storefront_catalog-listing-query
     */
    public function getData(array $action = [])
    {
        if (!empty($action['query'])) {
            return $this->listData($action);
        }
        $data = $this->gp247_paginate
            ? $this->paginateCountedOnce($this->buildQuery(), (int) ($this->gp247_limit ?: 20))
            : $this->listData($action);
        $this->rememberListed($data, $this->gp247_paginate || $this->gp247_limit);

        return $data;
    }

    /**
     * Get product detail
     * @param  [string] $key [description]
     * @param  [string] $type id, sku, alias
     * @return [int]  $checkActive
     */
    public function getDetail($key = null, $type = null, $storeId = null, $checkActive = 1)
    {
        if (empty($key)) {
            return null;
        }
        $storeId = empty($storeId) ? config('app.storeId') : $storeId;
        $tableStore = (new AdminStore)->getTable();

        // Check store status  = 1
        $store = AdminStore::find($storeId);
        if (!$store || !$store->status) {
            return null;
        }

        if (config('app.storeId') != GP247_STORE_ID_ROOT) {
            //If the store is not the primary store
            //Cannot view the product in another store
            $storeId = config('app.storeId');
        }

        $tableDescription = (new ShopProductDescription)->getTable();

        $dataSelect = $this->getTable().'.*, '.$tableDescription.'.*';

        $product = $this->leftJoin($tableDescription, $tableDescription . '.product_id', $this->getTable() . '.id');
        
        if (gp247_store_check_multi_partner_installed() ||  gp247_store_check_multi_store_installed()) {
            // WHY: 1-1 ownership — the product carries its own store_id column;
            // join admin_store on it and require the owning store to be active.
            $product = $product->join($tableStore, $tableStore . '.id', $this->getTable() . '.store_id');
            $product = $product->where($tableStore . '.status', '1');

            if (gp247_store_check_multi_store_installed()
                || (
                    (gp247_store_check_multi_partner_installed())
                    && (!empty($this->gp247_store_info_id) || config('app.storeId') != GP247_STORE_ID_ROOT)
                    )
            ) {
                //store of vendor
                $product = $product->where($this->getTable() . '.store_id', $storeId);
            }
        }

        $product = $product->where($tableDescription . '.lang', gp247_get_locale());

        if (empty($type)) {
            $product = $product->where($this->getTable().'.id', $key);
        } elseif ($type == 'alias') {
            $product = $product->where($this->getTable().'.alias', $key);
        } elseif ($type == 'sku') {
            $product = $product->where($this->getTable().'.sku', $key);
        } else {
            $product = $product->where($this->getTable().'.id', $key);
        }

        if ($checkActive) {
            $product = $product->where($this->getTable() .'.status', 1)->where($this->getTable() .'.approve', 1);
        }
        $product = $product->selectRaw($dataSelect);
        $product = $product
            ->with('images')
            ->with('store')
            ->with('promotionPrice');
        $product = $product->first();
        return $product;
    }

    /**
     * Which of these products getDetail() would find in the current language: on sale, with a text
     * in it, and (with several stores) of an open store.
     *
     * @param array<int, string> $ids
     * @return \Illuminate\Database\Eloquent\Builder<static> Columns of the product only.
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-cart-count-matches-page
     */
    public static function shown(array $ids)
    {
        $product = new static;
        $table = $product->getTable();
        $text = (new ShopProductDescription)->getTable();
        $query = $product->newQuery()
            ->whereIn($table . '.id', array_values(array_unique($ids)))
            ->where($table . '.status', 1)->where($table . '.approve', 1)
            ->whereExists(static function ($exists) use ($text, $table): void {
                $exists->selectRaw('1')->from($text)->whereColumn($text . '.product_id', $table . '.id')->where($text . '.lang', gp247_get_locale());
            });
        if (gp247_store_check_multi_partner_installed() || gp247_store_check_multi_store_installed()) {
            $store = (new \GP247\Core\Models\AdminStore)->getTable();
            $query->whereExists(static function ($exists) use ($store, $table): void {
                $exists->selectRaw('1')->from($store)->whereColumn($store . '.id', $table . '.store_id')->where($store . '.status', '1');
            });
        }

        return $query;
    }

    protected static function boot()
    {
        parent::boot();
        // Alias change => automatic 301; saves/deletes => IndexNow (US-SEO-alias-auto-redirect, US-SEO-indexnow).
        // WHY class_exists: shop must keep booting on a gp247/front older than SEO phase 2.
        if (class_exists(\GP247\Front\Library\SeoUrlLifecycle::class)) {
            \GP247\Front\Library\SeoUrlLifecycle::watch(static::class, 'product');
        }
        // before delete() method call this
        static::deleting(
            function ($product) {
                // Own SEO values go with the content (US-SEO-content-meta).
                \GP247\Front\Library\SeoContentMeta::forget('product', $product->id);
                $product->images()->delete();
                $product->descriptions()->delete();
                $product->promotionPrice()->delete();
                $product->groups()->delete();
                $product->attributes()->delete();
                $product->downloadPath()->delete();
                $product->builds()->delete();
                $product->categories()->detach();
                $product->tags()->detach();

                // Custom field type key is canonically Model::getTable() (prefixed),
                // not the unprefixed 'shop_product' literal — keep this cleanup query
                // aligned so detail rows are actually matched and removed on delete.
                (new \GP247\Core\Models\AdminCustomFieldDetail)
                ->join(GP247_DB_PREFIX.'admin_custom_field', GP247_DB_PREFIX.'admin_custom_field.id', GP247_DB_PREFIX.'admin_custom_field_detail.custom_field_id')
                ->select('code', 'name', 'text')
                ->where(GP247_DB_PREFIX.'admin_custom_field_detail.rel_id', $product->id)
                ->where(GP247_DB_PREFIX.'admin_custom_field.type', $product->getTable())
                ->delete();
            }
        );

        //Uuid
        static::creating(function ($model) {
            if (empty($model->{$model->getKeyName()})) {
                $model->{$model->getKeyName()} = gp247_generate_id('PRD');
            }
        });

        // WHY at the model: the product form, the API and plugins (InOut receiving goods,
        // a vendor area) all save through it — one hook records stock moves, edits and
        // deletions (ADR api-admin-write_model-hook-event-emission).
        static::updated(fn ($product) => \GP247\Shop\Services\ShopEvents::productUpdated($product));
        static::deleted(fn ($product) => \GP247\Shop\Services\ShopEvents::productDeleted($product));

        // Search index: queued here, written once after the response (US-CMP-product-search-index-schema).
        static::saved(fn ($product) => \GP247\Shop\Search\ProductSearch::touch([$product->id]));
        static::deleted(fn ($product) => \GP247\Shop\Search\ProductSearch::forget([$product->id]));
    }

    /*
    *Get thumb
    */
    public function getThumb()
    {
        return gp247_image_get_path_thumb($this->image);
    }

    /*
    *Get image
    */
    public function getImage()
    {
        return gp247_image_get_path($this->image);
    }

    /**
     * [getUrl description]
     * @return [type] [description]
     */
    public function getUrl($lang = null)
    {
        return gp247_route_front('product.detail', ['alias' => $this->alias, 'lang' => $lang ?? app()->getLocale()]);
    }

    /**
     * [getPercentDiscount description]
     * @return [type] [description]
     */
    public function getPercentDiscount()
    {
        return round((($this->price - $this->getFinalPrice()) / $this->price) * 100);
    }

    /**
     * Whether this store shows its prices to visitors (shop setting `product_price`). While it
     * does not, no public answer may carry a price or let a visitor work one out.
     *
     * @return bool
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-005, US-CMP-api-public-field-allowlist
     */
    public static function pricesShown(): bool
    {
        return (bool) gp247_config('product_price', config('app.storeId'));
    }

    public function renderAttributeDetails()
    {
        $subPath = 'common.shop_render_attribute';
        $view = gp247_shop_process_view('GP247TemplatePath::' . gp247_store_info('template'),$subPath);
        gp247_check_view($view);
        $attributes = $this->attributes()->get();
        if (!self::pricesShown()) {
            // WHY here: every template's option list prints the surcharge; the cart reads it from the database.
            $attributes->each(fn ($attribute) => $attribute->setAttribute('add_price', 0));
        }
        return  view(
            $view,
            [
                'details' => $attributes->groupBy('attribute_group_id'),
                'groups' => ShopAttributeGroup::getListAll(),
            ]
        );
    }


    
    /**
     * Order by a column of this model; an unknown column is ignored and the direction is
     * asc unless 'desc', so request input handed in by a plugin/template cannot reach
     * ORDER BY (US-CMP-dynamic-sql-guard).
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param string|null $sortBy
     * @param string $sortOrder
     * @return \Illuminate\Database\Eloquent\Builder
     *
     * @aidlc-unit compat-foundation
     * @aidlc-story US-CMP-dynamic-sql-guard
     */
    public function scopeSort($query, $sortBy = null, $sortOrder = 'asc')
    {
        $column = $this->gp247SortColumn($sortBy ?? 'id');
        if ($column === null || in_array($column, $this->gp247SortAliases(), true)) {
            return $query;
        }
        return $query->orderBy($column, self::gp247SortDirection($sortOrder));
    }

    /**
     * Sortable tables: the product and its description (joined by buildQuery()).
     *
     * @return array<int, string>
     *
     * @aidlc-unit compat-foundation
     * @aidlc-story US-CMP-dynamic-sql-guard
     */
    public function gp247SortTables(): array
    {
        return [$this->getTable(), (new ShopProductDescription)->getTable()];
    }

    /**
     * 'new' is mapped by buildQuery() to created_at.
     *
     * @return array<int, string>
     *
     * @aidlc-unit compat-foundation
     * @aidlc-story US-CMP-dynamic-sql-guard
     */
    public function gp247SortAliases(): array
    {
        return ['new', 'price_final'];
    }

    /**
     * Sort keys a shopper may put in `filter_sort` on a storefront listing, mapped to the
     * setSort() pair they stand for. The one allowlist for the Livewire grid and the
     * controller-rendered listings, so both accept exactly the same values.
     *
     * The admin-managed `sort` column is deliberately absent: it is not something a shopper
     * can reason about, so it only drives the default order (no `filter_sort` at all).
     * `id_asc` (oldest first) is no longer offered in the dropdown but stays accepted so
     * existing links and template overrides that still render it keep working.
     * The price orders are not accepted while the store hides its prices.
     *
     * @param string|null $key Raw `filter_sort` value.
     * @return array{0: string, 1: string}|null Null for an empty or unknown key (= default order).
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-005
     */
    public static function storefrontSort(?string $key): ?array
    {
        $map = [
            'id_desc'    => ['id', 'desc'],
            'sold_desc'  => ['sold', 'desc'],
            'price_asc'  => ['price_final', 'asc'],
            'price_desc' => ['price_final', 'desc'],
            'name_asc'   => [(new ShopProductDescription)->getTable() . '.name', 'asc'],
            'id_asc'     => ['id', 'asc'],
        ];

        $pair = $map[(string) $key] ?? null;

        return $pair !== null && $pair[0] === 'price_final' && !self::pricesShown() ? null : $pair;
    }

    /**
     * Order a listing query by the price the shopper actually pays.
     *
     * The card shows the running promotion price, so sorting on the list price alone
     * puts discounted items out of place. Group products carry no price of their own
     * (the card shows "view product" instead), so they always go last, whichever way.
     * The promotion window mirrors processPromotionPrice() and the setPromotion() filter.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param string $direction 'asc' or 'desc' (anything else is treated as 'asc').
     * @return \Illuminate\Database\Eloquent\Builder
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-005
     */
    protected function orderByFinalPrice($query, string $direction)
    {
        $promotion = (new ShopProductPromotion)->getTable();

        // WHY an aggregate: it always yields one row, so a product without a running
        // promotion still gets its list price through COALESCE.
        $finalPrice = ShopProductPromotion::query()
            ->selectRaw('COALESCE(MAX(price_promotion), ' . $this->getTable() . '.price)')
            ->whereColumn($promotion . '.product_id', $this->getTable() . '.id')
            ->where($promotion . '.status_promotion', 1)
            ->where(function ($sql) use ($promotion) {
                $sql->where($promotion . '.date_end', '>=', date('Y-m-d'))
                    ->orWhereNull($promotion . '.date_end');
            })
            ->where(function ($sql) use ($promotion) {
                $sql->where($promotion . '.date_start', '<=', date('Y-m-d H:i:s'))
                    ->orWhereNull($promotion . '.date_start');
            });

        return $query
            ->orderByRaw('CASE WHEN ' . $this->getTable() . '.kind = ? THEN 1 ELSE 0 END', [GP247_PRODUCT_GROUP])
            ->orderBy($finalPrice, self::gp247SortDirection($direction));
    }

    /*
    *Condition:
    * -Active
    * -In of stock or allow order out of stock
    * -Date availabe
    * -Not GP247_PRODUCT_GROUP
    */
    public function allowSale()
    {
        if (!gp247_config('product_price', config('app.storeId'))) {
            return false;
        }
        if ($this->status &&
            (gp247_config('product_preorder', config('app.storeId')) == 1 
                || $this->date_available === null 
                || gp247_time_now() >= $this->date_available)
            && (
                gp247_config('product_buy_out_of_stock', config('app.storeId'))
                // WHY a number: the decimal stock column reads back as "0.00", which is
                // truthy — an out-of-stock product looked on sale (US-CMP-stock-zero-not-for-sale).
                || (float) $this->stock > 0
                || empty(gp247_config('product_stock', config('app.storeId'))))
            && $this->kind != GP247_PRODUCT_GROUP
        ) {
            return true;
        } else {
            return false;
        }
    }

    /**
     * Price of the promotion that applies right now, or -1 when none does: it must be
     * switched on and inside its date range — the same rule the price sort and the
     * "on promotion" filter of buildQuery() apply in SQL.
     *
     * WHY a strict comparison: this was `status_promotion = 1` — an assignment, always
     * true — so a promotion the shop had switched off still set the selling price, and
     * the in-memory row was flipped back to "on" (modification 20261117T062039).
     *
     * @return float|int|string Promotion price, or -1.
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-order-line-effective-price
     */
    private function processPromotionPrice()
    {
        $promotion = $this->promotionPrice;
        if ($promotion) {
            if (($promotion['date_end'] >= date("Y-m-d") || $promotion['date_end'] === null)
                && ($promotion['date_start'] <= date("Y-m-d H:i:s") || $promotion['date_start'] === null)
                && (int) $promotion['status_promotion'] === 1) {
                return $promotion['price_promotion'];
            }
        }

        return -1;
    }

    /**
     * End date of the promotion that sets the price a visitor sees right now, for
     * JSON-LD `offers.priceValidUntil`. Null when no promotion is running, it has no
     * end date, or an extension priced the product differently.
     *
     * WHY reuse processPromotionPrice(): the date must belong to exactly the price
     * getFinalPrice() shows, under the same conditions, or the structured data would
     * contradict the page.
     *
     * @return string|null Y-m-d.
     *
     * @aidlc-unit seo
     * @aidlc-story US-SEO-005
     */
    public function promotionValidUntil(): ?string
    {
        $promotionPrice = $this->processPromotionPrice();
        $dateEnd = $this->promotionPrice['date_end'] ?? null;

        if ($promotionPrice == -1 || empty($dateEnd)) {
            return null;
        }
        if ((float) $this->getFinalPrice() !== (float) $promotionPrice) {
            return null;
        }

        return \Illuminate\Support\Carbon::parse($dateEnd)->format('Y-m-d');
    }

    /**
     * Move stock and sold for a product by an ATOMIC conditional UPDATE.
     *
     * WHY not read-modify-write: the previous version loaded stock into PHP,
     * subtracted, and saved. With no row lock, two concurrent orders could both
     * pass hasStockForOrder() and oversell, or both read 10 and write 9 (a lost
     * update that also corrupted `sold`) — RISK-TECH-stock-race-condition. The
     * decrement now runs as one `UPDATE ... SET stock = stock - ? WHERE stock >= ?`,
     * so the shortage check happens at write time, atomically, and `sold` can no
     * longer be lost. hasStockForOrder() stays a UX pre-check; enforcement lives
     * here (ADR compat-foundation_atomic-stock-movement).
     *
     * @param int|string $product_id Product to adjust.
     * @param float|int   $qty_change Positive = sell (decrement stock); negative = return.
     * @return bool True when applied; false when a guarded decrement found no stock
     *              (caller inside a transaction should throw to roll back).
     *
     * @aidlc-unit compat-foundation
     * @aidlc-story US-CMP-atomic-stock-movement
     * @aidlc-adr compat-foundation_atomic-stock-movement
     */
    public static function updateStock($product_id, $qty_change): bool
    {
        $qtyChange = (float) $qty_change;
        $product = self::find($product_id);

        // Enforce availability only when DECREMENTING — same predicate as hasStockForOrder().
        $enforce = $qtyChange > 0 && $product !== null && $product->stockIsLimited();

        try {
            // WHY a transaction of its own: a component running short must also undo what was
            // already taken from the build and its other components, whoever the caller is.
            return \DB::connection(GP247_DB_CONNECTION)->transaction(function () use ($product_id, $product, $qtyChange, $enforce): bool {
                if (!self::applyStockDelta($product_id, $qtyChange, $enforce)) {
                    return false;
                }

                // Build product: each component moves by qty × its build quantity, under
                // the same atomic rule.
                if ($product && $product->kind == GP247_PRODUCT_BUILD) {
                    foreach ($product->builds as $build) {
                        $component = $build->product;
                        if ($component !== null && !self::applyStockDelta($component->id, $qtyChange * (float) $build->quantity, $enforce)) {
                            throw new OutOfStockException('A component is out of stock.');
                        }
                    }
                }

                return true;
            });
        } catch (OutOfStockException) {
            return false;
        }
    }

    /**
     * Whether this product can only be sold up to its stock. Read from the store that owns the
     * product: an admin or a marketplace sells it from another store's site.
     *
     * @return bool
     *
     * @aidlc-unit compat-foundation
     * @aidlc-story US-CMP-atomic-stock-movement
     * @aidlc-story US-SADM-order-stock-parity
     */
    public function stockIsLimited(): bool
    {
        $storeId = $this->store_id ?: config('app.storeId');

        return !gp247_config('product_buy_out_of_stock', $storeId) && !empty(gp247_config('product_stock', $storeId));
    }

    /**
     * Receive (+) or issue (-) stock outside a sale — goods movements reported by an ERP
     * or warehouse tool. Atomic (`stock = stock + delta`, the guard inside the UPDATE) and
     * never below zero; the sold counter is not touched (this is not a sale). Records
     * `stock.changed`.
     *
     * @param int|string $productId
     * @param float      $delta
     * @return bool False when the product is missing or the result would be negative.
     *
     * @aidlc-unit api-admin-write
     * @aidlc-story US-api-admin-write-stock-delta, US-api-admin-write-shop-events
     * @aidlc-adr api-admin-write_stock-commands
     */
    public static function adjustStock($productId, float $delta): bool
    {
        $q = number_format($delta, 4, '.', '');
        $query = self::where('id', $productId);
        if ($delta < 0) {
            $query->where('stock', '>=', -$delta);
        }

        if ($query->update(['stock' => \DB::raw('stock + ' . $q)]) === 0) {
            return false;
        }
        \GP247\Shop\Services\ShopEvents::stockMoved($productId, $delta);

        return true;
    }

    /**
     * Set the stock of a product outright (after a stock count). Atomic single UPDATE;
     * the sold counter is not touched. Records `stock.changed`.
     *
     * @param int|string $productId
     * @param float      $qty Must be zero or more (checked by the caller).
     * @return bool False when the product is missing.
     *
     * @aidlc-unit api-admin-write
     * @aidlc-story US-api-admin-write-stock-absolute, US-api-admin-write-shop-events
     * @aidlc-adr api-admin-write_stock-commands
     */
    public static function setStock($productId, float $qty): bool
    {
        // WHY read first only while events are recorded: the event carries the change, and a
        // site with the log off pays nothing more than the one UPDATE.
        $before = \GP247\Shop\Services\ShopEvents::active() ? self::where('id', $productId)->value('stock') : null;
        if (self::where('id', $productId)->update(['stock' => $qty]) === 0) {
            return false;
        }
        if ($before !== null) {
            \GP247\Shop\Services\ShopEvents::stockMoved($productId, $qty - (float) $before);
        }

        return true;
    }

    /**
     * Apply one atomic stock/sold delta to a single product row; records `stock.changed`
     * (US-api-admin-write-shop-events).
     *
     * @param int|string $product_id Product row to update.
     * @param float       $qtyChange  Positive decrements stock; negative returns it.
     * @param bool        $enforce    Add `WHERE stock >= qty` so a shortage writes nothing.
     * @return bool True when a row was updated; false when the guard blocked it.
     *
     * @aidlc-unit compat-foundation
     * @aidlc-story US-CMP-atomic-stock-movement
     */
    private static function applyStockDelta($product_id, float $qtyChange, bool $enforce): bool
    {
        // Our own cast float rendered as a plain decimal literal (dot separator, no
        // thousands, no scientific notation) — safe to inline in the raw expression.
        $q = number_format($qtyChange, 4, '.', '');

        $query = self::where('id', $product_id);
        if ($enforce) {
            $query->where('stock', '>=', $qtyChange);
        }

        $affected = $query->update([
            'stock' => \DB::raw('stock - ' . $q),
            // A return can exceed what this shop counted as sold (goods sold before it did).
            'sold' => \DB::raw('CASE WHEN sold + (' . $q . ') < 0 THEN 0 ELSE sold + (' . $q . ') END'),
        ]);
        if ($affected > 0) {
            // WHY explicit: a query-builder update fires no model event (ADR api-admin-write_model-hook-event-emission).
            \GP247\Shop\Services\ShopEvents::stockMoved($product_id, -$qtyChange);
        }

        return $affected > 0;
    }

    /**
     * Whether the given quantity may be ordered under the current stock policy.
     *
     * Encodes the same predicate the storefront uses in ShopOrder::createOrder:
     * ordering is allowed when the shop permits buying out of stock, when stock
     * is not managed at all (product_stock off), or when on-hand stock covers the
     * quantity. Callers decide how to react when this returns false — the
     * storefront throws (hard block); admin flows warn but still proceed
     * (allow-but-warn, per ADR shop-admin_order-stock-parity). Single source so
     * the condition is not re-implemented inline per caller.
     *
     * @param float|int|string $qty Quantity requested.
     * @return bool True when the quantity may be ordered.
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-order-stock-parity
     * @aidlc-adr shop-admin_order-stock-parity
     */
    public function hasStockForOrder($qty): bool
    {
        return !$this->stockIsLimited() || $this->stock >= (float) $qty;
    }

    /**
     * Start new process get data
     *
     * @return  new model
     */
    public function start()
    {
        return new ShopProduct;
    }
    
    /**
     * Set product kind
     */
    private function setKind($kind)
    {
        if (is_array($kind)) {
            $this->gp247_kind = $kind;
        } else {
            $this->gp247_kind = array((int)$kind);
        }
        return $this;
    }

    /**
     * Set tag product
     */
    private function setVirtual($tag)
    {
        if ($tag === 'all') {
            $this->gp247_tag = $tag;
        } else {
            $this->gp247_tag = (int)$tag;
        }
        return $this;
    }

    /**
     * Set array category
     *
     * @param   [array|int]  $category
     *
     */
    private function setCategory($category)
    {
        if (is_array($category)) {
            $this->gp247_category = $category;
        } else {
            $this->gp247_category = array($category);
        }
        return $this;
    }

    /**
     * Filter the builder to products carrying a keyword tag, identified by the tag's
     * alias (business key). Only active tags match, so a disabled tag hides its
     * products from the storefront (US-LW-product-tag-filter).
     *
     * @param string $alias Canonical tag alias.
     * @return $this
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-product-tag-filter
     * @aidlc-adr shop-admin_product-tag-storage
     */
    private function setTagKeyword($alias)
    {
        $this->gp247_tag_keyword = $alias;
        return $this;
    }

    /**
     * Set array category store
     *
     * @param   [array|int]  $category
     *
     */
    private function setCategoryVendor($category)
    {
        if (is_array($category)) {
            $this->gp247_category_vendor = $category;
        } else {
            $this->gp247_category_vendor = array($category);
        }
        return $this;
    }

    /**
     * Set array brand
     *
     * @param   [array|int]  $brand
     *
     */
    private function setBrand($brand)
    {
        if (is_array($brand)) {
            $this->gp247_brand = $brand;
        } else {
            $this->gp247_brand = array($brand);
        }
        return $this;
    }

    /**
     * Set product promotion
     *
     */
    private function setPromotion()
    {
        $this->gp247_promotion = 1;
        return $this;
    }

    /**
     * Set store id
     *
     */
    public function setStore($id)
    {
        $this->gp247_store_info_id = $id;
        return $this;
    }

    /**
     * Set range price; ignored while the store hides its prices.
     *
     */
    public function setRangePrice($price)
    {
        if ($price && self::pricesShown()) {
            $this->gp247_range_price = $price;
        }
        return $this;
    }

    /**
     * Set array ID product
     *
     * @param   [array|int]  $arrID
     *
     */
    private function setArrayID($arrID)
    {
        if (is_array($arrID)) {
            $this->gp247_array_ID = $arrID;
        } else {
            $this->gp247_array_ID = array($arrID);
        }
        return $this;
    }

    
    /**
     * Set array supplier
     *
     * @param   [array|int]  $supplier
     *
     */
    private function setSupplier($supplier)
    {
        if (is_array($supplier)) {
            $this->gp247_supplier = $supplier;
        } else {
            $this->gp247_supplier = array($supplier);
        }
        return $this;
    }

    /**
     * Product hot
     */
    public function getProductHot()
    {
        return $this->getProductPromotion();
    }

    /**
     * Product build
     */
    public function getProductBuild()
    {
        $this->setKind(GP247_PRODUCT_BUILD);
        return $this;
    }

    /**
     * Product group
     */
    public function getProductGroup()
    {
        $this->setKind(GP247_PRODUCT_GROUP);
        return $this;
    }

    /**
     * Product single
     */
    public function getProductSingle()
    {
        $this->setKind(GP247_PRODUCT_SINGLE);
        return $this;
    }

    /**
     * Get product to array Catgory
     * @param   [array|int]  $arrCategory
     */
    public function getProductToCategory($arrCategory)
    {
        $this->setCategory($arrCategory);
        return $this;
    }

    /**
     * Table holding the vendor-category links of a marketplace, or null when no
     * marketplace plugin provides one.
     *
     * WHY it looks the class up instead of naming one: the model moved when the
     * marketplace plugin was split into editions (ADR multi-vendor_free-pro-split).
     * It now ships with the Free plugin, which the Pro edition installs on top of,
     * so Free is asked first and the Pro namespace is kept only for a site still
     * on the pre-split 1.x layout. Naming Pro alone left the storefront's category
     * filter dead: the join never ran and a category page answered with the whole
     * shop.
     *
     * WHY the try/catch: class_exists() runs the autoloader, and a stale classmap
     * left behind by an uninstalled edition points a class name at a file that is
     * no longer there. That raises an include error, which turned a category
     * filter into a 500 on the storefront. A marketplace plugin that cannot be
     * resolved must degrade to "no category filter", never take the page down.
     *
     * @return string|null
     */
    private function vendorProductCategoryTable()
    {
        $candidates = [
            '\App\GP247\Plugins\MultiVendor\Models\VendorProductCategory',
            '\App\GP247\Plugins\MultiVendorPro\Models\VendorProductCategory',
        ];

        foreach ($candidates as $class) {
            try {
                if (class_exists($class)) {
                    return (new $class)->getTable();
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        return null;
    }

    /**
     * Get product to  Catgory store
     * @param   [int]  $category
     */
    public function getProductToCategoryStore($category)
    {
        $this->setCategoryVendor($category);
        return $this;
    }

    /**
     * Get product to array Brand
     * @param   [array|int]  $arrBrand
     */
    public function getProductToBrand($arrBrand)
    {
        $this->setBrand($arrBrand);
        return $this;
    }

    /**
     * Get products carrying a keyword tag (by the tag's alias). Storefront entry point
     * for the /tag/<alias> listing (US-LW-product-tag-filter).
     *
     * @param string $alias Canonical tag alias.
     * @return $this
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-product-tag-filter
     */
    public function getProductToTag($alias)
    {
        $this->setTagKeyword($alias);
        return $this;
    }

    /**
     * Get product to array Supplier
     * @param   [array|int]  $arrSupplier
     */
    private function getProductToSupplier($arrSupplier)
    {
        $this->setSupplier($arrSupplier);
        return $this;
    }


    /**
     * Get product latest
     */
    public function getProductLatest()
    {
        $this->setLimit(10);
        $this->setSort(['created_at', 'desc']);
        return $this;
    }

    /**
     * Get product last view
     */
    public function getProductLastView()
    {
        $this->setLimit(10);
        $this->setSort(['date_available', 'desc']);
        return $this;
    }

    /**
     * Get product best sell
     */
    public function getProductBestSell()
    {
        $this->setLimit(10);
        $this->setSort(['sold', 'desc']);
        return $this;
    }

    /**
     * Get product promotion
     */
    public function getProductPromotion()
    {
        $this->setLimit(10);
        $this->setPromotion();
        return $this;
    }

    /**
     * Get product from list ID product
     *
     * @param   [array]  $arrID  array id product
     *
     * @return  [type]          [return description]
     */
    public function getProductFromListID($arrID)
    {
        if (is_array($arrID)) {
            $this->setArrayID($arrID);
        }
        return $this;
    }

    /**
     * build Query
     */
    public function buildQuery()
    {
        $tableDescription = (new ShopProductDescription)->getTable();
        $tableStore = (new AdminStore)->getTable();
        $storeId = $this->gp247_store_info_id ? $this->gp247_store_info_id : config('app.storeId');

        $table = $this->getTable();
        // WHY no sub-query: gathering the ids in a DISTINCT sub-query and sorting outside it made
        // the database build a temporary table and sort the whole catalog on every list (seconds
        // on a large shop). Conditions sit on the main query; filters that match several rows per
        // product (store, categories, promotions, tags) use EXISTS, so no row is repeated and the
        // sort can follow an index and stop at the page size (ADR storefront_catalog-listing-query).
        $query = $this->newQuery();

        // Apply store filters
        if (gp247_store_check_multi_partner_installed() ||  gp247_store_check_multi_store_installed()) {
            // WHY: 1-1 ownership — the product's own store_id; the owning store must be active.
            $query = $query->whereExists(function ($exists) use ($tableStore, $table) {
                $exists->selectRaw('1')->from($tableStore)
                    ->whereColumn($tableStore . '.id', $table . '.store_id')
                    ->where($tableStore . '.status', '1');
            });

            if (gp247_store_check_multi_store_installed()
                // Multi store
                || (
                    // Multi vendor and not root store
                    (gp247_store_check_multi_partner_installed())
                    && (!empty($this->gp247_store_info_id) || config('app.storeId') != GP247_STORE_ID_ROOT)
                    )
            ) {
                //store of vendor
                $query = $query->where($table . '.store_id', $storeId);
            }

            if (count($this->gp247_category_vendor) && gp247_store_check_multi_partner_installed()) {
                $tablePTC = $this->vendorProductCategoryTable();
                if ($tablePTC !== null) {
                    $vendorCategories = $this->gp247_category_vendor;
                    $query = $query->whereExists(function ($exists) use ($tablePTC, $table, $vendorCategories) {
                        $exists->selectRaw('1')->from($tablePTC)
                            ->whereColumn($tablePTC . '.product_id', $table . '.id')
                            ->whereIn($tablePTC . '.vendor_category_id', $vendorCategories);
                    });
                }
            }
        }

        // Apply category filters
        if (count($this->gp247_category)) {
            $tablePTC = (new ShopProductCategory)->getTable();
            $categories = $this->gp247_category;
            $query = $query->whereExists(function ($exists) use ($tablePTC, $table, $categories) {
                $exists->selectRaw('1')->from($tablePTC)
                    ->whereColumn($tablePTC . '.product_id', $table . '.id')
                    ->whereIn($tablePTC . '.category_id', $categories);
            });
        }

        // Apply promotion filters
        if ($this->gp247_promotion == 1) {
            $tablePromotion = (new ShopProductPromotion)->getTable();
            $query = $query->whereExists(function ($exists) use ($tablePromotion, $table) {
                $exists->selectRaw('1')->from($tablePromotion)
                    ->whereColumn($tablePromotion . '.product_id', $table . '.id')
                    ->where($tablePromotion . '.status_promotion', 1)
                    ->where(function ($query) use ($tablePromotion) {
                        $query->where($tablePromotion . '.date_end', '>=', date("Y-m-d"))
                            ->orWhereNull($tablePromotion . '.date_end');
                    })
                    ->where(function ($query) use ($tablePromotion) {
                        $query->where($tablePromotion . '.date_start', '<=', date("Y-m-d H:i:s"))
                            ->orWhereNull($tablePromotion . '.date_start');
                    });
            });
        }

        // Apply other filters
        if (count($this->gp247_array_ID)) {
            $query = $query->whereIn($table.'.id', $this->gp247_array_ID);
        }

        $query = $query->where($table.'.status', 1);
        $query = $query->where($table.'.approve', 1);

        if ($this->gp247_kind !== []) {
            $query = $query->whereIn($table.'.kind', $this->gp247_kind);
        }

        //Filter with delivery type (formerly the "tag" column, renamed to product_type)
        if ($this->gp247_tag !== 'all') {
            $query = $query->where($table.'.product_type', $this->gp247_tag);
        }
        //Filter with keyword tag (US-LW-product-tag-filter): active tags only.
        if (!empty($this->gp247_tag_keyword)) {
            $tablePivot = GP247_DB_PREFIX.'shop_product_tag_pivot';
            $tableTag = (new ShopProductTag)->getTable();
            $tagAlias = $this->gp247_tag_keyword;
            $query = $query->whereExists(function ($exists) use ($tablePivot, $tableTag, $table, $tagAlias) {
                $exists->selectRaw('1')->from($tablePivot)
                    ->join($tableTag, $tableTag.'.id', $tablePivot.'.tag_id')
                    ->whereColumn($tablePivot.'.product_id', $table.'.id')
                    ->where($tableTag.'.alias', $tagAlias)
                    ->where($tableTag.'.status', 1);
            });
        }
        //Filter with brand
        if (count($this->gp247_brand)) {
            $query = $query->whereIn($table.'.brand_id', $this->gp247_brand);
        }
        //Filter with range price
        if ($this->gp247_range_price) {
            $price = explode('__', $this->gp247_range_price);
            $min = is_numeric($price[0] ?? null) ? (float) $price[0] : 0.0;
            $max = is_numeric($price[1] ?? null) ? (float) $price[1] : 0.0;
            // Either end alone is a filter too: "from 100" has no upper limit.
            if ($min > 0) {
                $query = $query->where($table.'.price', '>=', $min);
            }
            if ($max > 0) {
                $query = $query->where($table.'.price', '<=', $max);
            }
        }
        //Filter with supplier
        if (count($this->gp247_supplier)) {
            $query = $query->whereIn($table.'.supplier_id', $this->gp247_supplier);
        }

        //Hidden product out of stock
        if (empty(gp247_config('product_display_out_of_stock', $storeId)) && !empty(gp247_config('product_stock', $storeId))) {
            $query = $query->where($table.'.stock', '>', 0);
        }
        
        //Select field - remove store_id from select to prevent duplicates
        $dataSelect = $this->getTable().'.*, '.$tableDescription.'.name, '.$tableDescription.'.keyword, '.$tableDescription.'.description';

        //search keyword (US-storefront-product-search-index): asked first, it decides how texts are read
        $search = $this->gp247_keyword != '' ? $this->searchKeyword($storeId) : null;
        if ($search !== null && $this->inRelevanceWindow($search)) {
            $search = app(\GP247\Shop\Search\ProductSearch::class)
                ->window($search, (int) config('gp247-config.shop.search_relevance_window', 1000), fn (array $ids) => $this->listedIds($ids, $storeId));
        }

        if ($search !== null && $this->readsTextsAfterPage($search)) {
            // WHY: the index only lists products that have a text in this language, so the description join is not
            // needed to filter — joining it for every match before sort / limit / count was what made a common word
            // slow on a large catalog. Texts are read for the rows of the page only.
            $query = $query->selectRaw($this->getTable().'.*');
            $query->afterQuery(fn ($rows) => $this->attachTexts($rows, $tableDescription));
        } else {
            //description
            $query = $query
                //join description
                ->leftJoin($search === null ? $this->textJoinTable($tableDescription) : $tableDescription, $tableDescription . '.product_id', $this->getTable() . '.id')
                ->where($tableDescription . '.lang', gp247_get_locale());

            $query = $query->selectRaw($dataSelect);
        }

        if ($search !== null) {
            $this->applySearchKeyword($query, $tableDescription, $search);
        }
        $query = $query->with('promotionPrice');
        $query = $query->with('store');

        $query = $this->processMoreQuery($query);

        if ($this->gp247_random) {
            $query = $query->inRandomOrder();
        } else {
            $checkSort = false;
            $ckeckId = false;
            if (is_array($this->gp247_sort) && count($this->gp247_sort)) {
                foreach ($this->gp247_sort as  $rowSort) {
                    if (is_array($rowSort) && count($rowSort) == 2) {
                        if ($rowSort[0] == 'sort') {
                            //Process sort with sort value
                            $query = $query->orderBy($this->getTable().'.sort', $rowSort[1]);
                            $checkSort = true;
                        } elseif ($rowSort[0] == 'id' || $rowSort[0] == 'new') {
                            //Process sort with product id
                            $query = $query->orderBy($this->getTable().'.created_at', $rowSort[1]);
                            $ckeckId = true;
                        } elseif ($rowSort[0] == 'price_final') {
                            $query = $this->orderByFinalPrice($query, $rowSort[1]);
                        } else {
                            $query = $query->orderBy($rowSort[0], $rowSort[1]);
                        }
                    }
                }
            }
            //Use field "sort" if haven't above
            if (empty($checkSort)) {
                $query = $query->orderBy($this->getTable().'.sort', 'asc');
            }
            //Default, will sort id
            if (!$ckeckId) {
                $query = $query->orderBy($this->getTable().'.created_at', 'desc');
            }
            // WHY the id last: products imported in the same second share sort and date, and a tie has no
            // order of its own — page 2 repeated products of page 1 and missed others. Ascending, because
            // that is how InnoDB ends the listing indexes: the sort still follows the index.
            $query = $query->orderBy($this->getTable().'.id');
        }

        return $query;
    }

    /**
     * Ask the product search service for the storefront keyword (driver chosen by the root admin, `database` by
     * default; LIKE fallback while the index is not built).
     *
     * @param string|int|null $storeId Store being browsed.
     * @return \GP247\Shop\Search\ProductSearchResult
     *
     * @aidlc-unit storefront
     * @aidlc-story US-storefront-product-search-index
     */
    protected function searchKeyword($storeId)
    {
        return app(\GP247\Shop\Search\ProductSearch::class)->search(\GP247\Shop\Search\ProductSearchQuery::make(
            (string) $this->gp247_keyword, gp247_get_locale(), $storeId !== null ? (string) $storeId : null,
            \GP247\Shop\Search\ProductSearchQuery::CONTEXT_STOREFRONT
        ));
    }

    /**
     * Narrow the storefront query to a search answer: with no sort picked by the shopper, best matches come first.
     * With no index yet, the former "contains" search runs on name, keyword, short description and SKU — `%` and `_`
     * escaped so they are plain characters.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Main storefront query.
     * @param string $tableDescription Product description table.
     * @param \GP247\Shop\Search\ProductSearchResult $result
     * @return void
     *
     * @aidlc-unit storefront
     * @aidlc-story US-storefront-product-search-index, US-LW-005
     * @aidlc-adr compat-foundation_product-search-db-index
     */
    protected function applySearchKeyword($query, string $tableDescription, $result): void
    {
        if ($result->mode === \GP247\Shop\Search\ProductSearchResult::MODE_LIKE) {
            $like = \GP247\Shop\Search\LikeFallback::pattern((string) $this->gp247_keyword);
            $query->where(function ($sql) use ($tableDescription, $like) {
                $sql->where($tableDescription . '.name', 'like', $like)
                    ->orWhere($tableDescription . '.keyword', 'like', $like)
                    ->orWhere($tableDescription . '.description', 'like', $like)
                    ->orWhere($this->getTable() . '.sku', 'like', $like);
            });

            return;
        }
        $rank = empty($this->gp247_sort) && !$this->gp247_random;
        app(\GP247\Shop\Search\ProductSearch::class)->constrain($query, $result, $this->getTable() . '.id', $rank);
    }

    /**
     * Whether the page's texts can be read after paging instead of joined: the `database` index answered (it holds
     * only products with a text in the language searched) and no sort uses a description column.
     *
     * @param \GP247\Shop\Search\ProductSearchResult $result
     * @return bool
     */
    protected function readsTextsAfterPage($result): bool
    {
        $fromIndex = $result->mode === \GP247\Shop\Search\ProductSearchResult::MODE_SUBQUERY
            || ($result->mode === \GP247\Shop\Search\ProductSearchResult::MODE_IDS && $result->driver === 'database');
        if (!$fromIndex) {
            return false;
        }
        // Plugin conditions (setMoreQuery) may name description columns: keep the join for them.
        if (!empty($this->gp247_moreQuery)) {
            return false;
        }
        $tableDescription = (new ShopProductDescription)->getTable();
        foreach ((array) $this->gp247_sort as $rowSort) {
            $column = is_array($rowSort) ? (string) ($rowSort[0] ?? '') : '';
            if (str_starts_with($column, $tableDescription . '.') || in_array($column, ['name', 'keyword', 'description'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a storefront keyword search only considers the most relevant products (ADR compat-foundation_product-search-db-index
     * decision 8): the `database` index answered, the shopper picked no sort, no other filter narrows the list, no plugin added
     * conditions, and the site has a single store. Anything else needs the product table to choose, so every match is considered.
     *
     * @param \GP247\Shop\Search\ProductSearchResult $result
     * @return bool
     *
     * @aidlc-unit storefront
     * @aidlc-story US-storefront-product-search-index
     */
    protected function inRelevanceWindow($result): bool
    {
        if ($result->mode !== \GP247\Shop\Search\ProductSearchResult::MODE_SUBQUERY || !empty($this->gp247_sort) || $this->gp247_random) {
            return false;
        }
        $filtered = count($this->gp247_category) || count($this->gp247_category_vendor) || count($this->gp247_brand)
            || count($this->gp247_supplier) || count($this->gp247_array_ID) || $this->gp247_kind !== [] || $this->gp247_tag !== 'all'
            || !empty($this->gp247_range_price) || !empty($this->gp247_tag_keyword) || $this->gp247_promotion == 1
            || !empty($this->gp247_moreQuery);
        if ($filtered) {
            return false;
        }

        // WHY single store only: choosing the best products of one store needs a join on the product table — measured as
        // costly as the search it replaces (1.1–1.8 s at 200k products).
        return !gp247_store_check_multi_partner_installed() && !gp247_store_check_multi_store_installed();
    }

    /**
     * Which of these products the storefront lists (on, approved, in stock when sold-out products are hidden) — a primary
     * key lookup on at most a few thousand ids, so hidden products do not take places in the relevance window.
     *
     * @param array<int, string> $ids
     * @param string|int|null $storeId
     * @return array<int, string>
     *
     * @aidlc-unit storefront
     * @aidlc-story US-storefront-product-search-index
     */
    protected function listedIds(array $ids, $storeId): array
    {
        $query = static::query()->whereIn($this->getTable() . '.id', $ids)
            ->where($this->getTable() . '.status', 1)->where($this->getTable() . '.approve', 1);
        if (empty(gp247_config('product_display_out_of_stock', $storeId)) && !empty(gp247_config('product_stock', $storeId))) {
            $query->where($this->getTable() . '.stock', '>', 0);
        }

        return $query->pluck($this->getTable() . '.id')->map(fn ($id) => (string) $id)->all();
    }

    /**
     * Put name, keyword and short description of the current language on the rows of a page (one query).
     *
     * @param \Illuminate\Support\Collection $rows
     * @param string $tableDescription
     * @return \Illuminate\Support\Collection
     */
    protected function attachTexts($rows, string $tableDescription)
    {
        $ids = $rows->pluck('id')->filter()->map(fn ($id) => (string) $id)->all();
        if ($ids === []) {
            return $rows;
        }
        $texts = ShopProductDescription::query()->whereIn('product_id', $ids)->where('lang', gp247_get_locale())
            ->get(['product_id', 'name', 'keyword', 'description'])->keyBy('product_id');
        foreach ($rows as $row) {
            $text = $texts->get((string) $row->id);
            $row->setRawAttributes(array_merge($row->getAttributes(), [
                'name' => $text->name ?? null, 'keyword' => $text->keyword ?? null, 'description' => $text->description ?? null,
            ]), true);
        }

        return $rows;
    }

    /**
     * Resolve the effective tax-class id of this product.
     *
     * Semantics of the tax_id column: 0 = tax free, 'auto' = the shop-wide
     * default class, any other value = a specific class that must still exist.
     *
     * WHY getArrayId() and not getListAll(): getListAll() returns a plain array
     * padded with the pseudo keys 'none'/'auto' for admin dropdowns — calling
     * Collection methods on it was a fatal, and its pseudo keys are not valid
     * tax ids anyway (RISK-TECH-tax-list-type-mismatch).
     *
     * @return int|string Tax-class id, or 0 when tax is off / class missing.
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-product-tax-resolution
     */
    public function getTaxId()
    {
        if (!ShopTax::checkStatus()) {
            return 0;
        }
        if ($this->tax_id == 'auto') {
            return ShopTax::checkStatus();
        }
        // Loose in_array on purpose: the column is a string ('3'), ids are ints.
        if ($this->tax_id == 0 || !in_array($this->tax_id, ShopTax::getArrayId())) {
            return 0;
        }
        return $this->tax_id;
    }

    /**
     * Get value tax (%)
     *
     * @return  [type]  [return description]
     */
    public function getTaxValue()
    {
        $taxId = $this->getTaxId();
        if ($taxId) {
            $arrValue = ShopTax::getArrayValue();
            return $arrValue[$taxId] ?? 0;
        } else {
            return 0;
        }
    }

    /**
     * Go to shop vendor
     *
     * @return  [type]  [return description]
     */
    public function goToShop($code = null)
    {
        return gp247_path_vendor($code);
    }

    /**
     * Per-request memo of localized store names, keyed by "storeId|locale".
     *
     * WHY: a product grid renders one label per card; AdminStore::getTitle()
     * queries the description table each call, so without a memo a 12-card
     * page costs 12 identical queries.
     *
     * @var array<string, string>
     */
    protected static array $vendorNameMemo = [];

    /**
     * Localized display name of the store that sells this product, falling
     * back to the store code when no description exists for the locale.
     *
     * @param \GP247\Core\Models\AdminStore $store
     * @return string
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-product-vendor-label
     */
    public static function vendorDisplayName($store): string
    {
        $key = $store->id . '|' . gp247_get_locale();
        if (!array_key_exists($key, static::$vendorNameMemo)) {
            $name = trim((string) $store->getTitle());
            static::$vendorNameMemo[$key] = $name !== '' ? $name : (string) $store->code;
        }

        return static::$vendorNameMemo[$key];
    }

    /**
     * Render the "sold by" label (store name + icon, linking to the marketplace
     * store page). Only on the root marketplace when a multi-partner plugin is
     * active; returns null otherwise so callers can echo it unconditionally.
     *
     * @return string|null
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-product-vendor-label
     */
    public function displayVendor()
    {
        if ((gp247_store_check_multi_partner_installed()) && config('app.storeId') == GP247_STORE_ID_ROOT) {
            $subPath = 'common.shop_display_store';
            $view = gp247_shop_process_view('GP247TemplatePath::' . gp247_store_info('template'), $subPath);
            gp247_check_view($view);
            $store = $this->store;
            $vendorCode = $store?->code;
            $vendorUrl = $this->goToShop($vendorCode);
            return  view(
                $view,
                [
                    'vendorCode' => $vendorCode,
                    'vendorName' => $store ? static::vendorDisplayName($store) : (string) $vendorCode,
                    'vendorUrl' => $vendorUrl,
                ]
            )->render();
        }

        return null;
    }
}
