<?php
#GP247/Shop/Models/ShopSupplier.php
namespace GP247\Shop\Models;

use Illuminate\Database\Eloquent\Model;


class ShopSupplier extends Model
{
    use \GP247\Core\Models\ModelTrait;
    use \GP247\Core\Models\UuidTrait;

    public $table = GP247_DB_PREFIX.'shop_supplier';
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

    /**
     * [getUrl description]
     * @return [type] [description]
     */
    public function getUrl($lang)
    {
        return gp247_route_front('supplier.detail', ['alias' => $this->alias, 'lang' => $lang ?? app()->getLocale()]);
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
        if ($type === null) {
            $data = $this->where('id', $key);
        } else {
            $data = $this->where($type, $key);
        }
        if ($checkActive) {
            $data = $data->where('status', 1);
        }
        $data = $data->where('store_id', config('app.storeId'));

        return $data->first();
    }


    /**
     * Start new process get data
     *
     * @return  new model
     */
    public function start()
    {
        return new ShopSupplier;
    }


    /**
     * build Query
     */
    public function buildQuery()
    {
        $query = $this->where('status', 1)
        ->where('store_id', config('app.storeId'));

        $query = $this->processMoreQuery($query);
        

        if ($this->gp247_random) {
            $query = $query->inRandomOrder();
        } else {
            if (is_array($this->gp247_sort) && count($this->gp247_sort)) {
                foreach ($this->gp247_sort as  $rowSort) {
                    if (is_array($rowSort) && count($rowSort) == 2) {
                        $query = $query->sort($rowSort[0], $rowSort[1]);
                    }
                }
            }
        }

        return $query;
    }

    protected static function boot()
    {
        parent::boot();
        // before delete() method call this
        static::deleting(
            function ($supplier) {
                //Delete custom field
                (new \GP247\Core\Models\AdminCustomFieldDetail)
                ->join(GP247_DB_PREFIX.'admin_custom_field', GP247_DB_PREFIX.'admin_custom_field.id', GP247_DB_PREFIX.'admin_custom_field_detail.custom_field_id')
                ->where(GP247_DB_PREFIX.'admin_custom_field_detail.rel_id', $supplier->id)
                ->where(GP247_DB_PREFIX.'admin_custom_field.type', $supplier->getTable())
                ->delete();
            }
        );
        //Uuid
        static::creating(function ($model) {
            if (empty($model->{$model->getKeyName()})) {
                $model->{$model->getKeyName()} = gp247_generate_id('SUP');
            }
        });
    }
}
