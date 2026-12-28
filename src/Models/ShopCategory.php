<?php
namespace GP247\Shop\Models;

use GP247\Shop\Models\ShopCategoryDescription;
use GP247\Shop\Models\ShopProduct;
use GP247\Core\Models\AdminStore;
use Illuminate\Database\Eloquent\Model;


class ShopCategory extends Model
{
    
    use \GP247\Core\Models\ModelTrait;
    use \GP247\Core\Models\UuidTrait;
    
    public $table = GP247_DB_PREFIX . 'shop_category';
    protected $guarded = [];
    protected $connection = GP247_DB_CONNECTION;

    protected $gp247_parent = ''; // category id parent
    protected $gp247_top = 'all'; // 1 - category display top, 0 -non top, all - all

    public function products()
    {
        return $this->belongsToMany(ShopProduct::class, GP247_DB_PREFIX . 'shop_product_category', 'category_id', 'product_id');
    }
    /**
     * The store that owns this category (1-1 ownership).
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

    public function descriptions()
    {
        return $this->hasMany(ShopCategoryDescription::class, 'category_id', 'id');
    }
    //Function get text description
    public function getText()
    {
        return $this->descriptions()->where('lang', gp247_get_locale())->first();
    }
    public function getTitle()
    {
        return $this->getText()->name ?? '';
    }
    public function getDescription()
    {
        return $this->getText()->description ?? '';
    }
    public function getKeyword()
    {
        return $this->getText()->keyword?? '';
    }
    //End  get text description

    /**
     * Get category parent
     */
    public function getParent()
    {
        return $this->getDetail($this->parent);
    }

