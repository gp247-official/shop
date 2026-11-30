<?php
#GP247/Shop/Models/ShopProductDescription.php
namespace GP247\Shop\Models;

use Illuminate\Database\Eloquent\Model;

class ShopProductDescription extends Model
{
    use \GP247\Core\Models\ModelTrait;
    
    protected $primaryKey = ['lang', 'product_id'];
    public $incrementing  = false;
    protected $guarded    = [];
    public $timestamps    = false;
    public $table = GP247_DB_PREFIX.'shop_product_description';
    protected $connection = GP247_DB_CONNECTION;

    /**
     * Texts written through this model (e.g. the legacy product form) queue their product for the search index.
     *
     * @return void
     *
     * @aidlc-unit compat-foundation
     * @aidlc-story US-CMP-product-search-index-schema
     */
    protected static function booted()
    {
        static::saved(fn ($row) => \GP247\Shop\Search\ProductSearch::touch([(string) $row->product_id]));
        static::deleted(fn ($row) => \GP247\Shop\Search\ProductSearch::touch([(string) $row->product_id]));
    }
}
