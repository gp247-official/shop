<?php

namespace GP247\Shop\Admin\Models;

use GP247\Shop\Models\ShopCurrency;
use GP247\Shop\Models\ShopOrder;
use GP247\Shop\Models\ShopOrderStatus;
use GP247\Shop\Models\ShopOrderTotal;
use GP247\Shop\Admin\Models\Concerns\ScopesDashboardStore;
use Cache;

class AdminOrder extends ShopOrder
{
    use ScopesDashboardStore;

    public static $mapStyleStatus = [
        '1' => 'info', //new
        '2' => 'primary', //processing
        '3' => 'warning', //Hold
        '4' => 'danger', //Cancel
        '5' => 'success', //Success
        '6' => 'default', //Failed
    ];

    /**
     * Get order detail in admin
     *
     * @param   [type]  $id  [$id description]
     *
     * @return  [type]       [return description]
     */
    public static function getOrderAdmin($id, $storeId = null)
    {
        $data  = self::with(['details', 'orderTotal'])
        ->where('id', $id);
        if ($storeId) {
            $data = $data->where('store_id', $storeId);
        }
        return $data->first();
    }

    /**
     * Get list order in admin
     *
     * @param   [array]  $dataSearch  [$dataSearch description]
     *
     * @return  [type]               [return description]
     */
    public static function getOrderListAdmin(array $dataSearch)
    {
        $keyword      = $dataSearch['keyword'] ?? '';
        $email        = $dataSearch['email'] ?? '';
        $from_to      = $dataSearch['from_to'] ?? '';
        $end_to       = $dataSearch['end_to'] ?? '';
        $sort_order   = $dataSearch['sort_order'] ?? '';
        $arrSort      = $dataSearch['arrSort'] ?? '';
        $order_status = $dataSearch['order_status'] ?? '';
        $storeId      = $dataSearch['storeId'] ?? '';

        $orderList = (new ShopOrder);
        
        if ($storeId) {
            $orderList = $orderList->where('store_id', $storeId);
        }

        if ($order_status) {
            $orderList = $orderList->where('status', $order_status);
        }
        if ($keyword) {
            $orderList = $orderList->where(function ($sql) use ($keyword) {
                $sql->Where('id', 'like', '%'.$keyword.'%')
                    ->orWhere('email', 'like', '%'.$keyword.'%')
                    ->orWhere('first_name', 'like', '%'.$keyword.'%')
                    ->orWhere('last_name', 'like', '%'.$keyword.'%');
            });
        }

        if ($email) {
            $orderList = $orderList->where(function ($sql) use ($email) {
                $sql->Where('email', 'like', '%'.$email.'%');
            });
        }

        if ($from_to) {
            $orderList = $orderList->where(function ($sql) use ($from_to) {
                $sql->Where('created_at', '>=', $from_to);
            });
        }

        if ($end_to) {
            $orderList = $orderList->where(function ($sql) use ($end_to) {
                $sql->Where('created_at', '<=', $end_to);
            });
        }

        if ($sort_order && array_key_exists($sort_order, $arrSort)) {
            $field = explode('__', $sort_order)[0];
            $sort_field = explode('__', $sort_order)[1];
            $orderList = $orderList->sort($field, $sort_field);
        } else {
            $orderList = $orderList->sort('created_at', 'desc');
        }
        $orderList = $orderList->paginate(20);

        return $orderList;
    }

    /**
     * Insert order total
     *
     * @param   [type]  $dataInsert  [$dataInsert description]
     *
     * @return  [type]               [return description]
     */
    public static function insertOrderTotal($dataInsert)
    {
        $dataInsert = gp247_text_plain($dataInsert);
        return ShopOrderTotal::insert($dataInsert);
    }

    /**
     * Get item order total, then re-sort
     * @param  [int] $order_id [description]
     * @return [array]           [description]
     */
    public static function getOrderTotal($orderId)
    {
        $objects = ShopOrderTotal::where('order_id', $orderId)->get()->toArray();
        usort($objects, function ($a, $b) {
            if ($a['sort'] > $b['sort']) {
                return 1;
            } else {
                return -1;
            }
        });
        return $objects;
    }

    /**
     * Get row order total
     *
     * @param   [type]  $rowId  [$rowId description]
     *
     * @return  [type]          [return description]
     */
    public static function getRowOrderTotal($rowId)
    {
        return ShopOrderTotal::find($rowId);
    }

