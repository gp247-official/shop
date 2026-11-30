<?php
namespace GP247\Shop\Models;

use Illuminate\Database\Eloquent\Model;

class ShopCategoryDescription extends Model
{
    use \GP247\Core\Models\ModelTrait;
    
    protected $primaryKey = ['category_id', 'lang'];
    public $incrementing  = false;
    public $timestamps    = false;
    public $table = GP247_DB_PREFIX.'shop_category_description';
    protected $connection = GP247_DB_CONNECTION;
    protected $guarded    = [];

    /**
     * A category name written through this model marks the category's products stale in the search index.
     *
     * @return void
     *
     * @aidlc-unit compat-foundation
     * @aidlc-story US-CMP-product-search-index-schema
     */
    protected static function booted()
    {
        static::saved(fn ($row) => \GP247\Shop\Search\ProductSearch::categoryChanged((string) $row->category_id));
    }
}
