<?php
namespace GP247\Shop\Models;

use GP247\Shop\Models\ShopProduct;
use Illuminate\Database\Eloquent\Model;
use GP247\Core\Models\AdminStore;


class ShopBrand extends Model
{
    use \GP247\Core\Models\ModelTrait;
    use \GP247\Core\Models\UuidTrait;

    /** Brand id no product has: filtering by a brand that does not exist lists nothing, not everything. */
    public const NO_MATCH = 'no-such-brand';

    public $table = GP247_DB_PREFIX.'shop_brand';
    protected $guarded = [];
    private static $getList = null;
    protected $connection = GP247_DB_CONNECTION;


    public static function getListAll()
    {
        if (self::$getList === null) {
            self::$getList = self::get()->keyBy('id');
        }
        return self::$getList;
    }

    public function products()
    {
        return $this->hasMany(ShopProduct::class, 'brand_id', 'id');
    }

    /**
     * The store that owns this brand (1-1 ownership).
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


    protected static function boot()
    {
        parent::boot();
        // Alias change => automatic 301; saves/deletes => IndexNow (US-SEO-alias-auto-redirect, US-SEO-indexnow).
        // WHY class_exists: shop must keep booting on a gp247/front older than SEO phase 2.
        if (class_exists(\GP247\Front\Library\SeoUrlLifecycle::class)) {
            \GP247\Front\Library\SeoUrlLifecycle::watch(static::class, 'brand');
        }
        // before delete() method call this
        static::deleting(function ($brand) {
            // Its products lose the brand name in the search index.
            \GP247\Shop\Search\ProductSearch::brandChanged((string) $brand->id);
            // Own SEO values go with the content (US-SEO-content-meta).
            \GP247\Front\Library\SeoContentMeta::forget('brand', $brand->id);

            //Delete custom field
            (new \GP247\Core\Models\AdminCustomFieldDetail)
            ->join(GP247_DB_PREFIX.'admin_custom_field', GP247_DB_PREFIX.'admin_custom_field.id', GP247_DB_PREFIX.'admin_custom_field_detail.custom_field_id')
            ->where(GP247_DB_PREFIX.'admin_custom_field_detail.rel_id', $brand->id)
            ->where(GP247_DB_PREFIX.'admin_custom_field.type', $brand->getTable())
            ->delete();
        });

        //Uuid
        static::creating(function ($model) {
            if (empty($model->{$model->getKeyName()})) {
                $model->{$model->getKeyName()} = gp247_generate_id();
            }
        });

        // The brand name is in the product search index (US-CMP-product-search-index-schema).
        static::updated(function ($brand) {
            if ($brand->wasChanged('name')) {
                \GP247\Shop\Search\ProductSearch::brandChanged((string) $brand->id);
            }
        });
    }

    /**
     * [getUrl description]
     * @return [type] [description]
     */
    public function getUrl($lang = null)
    {
        return gp247_route_front('brand.detail', ['alias' => $this->alias, 'lang' => $lang ?? app()->getLocale()]);
    }

    /*
    Get thumb
    */
    public function getThumb()
    {
        return gp247_image_get_path_thumb($this->image);
    }

    /*
    Get image
    */
    public function getImage()
    {
        return gp247_image_get_path($this->image);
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
        $column = $this->gp247SortColumn($sortBy ?? 'sort');
        if ($column === null) {
            return $query;
        }
        return $query->orderBy($column, self::gp247SortDirection($sortOrder));
    }
    

    /**
     * Get page detail
     *
     * @param   [string]  $key     [$key description]
     * @param   [string]  $type  [id, alias]
     * @param   [int]  $checkActive
     *
     */
    public function getDetail($key, $type = null, $checkActive = 1)
    {
        if (empty($key)) {
            return null;
        }
        $storeId = config('app.storeId');
        $dataSelect = $this->getTable().'.*';
        $data = $this->selectRaw($dataSelect);
        if ($type === null) {
            $data = $data->where($this->getTable().'.id', $key);
        } else {
            // WHY: qualify with the base table so this stays safe if a join is
            // ever added here (a bare column would then be ambiguous, SQL 1052).
            $data = $data->where($this->getTable().'.'.$type, $key);
        }
        if ($checkActive) {
            $data = $data->where($this->getTable() .'.status', 1);
        }
        return $data->first();
    }


    /**
     * Start new process get data
     *
     * @return  new model
     */
    public function start()
    {
        return new ShopBrand;
    }

    /**
     * build Query
     */
    public function buildQuery()
    {
        $storeId = config('app.storeId');
        $dataSelect = $this->getTable().'.*';
        $query = $this->selectRaw($dataSelect)
            ->where($this->getTable().'.status', 1);

        $query = $this->processMoreQuery($query);
        
        if ($this->gp247_random) {
            $query = $query->inRandomOrder();
        } else {
            $checkSort = false;
            if (is_array($this->gp247_sort) && count($this->gp247_sort)) {
                foreach ($this->gp247_sort as  $rowSort) {
                    if (is_array($rowSort) && count($rowSort) == 2) {
                        if ($rowSort[0] == 'sort') {
                            $checkSort = true;
                        }
                        $query = $query->sort($rowSort[0], $rowSort[1]);
                    }
                }
            }
            //Use field "sort" if haven't above
            if (empty($checkSort)) {
                $query = $query->orderBy($this->getTable().'.sort', 'asc');
            }
            //Default, will sort id
            $query = $query->orderBy($this->getTable().'.created_at', 'desc');
        }

        return $query;
    }
}