    /**
     * Change one amount an admin edits directly (shipping, discount, other fee), then
     * recompute everything that follows from it.
     *
     * @param array{id: int|string, value: float|int, text: string} $dataRowTotal
     * @return void
     */
    public static function updateRowOrderTotal($dataRowTotal)
    {
        \DB::connection(GP247_DB_CONNECTION)->transaction(function () use ($dataRowTotal): void {
            $row = ShopOrderTotal::findOrFail($dataRowTotal['id']);
            ShopOrder::lockRow($row->order_id);
            $row->value = $dataRowTotal['value'];
            $row->text = $dataRowTotal['text'];
            $row->updated_at = gp247_time_now();
            $row->save();

            // WHY plain sums: the stored values are non-negative magnitudes and the sign belongs
            // to the total's formula (ADR shop-admin_money-sign-convention D1/D2). The other rows
            // are derived from the lines, or are payments (D3).
            $sums = ShopOrderTotal::where('order_id', $row->order_id)->get()->groupBy('code')->map->sum('value');
            $order = ShopOrder::findOrFail($row->order_id);
            foreach (['discount', 'shipping', 'other_fee'] as $code) {
                $order->{$code} = $sums[$code] ?? 0;
            }
            $order->save();

            // The discount reaches the LINES: it changes the taxable base of every one of them
            // (ADR shop-admin_order-discount-pre-tax D7).
            self::updateSubTotal($row->order_id);
        });
    }

    /**
     * Recompute an order from its lines: discount shares, tax, total, balance, payment status.
     * Any failure is thrown, so the caller's transaction undoes the edit that led here.
     *
     * @param int|string $orderId
     * @return int 1
     *
     * @aidlc-story US-SADM-order-discount-pre-tax
     * @aidlc-story US-SADM-order-payment-ledger
     */
    public static function updateSubTotal($orderId)
    {
        \DB::connection(GP247_DB_CONNECTION)->transaction(function () use ($orderId): void {
            ShopOrder::lockRow($orderId);
            $order = ShopOrder::findOrFail($orderId);
            $order->syncOrderTotals($order->reallocateDiscountAndTax());
        });

        return 1;
    }


    /**
     * Get country order in year
     *
     * @return  [type]  [return description]
    */
    public static function getCountryInYear()
    {
        return self::selectRaw('country, count(id) as count')
        ->whereRaw('DATE(created_at) >=  DATE_SUB(DATE(NOW()), INTERVAL 12 MONTH)')
        ->groupBy('country')
        ->orderBy('count', 'desc')
        ->get();
    }

    /**
     * Get device order in year
     *
     * @return  [type]  [return description]
    */
    public static function getDeviceInYear()
    {
        return self::selectRaw('device_type, count(id) as count')
        ->whereRaw('DATE(created_at) >=  DATE_SUB(DATE(NOW()), INTERVAL 12 MONTH)')
        ->groupBy('device_type')
        ->orderBy('count', 'desc')
        ->get();
    }
    
    /**
     * Dashboard revenue by month over the last 12 months — "order value placed".
     *
     * Semantics (ADR shop-admin_revenue-semantics): the VALUE OF ORDERS PLACED, by
     * placed date (created_at), converted to base. It deliberately differs from the
     * per-currency completed-order report and the InOut cash book (money collected by
     * paid_at) — each screen declares what it measures.
     *
     * Fixes three real bugs (modification 20260830T120405):
     *  - excludes Canceled/Failed (used to count them);
     *  - COALESCE(NULLIF(exchange_rate,0),1) so an order with a missing rate is not
     *    dropped by `total/NULL = NULL` (base orders are rate 1 — a deliberate default,
     *    not a guessed rate);
     *  - store scope (root sees all; a specific store filters), parity with OrderManager.
     *
     * @param int|string|null $storeId Null/root = all stores; otherwise this store only.
     * @return \Illuminate\Support\Collection
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-revenue-semantics
     * @aidlc-adr shop-admin_revenue-semantics
     */
    public static function getSumOrderTotalInYear($storeId = null)
    {
        return self::scopePlacedRevenue(
            self::selectRaw('DATE_FORMAT(created_at, "%Y-%m") AS ym, SUM(total/COALESCE(NULLIF(exchange_rate,0),1) * ' . ShopCurrency::baseFactorSql() . ') AS total_amount')
                ->whereRaw('DATE_FORMAT(created_at, "%Y-%m") >=  DATE_FORMAT(DATE_SUB(CURRENT_DATE(), INTERVAL 12 MONTH), "%Y-%m")'),
            $storeId
        )->groupBy('ym')->get();
    }

