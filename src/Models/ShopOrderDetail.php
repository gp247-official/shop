<?php
#GP247/Shop/Models/ShopOrderDetail.php
namespace GP247\Shop\Models;

use GP247\Shop\Exceptions\OutOfStockException;
use GP247\Shop\Models\ShopProduct;
use Illuminate\Database\Eloquent\Model;

class ShopOrderDetail extends Model
{
    use \GP247\Core\Models\ModelTrait;
    use \GP247\Core\Models\UuidTrait;
    
    protected $table = GP247_DB_PREFIX.'shop_order_detail';
    protected $connection = GP247_DB_CONNECTION;
    protected $guarded = [];

    /**
     * Cast the decimal(16,6) exchange_rate line snapshot to a number (Laravel
     * hands a raw decimal column back as a string), so consumers do arithmetic
     * on a numeric value (ADR compat-foundation_exchange-rate-precision).
     *
     * @var array<string, string>
     */
    protected $casts = ['exchange_rate' => 'float'];
    public function order()
    {
        return $this->belongsTo(ShopOrder::class, 'order_id', 'id');
    }

    public function product()
    {
        return $this->belongsTo(ShopProduct::class, 'product_id', 'id');
    }

    public function updateDetail($id, $data)
    {
        return $this->where('id', $id)->update($data);
    }
    /**
     * Write order lines and take their goods from stock.
     *
     * @param array<int, array<string, mixed>> $data
     * @param bool                             $moveStock False for an order whose goods are not taken
     *                                                    from this shop's stock (cancelled, imported).
     * @return void
     * @throws OutOfStockException When the stock runs out meanwhile; the caller rolls back.
     */
    public function addNewDetail(array $data, bool $moveStock = true)
    {
        if ($data) {
            // WHY: insert() is a query-builder write that bypasses the `creating`
            // model event, so the integrity guard must be applied here explicitly
            // for every row (NFR-MAINT-order-line-integrity-guard, US-SADM-order-line-integrity).
            foreach ($data as $item) {
                self::assertLineIntegrity($item);
            }
            $this->insert($data);
            if (!$moveStock) {
                return;
            }
            //Update stock, sold
            foreach ($data as $key => $item) {
                // Atomic decrement: throw when it refuses (a concurrent order took the
                // stock after the caller's pre-check) so a transactional caller rolls
                // the whole order back (ADR compat-foundation_atomic-stock-movement).
                if (!ShopProduct::updateStock($item['product_id'], $item['qty'])) {
                    throw new OutOfStockException(gp247_language_render('cart.item_over_qty', ['sku' => $item['sku'] ?? '', 'qty' => $item['qty']]));
                }
            }
        }
    }

    /**
     * Guard the minimum integrity of an order-detail row: every line must be tied
     * to a real product (non-empty product_id) and carry a non-empty name.
     *
     * Shared single source so no caller can persist an empty "ghost" line — an
     * empty product_id ('' or null) once slipped through because the column is
     * CHAR(36) NOT NULL (which does not forbid the empty string) with no foreign
     * key. Called from addNewDetail() (query-builder insert) and the `creating`
     * event (Eloquent create) so both write paths are covered.
     *
     * @param array<string, mixed> $row Order-detail attributes about to be written.
     * @return void
     * @throws \InvalidArgumentException When product_id or name is empty.
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-order-line-integrity
     * @aidlc-adr shop-admin_order-line-integrity
     */
    private static function assertLineIntegrity(array $row): void
    {
        if (trim((string) ($row['product_id'] ?? '')) === '') {
            throw new \InvalidArgumentException('Order detail requires a non-empty product_id.');
        }
        if (trim((string) ($row['name'] ?? '')) === '') {
            throw new \InvalidArgumentException('Order detail requires a non-empty name.');
        }
    }

    protected static function boot()
    {
        parent::boot();
        // ╔══════════════════════════════════════════════════════════════════╗
        // ║  STOCK-RESTORE — SINGLE-ROW PATH ONLY                           ║
        // ╠══════════════════════════════════════════════════════════════════╣
        // ║  This event fires ONLY when a detail row is deleted via          ║
        // ║  Eloquent $detail->delete() — i.e. one row at a time.           ║
        // ║                                                                  ║
        // ║  It does NOT fire for:                                           ║
        // ║    $order->details()->delete()  ← query-builder bulk delete      ║
        // ║  That path is used by ShopOrder::boot() deleting, which         ║
        // ║  already restores stock manually BEFORE the bulk delete.         ║
        // ║                                                                  ║
        // ║  ⚠️  DANGER — double-restore scenario:                           ║
        // ║  If ShopOrder::boot() is ever changed to delete detail rows      ║
        // ║  one-by-one via Eloquent ($detail->delete()), this event will    ║
        // ║  fire FOR EACH ROW in addition to ShopOrder's manual restore     ║
        // ║  → updateStock() runs twice per row → stock inflated silently.  ║
        // ║                                                                  ║
        // ║  See ShopOrder::boot() for the full contract and the explicit    ║
        // ║  warning against that refactor.                                  ║
        // ╚══════════════════════════════════════════════════════════════════╝
        static::deleting(function ($model) {
            // The goods of this order are not taken from stock (cancelled, or imported from
            // another system): giving them back would invent inventory.
            if (ShopOrder::where('id', $model->order_id)->value('stock_returned_at') !== null) {
                return;
            }

            ShopProduct::updateStock($model->product_id, -(float) $model->qty);

            // Symmetric with the stock restore above: a time-boxed sale keeps its own
            // quota (ProductFlashSale plugin), and removing a line from an order must
            // give those units back too, or the sale stays "sold out" for goods that
            // went back on the shelf. Safe on the whole-order path: that one deletes
            // detail rows through the query builder, so this event does not fire and
            // the quota is released once, by returnStockToInventory().
            if (function_exists('gp247_product_flash_release_stock')) {
                gp247_product_flash_release_stock($model->product_id, (int) $model->qty);
            }
        });

        //Uuid
        static::creating(function ($model) {
            // WHY: last-resort integrity guard for the Eloquent create() path
            // (storefront ShopOrder::addOrderDetail) — mirrors the addNewDetail
            // guard so no channel can persist a productless line
            // (NFR-MAINT-order-line-integrity-guard).
            self::assertLineIntegrity([
                'product_id' => $model->product_id,
                'name' => $model->name,
            ]);

            if (empty($model->{$model->getKeyName()})) {
                $model->{$model->getKeyName()} = gp247_generate_id('ODD');
            }
        });
    }
}