    protected static function boot()
    {
        parent::boot();
        // Alias change => automatic 301; saves/deletes => IndexNow (US-SEO-alias-auto-redirect, US-SEO-indexnow).
        // WHY class_exists: shop must keep booting on a gp247/front older than SEO phase 2.
        if (class_exists(\GP247\Front\Library\SeoUrlLifecycle::class)) {
            \GP247\Front\Library\SeoUrlLifecycle::watch(static::class, 'category');
        }
        // before delete() method call this
        static::deleting(function ($category) {
            // Own SEO values go with the content (US-SEO-content-meta).
            \GP247\Front\Library\SeoContentMeta::forget('category', $category->id);
            // Its products lose this category name in the search index (marked before the links go).
            \GP247\Shop\Search\ProductSearch::categoryChanged((string) $category->id);
            //Delete category descrition
            $category->descriptions()->delete();
            $category->products()->detach();

            //Delete custom field
            (new \GP247\Core\Models\AdminCustomFieldDetail)
            ->join(GP247_DB_PREFIX.'admin_custom_field', GP247_DB_PREFIX.'admin_custom_field.id', GP247_DB_PREFIX.'admin_custom_field_detail.custom_field_id')
            ->where(GP247_DB_PREFIX.'admin_custom_field_detail.rel_id', $category->id)
            ->where(GP247_DB_PREFIX.'admin_custom_field.type', $category->getTable())
            ->delete();


        });
        //Uuid
        static::creating(function ($model) {
            if (empty($model->{$model->getKeyName()})) {
                $model->{$model->getKeyName()} = gp247_generate_id();
            }
        });

        // Category names are in the product search index (US-CMP-product-search-index-schema).
        // Only a touch (the writer saved new texts): sort, status or parent do not change what is indexed.
        static::updated(function ($category) {
            if (array_diff(array_keys($category->getChanges()), [$category->getUpdatedAtColumn()]) === []) {
                \GP247\Shop\Search\ProductSearch::categoryChanged((string) $category->id);
            }
        });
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

    public function getUrl($lang = null)
    {
        return gp247_route_front('category.detail', ['alias' => $this->alias, 'lang' => $lang ?? app()->getLocale()]);
    }

    
    /**
     * Order by a column of the category (or its description); an unknown column is ignored
     * and the direction is asc unless 'desc' (US-CMP-dynamic-sql-guard).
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
        $sortBy = $this->gp247SortColumn($sortBy ?? 'sort');
        if ($sortBy === null) {
            return $query;
        }
        // WHY: buildQuery joins admin_store (multi-store) alongside the description
        // left-join, so an unqualified sort column such as 'id'/'created_at'/'status'
        // would be ambiguous (SQL 1052). Qualify bare column names of the base table.
        if (strpos($sortBy, '.') === false && in_array($sortBy, $this->gp247TableColumns($this->getTable()), true)) {
            $sortBy = $this->getTable() . '.' . $sortBy;
        }
        return $query->orderBy($sortBy, self::gp247SortDirection($sortOrder));
    }

    /**
     * Sortable tables: the category and its description (joined by buildQuery()).
     *
     * @return array<int, string>
     *
     * @aidlc-unit compat-foundation
     * @aidlc-story US-CMP-dynamic-sql-guard
     */
    public function gp247SortTables(): array
    {
        return [$this->getTable(), (new ShopCategoryDescription)->getTable()];
    }

    /**
     * Get categoy detail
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
        $tableDescription = (new ShopCategoryDescription)->getTable();
        $dataSelect = $this->getTable().'.*, '.$tableDescription.'.*';
        $category = $this->selectRaw($dataSelect)
            ->leftJoin($tableDescription, $tableDescription . '.category_id', $this->getTable() . '.id')
            ->where($tableDescription . '.lang', gp247_get_locale());

        if (gp247_store_check_multi_store_installed()) {
            // WHY: 1-1 ownership — filter by the category's own store_id column and
            // still require the owning store to be active (join admin_store).
            $tableStore = (new AdminStore)->getTable();
            $category = $category->join($tableStore, $tableStore . '.id', $this->getTable() . '.store_id');
            $category = $category->where($tableStore . '.status', '1');
            $category = $category->where($this->getTable() . '.store_id', $storeId);
        }

        if ($type === null) {
            $category = $category->where($this->getTable().'.id', $key);
        } else {
            // WHY: qualify with the base table. When multi-store is installed
            // getDetail joins admin_store (and description is always left-joined),
            // so a bare column name like 'id' is ambiguous across tables (SQL 1052).
            $category = $category->where($this->getTable().'.'.$type, $key);
        }
        if ($checkActive) {
            $category = $category->where($this->getTable() .'.status', 1);
        }
        return $category->first();
    }
    


    /**
     * Start new process get data
     *
     * @return  new model
     */
    public function start()
    {
        return new ShopCategory;
    }

    /**
     * Set category parent
     */
    public function setParent($parent)
    {
        $this->gp247_parent = $parent;
        return $this;
    }

    /**
     * Set top value
     */
    private function setTop($top)
    {
        if ($top === 'all') {
            $this->gp247_top = $top;
        } else {
            $this->gp247_top = (int)$top ? 1 : 0;
        }
        return $this;
    }

    /**
     * Category root
     */
    public function getCategoryRoot()
    {
        $this->setParent(null);
        return $this;
    }

    /**
     * Category top
     */
    public function getCategoryTop()
    {
        $this->setTop(1);
        return $this;
    }

    /**
     * build Query
     */
    public function buildQuery()
    {
        $storeId = config('app.storeId');
        $tableDescription = (new ShopCategoryDescription)->getTable();
        $dataSelect = $this->getTable().'.*, '.$tableDescription.'.*';
        //description
        $query = $this->selectRaw($dataSelect)
            ->leftJoin($tableDescription, $tableDescription . '.category_id', $this->getTable() . '.id')
            ->where($tableDescription . '.lang', gp247_get_locale());
        //search keyword
        if ($this->gp247_keyword !='') {
            $query = $query->where(function ($sql) use ($tableDescription) {
                $sql->where($tableDescription . '.name', 'like', '%' . $this->gp247_keyword . '%')
                ->orWhere($tableDescription . '.keyword', 'like', '%' . $this->gp247_keyword . '%')
                ->orWhere($tableDescription . '.description', 'like', '%' . $this->gp247_keyword . '%');
            });
        }

        if (gp247_store_check_multi_store_installed()) {
            // WHY: 1-1 ownership — filter by the category's own store_id column and
            // still require the owning store to be active (join admin_store).
            $tableStore = (new AdminStore)->getTable();
            $query = $query->join($tableStore, $tableStore . '.id', $this->getTable() . '.store_id');
            $query = $query->where($tableStore . '.status', '1');
            $query = $query->where($this->getTable() . '.store_id', $storeId);
        }

        $query = $query->where($this->getTable().'.status', 1);

        if (empty($this->gp247_parent)) {
            // Parent is root with parent is null or empty
            $query = $query->where(function ($sql) {
                $sql->where('parent', "")
                    ->orWhereNull('parent');
            });
        } else {
            $query = $query->where('parent', $this->gp247_parent);
        }

        if ($this->gp247_top !== 'all') {
            $query = $query->where($this->getTable().'.top', $this->gp247_top);
        }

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

    /**
     * Get list id sub categories, including itself
     *
     * @param   string  $cId  [$cId description]
     *
     * @return  array         [return description]
     */
    public function getListSub(string $cId):array {
        $arrayReturn = [$cId];
        $arrayMid = $this->where('parent', $cId)->pluck('id')->toArray();
        $arraySmall = $this->whereIn('parent', $arrayMid)->pluck('id')->toArray();
        return array_merge($arrayReturn, $arrayMid, $arraySmall);
    }
}