    /**
     * Dashboard order count by month — same scope as getSumOrderTotalInYear so the
     * "count" and "revenue" series line up (excludes Canceled/Failed, store-scoped).
     *
     * @param int|string|null $storeId Null/root = all stores; otherwise this store only.
     * @return \Illuminate\Support\Collection
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-revenue-semantics
     * @aidlc-adr shop-admin_revenue-semantics
     */
    public static function getCountOrderTotalInYear($storeId = null)
    {
        return self::scopePlacedRevenue(
            self::selectRaw('DATE_FORMAT(created_at, "%Y-%m") AS ym, count(*) AS count')
                ->whereRaw('DATE_FORMAT(created_at, "%Y-%m") >=  DATE_FORMAT(DATE_SUB(CURRENT_DATE(), INTERVAL 12 MONTH), "%Y-%m")'),
            $storeId
        )->groupBy('ym')->get();
    }

    /**
     * Dashboard revenue by day over the last month — "order value placed".
     * Same semantics and fixes as getSumOrderTotalInYear.
     *
     * @param int|string|null $storeId Null/root = all stores; otherwise this store only.
     * @return \Illuminate\Support\Collection
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-revenue-semantics
     * @aidlc-adr shop-admin_revenue-semantics
     */
    public static function getSumOrderTotalInMonth($storeId = null)
    {
        return self::scopePlacedRevenue(
            self::selectRaw('DATE_FORMAT(created_at, "%m-%d") AS md,
            SUM(total/COALESCE(NULLIF(exchange_rate,0),1) * ' . ShopCurrency::baseFactorSql() . ') AS total_amount, count(id) AS total_order')
                ->whereRaw('created_at >=  DATE_FORMAT(DATE_SUB(CURRENT_DATE(), INTERVAL 1 MONTH), "%Y-%m-%d")'),
            $storeId
        )->groupBy('md')->get();
    }

    /**
     * Apply the shared "placed revenue" scope: exclude Canceled/Failed, and filter by
     * store when a non-root store is given (root/null sees all — parity with OrderManager).
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param int|string|null $storeId
     * @return \Illuminate\Database\Eloquent\Builder
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-revenue-semantics
     */
    private static function scopePlacedRevenue($query, $storeId)
    {
        $query->whereNotIn('status', [ShopOrderStatus::CANCELED, ShopOrderStatus::FAILED]);

        return self::applyDashboardStore($query, $storeId);
    }


    /**
     * Dashboard KPI: number of orders, store-scoped (root/null = every store).
     *
     * @param int|string|null $storeId Null/root = all stores; otherwise this store only.
     * @return int
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-dashboard-store-scope
     */
    public static function getTotalOrder($storeId = null)
    {
        return self::applyDashboardStore(self::query(), $storeId)->count();
    }


    /**
     * Get count order new
     *
     * @return  [type]  [return description]
     */
    public static function getCountOrderNew($storeId = null)
    {
        return self::applyDashboardStore(self::where('status', 1), $storeId)
        ->count();
    }
    
    /**
     * Dashboard "latest orders": the 10 newest orders, store-scoped (root/null = every store).
     *
     * @param int|string|null $storeId Null/root = all stores; otherwise this store only.
     * @return \Illuminate\Database\Eloquent\Collection
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-dashboard-store-scope
     */
    public static function getTopOrder($storeId = null)
    {
        return self::applyDashboardStore(self::with('orderStatus'), $storeId)
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get();
    }

    /**
     * Sum amount order
     *
     * @param   [type]  $storeId  [$storeId description]
     *
     * @return  [type]            [return description]
     */
    public static function getSumAmountOrder($storeId = null) {
        $data = (new AdminOrder)
        ->selectRaw('sum(total) as total_sum, currency')
        ->where('status', 5);//Only process order completed
        // Root / null = every store, like every other figure of the dashboard and the report.
        $data = self::applyDashboardStore($data, $storeId);
        $data = $data->groupBy('currency')
        ->get()
        ->toArray();
        return $data;
    }
}
