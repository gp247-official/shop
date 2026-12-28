<?php

namespace GP247\Shop\Admin\Livewire;

use GP247\Core\AdminShell\Infrastructure\ResourcePanel;
use GP247\Core\Models\AdminCountry;
use GP247\Shop\Admin\Livewire\Concerns\HasOrderItems;
use GP247\Shop\Admin\Models\AdminOrder;
use GP247\Shop\Exceptions\OutOfStockException;
use GP247\Shop\Models\ShopOrder;
use GP247\Shop\Models\ShopOrderTransaction;
use GP247\Shop\Models\ShopOrderStatus;
use GP247\Shop\Models\ShopPaymentStatus;
use GP247\Shop\Models\ShopShippingStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Order manager (shop-admin Unit, group E, US-SADM-003) on the core ResourcePanel
 * base. The base route is a store-scoped, filterable order LIST; the edit/{id}
 * route is a bespoke order DETAIL (customer info, line items, total breakdown,
 * status history) — the view renders one or the other on $editingId.
 *
 * Everything reuses the legacy backend so the domain is untouched (MC-008, rule
 * ui-tailadmin P1): AdminOrder::getOrderListAdmin/getOrderAdmin for read, the
 * status columns + ShopOrderHistory for the workflow (parity with
 * AdminOrderController::postOrderUpdate), the HasOrderItems trait for line-item
 * editing, and gp247_order_process_after_success + the legacy invoice route for
 * email/print. Gated by `admin_order` (Layer-2 on every mutating action).
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-003
 * @aidlc-adr ADR-001, ADR-005, ADR-006, ADR-007
 */
class OrderManager extends ResourcePanel
{
    use HasOrderItems;

    protected ?string $permission = 'admin_order';

    /** Editable header/status fields surfaced on the detail screen. */
    private const FIELDS = [
        'email', 'first_name', 'last_name', 'phone', 'company', 'country',
        'postcode', 'city', 'district', 'ward', 'address1', 'address2', 'address3',
        'comment', 'payment_method', 'shipping_method',
    ];

    /**
     * Header columns saveOrderInfo() may write — email is deliberately absent
     * (read-only, parity with the legacy screen), and the whitelist is fixed so
     * no extra form key can ever reach the UPDATE (US-SADM-order-info-edit).
     * The full address block (city/district/address1-3/postcode) is editable so
     * an admin can correct any part of the shipping snapshot (QĐ-6).
     */
    private const HEADER_FIELDS = [
        'first_name', 'last_name', 'phone', 'company', 'city', 'district', 'ward',
        'address1', 'address2', 'address3', 'country', 'postcode',
        'comment', 'payment_method', 'shipping_method',
    ];

    /**
     * shop_order_total codes editable via updateTotalRow() — the derived rows
     * (subtotal/tax/total) are recomputed from line items, never set directly.
     *
     * `received` is deliberately absent: it is a PAYMENT, not a component of the
     * order document. Since the payment ledger it is not edited as a figure at all —
     * money is added with recordPayment()/recordRefund(), one row per movement
     * (ADR shop-admin_money-sign-convention D3, ADR shop_order-payment-ledger).
     */
    private const EDITABLE_TOTAL_CODES = ['shipping', 'discount', 'other_fee'];

    /** @var string Order-status filter (list). */
    public string $filterStatus = '';

    /** @var string From-date filter, Y-m-d (list). */
    public string $filterFrom = '';

    /** @var string To-date filter, Y-m-d (list). */
    public string $filterTo = '';

    /** @var array<string, mixed> Read-only snapshot of the editing order (detail view). */
    public array $order = [];

    /**
     * Codes of the address fields chosen from an address plugin's lists on the edit form,
     * keyed by field name. Sent by the browser, so checked on the server when saving.
     *
     * @var array<string, string>
     */
    public array $addressCodes = [];

    /** @var array<int, array<string, mixed>> Order total breakdown rows (detail view). */
    public array $totals = [];

    /** @var array<int, array<string, mixed>> Order status-change history (detail view). */
    public array $history = [];

    /**
     * Current admin store id (falls back to the root store).
     *
     * @return int|string
     */
    private function storeId()
    {
        return session('adminStoreId', defined('GP247_STORE_ID_ROOT') ? GP247_STORE_ID_ROOT : 1);
    }

    /**
     * Whether the root admin manages orders across ALL stores: a
     * multi-store/multi-vendor plugin is active and the session store is
     * root. v1 parity — AdminOrderController::index listed every store's
     * orders (with a store column) at root; scoping to one store here made
     * sub-store orders unreachable in admin.
     *
     * @return bool
     */
    private function showAllStores(): bool
    {
        $root = defined('GP247_STORE_ID_ROOT') ? GP247_STORE_ID_ROOT : 1;

        return (gp247_store_check_multi_partner_installed() || gp247_store_check_multi_store_installed())
            && (string) $this->storeId() === (string) $root;
    }

    /**
     * Store-scoped order query with the list filters (status + date range)
     * applied when set — parity with AdminOrder::getOrderListAdmin (which
     * only filters store_id when one is given; root + multi-store sees all).
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected function baseQuery()
    {
        $query = AdminOrder::query();
        if (!$this->showAllStores()) {
            $query->where('store_id', $this->storeId());
        }

        if ($this->filterStatus !== '') {
            $query->where('status', $this->filterStatus);
        }
        if ($this->filterFrom !== '') {
            $query->where('created_at', '>=', $this->filterFrom . ' 00:00:00');
        }
        if ($this->filterTo !== '') {
            $query->where('created_at', '<=', $this->filterTo . ' 23:59:59');
        }

        return $query;
    }

    /**
     * @return array<int, string>
     */
    protected function searchable(): array
    {
        return ['id', 'email', 'first_name', 'last_name'];
    }

    /**
     * Language keys naming the searched columns (shown in the search box).
     *
     * @return array<string, string>
     *
     * @aidlc-story US-admin-shell-list-search-scope-hint
     */
    protected function searchLabels(): array
    {
        return [
            'id' => 'order.id',
            'email' => 'customer.email',
            'first_name' => 'customer.first_name',
            'last_name' => 'customer.last_name',
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function sortableColumns(): array
    {
        return ['id', 'total', 'status', 'created_at'];
    }

    /**
     * @return array<int, string>
     */
    protected function defaultSort(): array
    {
        return ['created_at', 'desc'];
    }

    /**
     * @return string
     */
    protected function panelView(): string
    {
        return 'gp247-shop-admin::order-manager';
    }

    /**
     * Base render plus the per-order store column data, shown to the root
     * admin when a multi-store/multi-vendor plugin is active (v1 parity:
     * the shop_store column of AdminOrderController::index). Store code +
     * domain come from the cached AdminStore::getListAll() via each order's
     * own store_id column — no extra per-page query.
     *
     * @return \Illuminate\Contracts\View\View
     */
    public function render(): \Illuminate\Contracts\View\View
    {
        $showStoreColumn = $this->showAllStores() && $this->editingId === null;

        $storeList = [];
        if ($showStoreColumn) {
            foreach (\GP247\Core\Models\AdminStore::getListAll() as $id => $store) {
                $storeList[$id] = ['code' => (string) $store->code, 'domain' => (string) $store->domain];
            }
        }

        return view($this->panelView(), [
            'rows' => $this->rows(),
            'showStoreColumn' => $showStoreColumn,
            'storeList' => $storeList,
        ])->layout('gp247-admin::layouts.admin', ['title' => $this->pageTitle()]);
    }

    /**
     * @return string
     */
    protected function pageTitle(): string
    {
        // WHY: one ResourcePanel serves both faces; branch on $editingId so the
        // LIST shows "order list" instead of the detail title (fixed mislabel).
        return $this->editingId
            ? gp247_language_render('order.order_detail')
            : gp247_language_render('admin.order.list');
    }

    /**
     * @return string
     */
    protected function baseRoute(): string
    {
        // WHY: use the cutover (PA-1) clean route space `admin_order.*` at
        // `/order/...` as canonical — consistent with the admin menu and the
        // invoice link (`admin_order.invoice`). The ResourcePanel only uses this
        // to redirect back to the list after save/delete; RBAC is driven by the
        // separate `$permission = 'admin_order'`, so this does not affect access.
        return 'admin_order.index';
    }

    /**
     * @return array<string, mixed>
     */
    protected function formDefaults(): array
    {
        $defaults = ['status' => 0, 'payment_status' => 1, 'shipping_status' => 1];
        foreach (self::FIELDS as $field) {
            $defaults[$field] = '';
        }

        return $defaults;
    }

    /**
     * Reset the detail sub-state alongside the base form.
     *
     * @return void
     */
    public function resetForm(): void
    {
        parent::resetForm();
        $this->order = [];
        $this->totals = [];
        $this->history = [];
        $this->items = [];
        $this->addressCodes = [];
        $this->resetItemForm();
    }

    /**
     * Load an order's header into the form and its items/totals/history into the
     * detail sub-state.
     *
     * @param \GP247\Shop\Models\ShopOrder $model
     * @return array<string, mixed>
     */
    protected function fillForm($model): array
    {
        $this->loadOrderState($model);
        $this->resetItemForm();
        // WHY: codes picked while editing another order must not follow into this one.
        $this->addressCodes = [];

        $form = [
            'status' => (int) $model->status,
            'payment_status' => (int) $model->payment_status,
            'shipping_status' => (int) $model->shipping_status,
        ];
        foreach (self::FIELDS as $field) {
            $form[$field] = (string) ($model->{$field} ?? '');
        }

        return $form;
    }

    /**
     * Populate the read-only order snapshot, line items, totals and history.
     *
     * @param \GP247\Shop\Models\ShopOrder $model
     * @return void
     */
    private function loadOrderState($model): void
    {
        $this->order = [
            'id' => (string) $model->id,
            'email' => (string) $model->email,
            'name' => trim($model->first_name . ' ' . $model->last_name),
            'phone' => (string) $model->phone,
            // Canonical address order: city -> district -> address1/2/3.
            // array_filter drops empty parts so an order stored before city/district
            // existed still renders exactly as before.
            'address' => implode(' ', array_filter([
                (string) ($model->city ?? ''), (string) ($model->district ?? ''), (string) ($model->ward ?? ''),
                (string) $model->address1, (string) $model->address2, (string) $model->address3,
            ])),
            'city' => (string) ($model->city ?? ''),
            'district' => (string) ($model->district ?? ''),
            'ward' => (string) ($model->ward ?? ''),
            'address1' => (string) $model->address1,
            'address2' => (string) $model->address2,
            'address3' => (string) $model->address3,
            'postcode' => (string) $model->postcode,
            'country' => (string) $model->country,
            'currency' => (string) $model->currency,
            // Exchange rate snapshotted at checkout, surfaced read-only on the
            // order-detail totals card so the admin sees the order's currency unit
            // and the rate used. US-SADM-order-currency-display.
            'exchange_rate' => (float) $model->exchange_rate,
            'subtotal' => (float) $model->subtotal,
            'tax' => (float) $model->tax,
            'shipping' => (float) $model->shipping,
            'discount' => (float) $model->discount,
            'other_fee' => (float) $model->other_fee,
            'total' => (float) $model->total,
            'received' => (float) $model->received,
            'balance' => (float) $model->balance,
            'payment_method' => (string) $model->payment_method,
            'shipping_method' => (string) $model->shipping_method,
            'created_at' => (string) $model->created_at,
            'store_id'   => (string) $model->store_id,
            // WHY: store_id is write-once provenance (ADR shop-admin_admin-order-store-assignment);
            // resolve the display name only when a multi-store plugin is active so the
            // detail view can render a read-only store badge without a Blade helper call.
            'store_name' => (gp247_store_check_multi_partner_installed() || gp247_store_check_multi_store_installed())
                ? (string) (\GP247\Core\Models\AdminStore::getListTitle()[(string) $model->store_id] ?? '')
                : '',
        ];

        $this->refreshItems();
        $this->totals = AdminOrder::getOrderTotal($model->id);
        $this->history = $this->historyWithActors($model);
    }

    /**
     * The order's history, each entry labelled with WHO made the change.
     *
     * The timeline used to lead with a raw timestamp (`2026-08-29T10:03:00.000000Z`),
     * which is the least useful thing an audit line can say: the reader already knows
     * roughly when, and what they actually need is who. The id was recorded all along —
     * it simply was never resolved to a name.
     *
     * Names are looked up in two batched queries rather than per row, so a long
     * timeline does not turn into one query per line.
     *
     * @param \GP247\Shop\Models\ShopOrder $model The order being viewed.
     * @return array<int, array<string, mixed>> History rows plus an `actor` label.
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-003
     */
    private function historyWithActors($model): array
    {
        $rows = $model->history()->orderBy('add_date', 'desc')->get();

        $adminIds = $rows->pluck('admin_id')->filter()->unique()->all();
        $customerIds = $rows->pluck('customer_id')->filter()->unique()->all();

        $admins = $adminIds
            ? \GP247\Core\Models\AdminUser::whereIn('id', $adminIds)->pluck('name', 'id')->all()
            : [];
        $customers = $customerIds
            ? \GP247\Shop\Models\ShopCustomer::whereIn('id', $customerIds)
                ->get(['id', 'first_name', 'last_name'])
                ->pluck('name', 'id')->all()
            : [];

        return $rows->map(function ($row) use ($admins, $customers) {
            $entry = $row->toArray();
            // An admin id wins over a customer id: when both are set the change was made
            // through the admin screens on the customer's behalf.
            $entry['actor'] = $admins[$row->admin_id]
                ?? $customers[$row->customer_id]
                ?? gp247_language_render('admin.order.history_actor_system');

            return $entry;
        })->all();
    }

    /**
     * Store scope handed to the embedded shipping panel (locked there): null when the
     * viewer manages every store's orders, else the viewer's store.
     *
     * @return string|null
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-shop-shipping-shipment-lifecycle
     */
    public function shipmentPanelStoreScope(): ?string
    {
        return $this->showAllStores() ? null : (string) $this->storeId();
    }

    /**
     * The current editing order (store-scoped), or null.
     *
     * @return \GP247\Shop\Models\ShopOrder|null
     */
    private function currentOrder()
    {
        if ($this->editingId === null) {
            return null;
        }

        // WHY: root + multi-store manages every store's orders, so the detail
        // must not be store-scoped there (null skips the store_id filter).
        return AdminOrder::getOrderAdmin($this->editingId, $this->showAllStores() ? null : $this->storeId());
    }

    /**
     * Refuse a STRUCTURE edit when the order is finalised (Done/Refunded/Canceled).
     *
     * Structure = header, line items, fee rows. Changing status (reopening) and
     * recording payments are NOT structure and go through their own actions
     * (ADR shop-admin_order-finalized-lock). Notifies and returns false when locked.
     *
     * @param \GP247\Shop\Models\ShopOrder $order
     * @return bool True when the edit may proceed.
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-order-finalized-lock
     * @aidlc-adr shop-admin_order-finalized-lock
     */
    /**
     * Whether the order being viewed is finalised (for the blade to disable/annotate
     * structural controls). Reads the loaded form status — no extra query.
     *
     * @return bool
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-order-finalized-lock
     * @aidlc-adr shop-admin_order-finalized-lock
     */
    public function orderIsLocked(): bool
    {
        return in_array(
            (int) ($this->form['status'] ?? 0),
            [ShopOrderStatus::DONE, ShopOrderStatus::REFUNDED, ShopOrderStatus::CANCELED],
            true
        );
    }

    private function guardEditable($order): bool
    {
        if ($order !== null && $order->isLocked()) {
            $this->notify('error', gp247_language_render('admin.order.locked_no_edit'));

            return false;
        }

        return true;
    }

    /**
     * Change the order's lines or fees, whole or not at all: goods, lines, totals and history
     * are written in one transaction holding the order's row. When something fails nothing is
     * saved and the admin is told so.
     *
     * @param \Closure $write Returns false when it refused (having told the admin why).
     * @return bool True when the change was saved.
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-order-stock-parity
     * @aidlc-adr compat-foundation_atomic-stock-movement
     */
    private function writeOrder(\Closure $write): bool
    {
        try {
            return (bool) DB::connection(GP247_DB_CONNECTION)->transaction(function () use ($write): bool {
                ShopOrder::lockRow($this->editingId);

                // Someone may have finalised the order since this screen was loaded.
                return $this->guardEditable($this->currentOrder()) && $write();
            });
        } catch (OutOfStockException $e) {
            $this->notify('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);
            $this->notify('error', gp247_language_quickly('admin.order.edit_failed', 'Nothing was saved: the order could not be updated. Please try again.'));
        }

        return false;
    }

    /**
     * Reload the detail sub-state after a mutation.
     *
     * @return void
     */
    private function refreshOrder(): void
    {
        $model = $this->currentOrder();
        if ($model === null) {
            return;
        }

        $this->loadOrderState($model);
        $this->form['status'] = (int) $model->status;
        $this->form['payment_status'] = (int) $model->payment_status;
        $this->form['shipping_status'] = (int) $model->shipping_status;
    }

    // --- Status workflow (parity with AdminOrderController::postOrderUpdate) ---

    /**
     * Change the order status (+ the optional success-finish/unfinish hooks).
     *
     * @param int|string $value New order-status id.
     * @return void
     * @throws \GP247\Core\AdminShell\Domain\AuthorizationException When denied.
     */
    public function changeOrderStatus($value): void
    {
        $this->authorizeAction('update');
        $this->applyStatusChange('status', (int) $value);
    }

    /**
     * Change the shipping status.
     *
     * @param int|string $value New shipping-status id.
     * @return void
     * @throws \GP247\Core\AdminShell\Domain\AuthorizationException When denied.
     */
    public function changeShippingStatus($value): void
    {
        $this->authorizeAction('update');
        $this->applyStatusChange('shipping_status', (int) $value);
    }

    /**
     * Persist a status-column change, log it and refresh.
     *
     * The order-status column delegates to the domain seam
     * ShopOrder::changeStatus() — stock movement around Canceled, history,
     * events and the Done(5) hooks all live THERE so the gateway/API paths get
     * them too (RISK-BIZ-cancel-path-bypass-restock); this component only keeps
     * the presentation: toast on success, reason toast on refusal.
     * payment_status/shipping_status carry no side effects and stay local.
     *
     * @param string $column One of status|payment_status|shipping_status.
     * @param int    $value  New status id.
     * @return void
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-order-cancel-restock
     * @aidlc-adr shop-admin_order-cancel-vs-delete
     */
    private function applyStatusChange(string $column, int $value): void
    {
        $order = $this->currentOrder();
        if ($order === null) {
            return;
        }

        $old = (int) $order->{$column};
        if ($old === $value) {
            return;
        }

        if ($column === 'status' || $column === 'shipping_status') {
            // WHY the seams: the admin API and carrier sync change these columns too and
            // must leave the same history (US-api-admin-write-order-shipping).
            $blockReason = $column === 'status'
                ? $order->changeStatus($value, ['admin_id' => $this->adminId()])
                : $order->changeShippingStatus($value, ['admin_id' => $this->adminId()]);
            if ($blockReason !== null) {
                $this->notify('error', gp247_language_render($blockReason));

                return;
            }
        } else {
            $order->update([$column => $value]);

            $content = 'Change <b>' . $column . "</b> from '" . $old . "' to '" . $value . "'";
            $this->logHistory($content, (int) $order->fresh()->status);
        }

        $this->refreshOrder();
        $this->notify('success', gp247_language_render('action.update_success'));
    }

    /**
     * Append an order-history audit row (admin id from the legacy admin guard).
     *
     * @param string $content     Change description (may contain markup).
     * @param int    $orderStatus Order-status snapshot at the time of the change.
     * @return void
     */
    private function logHistory(string $content, int $orderStatus): void
    {
        (new AdminOrder)->addOrderHistory([
            'order_id' => $this->editingId,
            'content' => $content,
            'admin_id' => $this->adminId(),
            'order_status_id' => $orderStatus,
        ]);
    }

    /**
     * Current admin user id (0 when unavailable, e.g. in tests).
     *
     * @return int|string
     */
    private function adminId()
    {
        if (function_exists('admin') && admin()->user()) {
            return admin()->user()->id;
        }

        return 0;
    }

    // --- Header / totals editing (US-SADM-order-info-edit) ------------------

    /**
     * Persist the editable order-header fields (customer/shipping info, note,
     * payment/shipping method) from the form, logging one history row per
     * changed field — parity with the legacy postOrderUpdate inline edits.
     * Email is read-only by design and never written.
     *
     * @return void
     * @throws \GP247\Core\AdminShell\Domain\AuthorizationException When denied.
     * @throws \Illuminate\Validation\ValidationException When a field is invalid.
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-order-info-edit
     */
    public function saveOrderInfo(): void
    {
        $this->authorizeAction('update');

        $order = $this->currentOrder();
        if ($order === null) {
            return;
        }
        // Finalised orders are immutable in structure (ADR shop-admin_order-finalized-lock).
        if (!$this->guardEditable($order)) {
            return;
        }

        // WHY: required set is first_name/phone/address1/country only — the
        // legacy screen required all six inline fields, but a whole-form save
        // must not force values into company/last_name that are legitimately
        // empty on existing orders (deliberate deviation, see the ADR).
        //
        // The detail form now hides a customer field when its admin config
        // toggle is off (parity with the create-order screen, order-detail.blade.php).
        // A field the UI hides must not stay hard-required here, or an order
        // placed under a leaner config could never be saved. So phone/address1/
        // country keep their required rule only while their toggle shows them,
        // and drop to a lenient nullable rule when hidden — mirroring how
        // AdminOrderController::postCreate() gates the same fields by config.
        $this->validate([
            'form.first_name' => 'required|string|max:100',
            'form.last_name' => 'nullable|string|max:100',
            'form.phone' => gp247_config_admin('customer_phone') ? 'required|string|max:20' : 'nullable|string|max:20',
            'form.company' => 'nullable|string|max:100',
            // City/district are nullable on a whole-form save: an order placed
            // before these were enabled must not be forced to backfill them.
            'form.city' => 'nullable|string|max:100',
            'form.district' => 'nullable|string|max:100',
            'form.ward' => 'nullable|string|max:100',
            'form.address1' => gp247_config_admin('customer_address1') ? 'required|string|max:100' : 'nullable|string|max:100',
            // address2/3 and postcode are additional, always-optional parts of
            // the snapshot the admin may correct (QĐ-6).
            'form.address2' => 'nullable|string|max:100',
            'form.address3' => 'nullable|string|max:100',
            'form.postcode' => 'nullable|string|max:20',
            'form.country' => gp247_config_admin('customer_country') ? 'required|string|max:10' : 'nullable|string|max:10',
            'form.comment' => 'nullable|string|max:300',
            'form.payment_method' => 'nullable|string|max:100',
            'form.shipping_method' => 'nullable|string|max:100',
        ]);

        $clean = gp247_text_plain($this->form);

        // Address plugin of the order's country (when one serves it): its names replace the
        // typed ones and its codes are stored with the order; a value outside its list is
        // reported on its field.
        // WHY only when touched: an order placed before the plugin (or with free text) must
        // stay editable — changing its comment must neither rewrite nor refuse its address.
        $addressTouched = $this->addressTouched($order, $clean);
        $addressMeta = $order->address_meta;
        if ($addressTouched) {
            $addressResolution = $this->resolveOrderAddress($clean);
            if (!$addressResolution->passes()) {
                foreach ($addressResolution->errors as $field => $message) {
                    $this->addError('form.' . $field, $message);
                }

                return;
            }
            $clean = array_merge($clean, $addressResolution->values);
            $addressMeta = $addressResolution->meta;
        }

        $changes = [];
        foreach (self::HEADER_FIELDS as $field) {
            $new = (string) ($clean[$field] ?? '');
            if ($new !== (string) ($order->{$field} ?? '')) {
                $changes[$field] = $new;
            }
        }
        // WHY outside HEADER_FIELDS: the codes are derived from the address above, never
        // typed, so they are written with it (one UPDATE) but not listed in the order history.
        $write = $changes;
        if ($addressTouched && $addressMeta != $order->address_meta && \GP247\Shop\Address\AddressService::make()->storesMeta()) {
            $write['address_meta'] = $addressMeta;
        }
        $this->addressCodes = [];

        if ($write === []) {
            $this->notify('success', gp247_language_render('action.update_success'));

            return;
        }

        $old = $order->only(array_keys($changes));
        $order->update($write);

        $status = (int) $order->fresh()->status;
        foreach ($changes as $field => $new) {
            // WHY: history renders raw HTML — escape the admin-supplied values.
            $content = 'Change <b>' . $field . "</b> from '" . e((string) ($old[$field] ?? ''))
                . "' to '" . e($new) . "'";
            $this->logHistory($content, $status);
        }

        $this->refreshOrder();
        $this->notify('success', gp247_language_render('action.update_success'));
    }

    /**
     * Checks the address of the edit form against the address plugin of its country.
     *
     * @param array<string, mixed> $clean Cleaned form values.
     * @return \GP247\Shop\Address\Data\AddressResolution
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-address-city-district
     * @aidlc-story US-shop-address-server-normalize
     */
    private function resolveOrderAddress(array $clean): \GP247\Shop\Address\Data\AddressResolution
    {
        $input = $clean;
        foreach ($this->addressCodes as $field => $code) {
            if (is_string($field) && is_scalar($code)) {
                $input[$field . '_code'] = (string) $code;
            }
        }
        $storeId = session('adminStoreId');
        $country = (string) ($clean['country'] ?? '');

        return \GP247\Shop\Address\AddressService::make()->normalize(
            $storeId === null ? null : (string) $storeId,
            $country !== '' ? $country : null,
            $input,
            \GP247\Shop\Address\AddressForm::CONTEXT_ADMIN_ORDER
        );
    }

    /**
     * @param \GP247\Shop\Models\ShopOrder $order Order being edited.
     * @param array<string, mixed>          $clean Cleaned form values.
     * @return bool True when an address field differs from the order, or a code was picked.
     */
    private function addressTouched($order, array $clean): bool
    {
        if ($this->addressCodes !== []) {
            return true;
        }
        foreach (\GP247\Shop\Address\AddressForm::FIELD_ORDER as $field) {
            if ((string) ($clean[$field] ?? '') !== (string) ($order->{$field} ?? '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Map each editable order-header field to its localized label, REUSING the
     * existing customer.* and order.* language keys already shown on the form — no
     * new keys are invented. Used to name fields in validation messages so the
     * user sees e.g. "Address" instead of the raw "form.address1" path.
     *
     * @return array<string, string>
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-order-info-edit
     */
    private function attributeLabels(): array
    {
        return [
            'form.first_name' => $this->label('customer.first_name'),
            'form.last_name' => $this->label('customer.last_name'),
            'form.phone' => $this->label('customer.phone'),
            'form.company' => $this->label('customer.company'),
            'form.city' => $this->label('customer.city'),
            'form.district' => $this->label('customer.district'),
            'form.ward' => $this->label('customer.ward'),
            'form.address1' => $this->label('customer.address1'),
            'form.address2' => $this->label('customer.address2'),
            'form.address3' => $this->label('customer.address3'),
            'form.postcode' => $this->label('customer.postcode'),
            'form.country' => $this->label('customer.country'),
            'form.comment' => $this->label('order.note'),
            'form.payment_method' => $this->label('order.payment_method'),
            'form.shipping_method' => $this->label('order.shipping_method'),
        ];
    }

    /**
     * Render an order field label as PLAIN TEXT for use as a validator attribute.
     *
     * WHY: some language strings embed presentational markup for the form label,
     * which would leak as raw HTML into the validation message. Strip tags/entities
     * so the message reads the clean field name only. The keys are unchanged (existing i18n).
     *
     * @param string $key Language key (e.g. 'customer.address1').
     * @return string Tag-free, trimmed label.
     */
    private function label(string $key): string
    {
        $rendered = (string) gp247_language_render($key);

        return trim(strip_tags(html_entity_decode($rendered, ENT_QUOTES)));
    }

    /**
     * Friendly attribute names for every rule (Livewire hook). Makes messages of
     * rules we do not override in messages() (max/string/…) show the localized
     * field name instead of the raw "form.*" path.
     *
     * @return array<string, string>
     */
    public function validationAttributes(): array
    {
        return $this->attributeLabels();
    }

    /**
     * Localized validator messages, built from the shared validation.* language keys
     * (parity with ProductManager). Every rule used by saveOrderInfo() is routed
     * through gp247_language_render so it reads the DB translation (falling back to
     * the framework message) — otherwise non-required rules would bypass the DB and
     * always render in English. Rule-specific placeholders (:max) are left for the
     * framework's replacers to fill after :attribute is substituted here.
     *
     * @return array<string, string>
     */
    protected function messages(): array
    {
        // Rules referenced by saveOrderInfo() that carry a user-facing message.
        $rules = ['required', 'string', 'max'];
        $messages = [];
        foreach ($this->attributeLabels() as $field => $label) {
            foreach ($rules as $rule) {
                $messages[$field . '.' . $rule] = gp247_language_render('validation.' . $rule, ['attribute' => $label]);
            }
        }

        return $messages;
    }

    /**
     * Update one editable shop_order_total row (shipping/discount/other_fee/
     * received) and re-sum the order total/balance via the legacy domain method.
     * The row must belong to the order being edited — the legacy postOrderUpdate
     * accepted any pk (IDOR), this action scopes it. Raw signed values are kept
     * (discount/received are stored negative, "(-)" hint in the UI — D2).
     *
     * @param int|string $rowId shop_order_total row id.
     * @param mixed      $value New raw value (numeric, may be negative).
     * @return void
     * @throws \GP247\Core\AdminShell\Domain\AuthorizationException When denied.
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-order-info-edit
     */
    public function updateTotalRow($rowId, $value): void
    {
        $this->authorizeAction('update');

        if ($this->editingId === null) {
            return;
        }
        // Finalised orders are immutable in structure (fee rows included).
        if (!$this->guardEditable($this->currentOrder())) {
            return;
        }

        $row = AdminOrder::getRowOrderTotal($rowId);
        if ($row === null
            || (string) $row->order_id !== (string) $this->editingId
            || !in_array((string) $row->code, self::EDITABLE_TOTAL_CODES, true)
        ) {
            $this->notify('error', gp247_language_render('admin.display.data_not_found_detail', ['msg' => '#' . $rowId]));

            return;
        }

        if (!is_numeric($value)) {
            $this->notify('error', gp247_language_render('validation.numeric', [
                'attribute' => gp247_language_render('order.totals.' . $row->code),
            ]));

            return;
        }

        // Money rows hold MAGNITUDES — the sign belongs to the formula, not the data
        // (ADR shop-admin_money-sign-convention D1). A negative discount used to be the
        // documented way to enter one; it now means the opposite of what the admin
        // intends, so refuse it instead of storing a value the totals will misread.
        if ((float) $value < 0) {
            $this->notify('error', gp247_language_render('validation.min.numeric', [
                'attribute' => gp247_language_render('order.totals.' . $row->code),
                'min' => 0,
            ]));

            return;
        }

        $old = (float) $row->value;
        $new = (float) $value;
        if ($old === $new) {
            return;
        }

        $order = $this->currentOrder();
        // WHY refuse: the total used to be capped silently while the history kept the typed number.
        if ((string) $row->code === 'discount' && $order !== null && round($new - (float) $order->subtotal, 2) > 0) {
            $this->notify('error', gp247_language_render('order.discount_over_goods', [
                'max' => gp247_currency_render_symbol((float) $order->subtotal, (string) $order->currency),
            ]));

            return;
        }
        $saved = $this->writeOrder(function () use ($row, $order, $old, $new): bool {
            AdminOrder::updateRowOrderTotal([
                'id' => $row->id,
                'code' => $row->code,
                'value' => $new,
                'text' => gp247_currency_render_symbol($new, (string) ($order->currency ?? '')),
            ]);

            $this->logHistory(
                'Change <b>' . $row->code . "</b> from '" . $old . "' to '" . $new . "'",
                (int) ($order->status ?? 0),
            );

            return true;
        });
        if (!$saved) {
            return;
        }

        $this->refreshOrder();
        $this->notify('success', gp247_language_render('action.update_success'));
    }

    /**
     * Record money collected on the order.
     *
     * Note what changed with the payment ledger: this is no longer "set the received
     * figure" but "record a payment of this amount". The distinction matters — a
     * customer paying twice produces two rows with two dates, which is what makes
     * cash-flow reporting by payment date, and partial refunds, possible at all
     * (ADR shop_order-payment-ledger).
     *
     * @param mixed       $value  Amount collected (numeric, > 0).
     * @param string|null $paidAt Date the money moved (Y-m-d or datetime); defaults to now.
     * @param string|null $method Payment method label; defaults to the order's own.
     * @return void
     * @throws \GP247\Core\AdminShell\Domain\AuthorizationException When denied.
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-order-payment-ledger
     * @aidlc-adr shop_order-payment-ledger
     */
    public function recordPayment($value, ?string $paidAt = null, ?string $method = null): void
    {
        $this->authorizeAction('update');

        if ($this->editingId === null) {
            return;
        }

        $label = gp247_language_render('order.totals.received');

        if (!is_numeric($value)) {
            $this->notify('error', gp247_language_render('validation.numeric', ['attribute' => $label]));

            return;
        }

        // Money is a magnitude here as everywhere else; a refund is its own action, not
        // a negative payment (ADR shop-admin_money-sign-convention D1).
        $amount = (float) $value;
        if ($amount <= 0) {
            $this->notify('error', gp247_language_render('validation.min.numeric', [
                'attribute' => $label,
                'min' => 0,
            ]));

            return;
        }

        $order = $this->currentOrder();
        if ($order === null) {
            return;
        }

        if ($this->periodIsClosed($paidAt, (string) $order->store_id)) {
            return;
        }

        $movement = $order->recordPayment(
            $amount,
            $method ?: ($order->payment_method ?: null),
            null,
            $paidAt ?: null,
            null,
            $this->adminId() ?: null
        );

        if ($movement === null) {
            return;
        }

        $this->logHistory(
            'Payment recorded: ' . $amount . ' (' . ($movement->paid_at ?? '') . ')',
            (int) ($order->status ?? 0),
        );

        $this->refreshOrder();
        $this->notify('success', gp247_language_render('action.update_success'));
    }

    /**
     * Record money given back to the customer.
     *
     * @param mixed       $value  Amount refunded (numeric, > 0).
     * @param string|null $paidAt
     * @param string|null $method
     * @return void
     * @throws \GP247\Core\AdminShell\Domain\AuthorizationException When denied.
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-order-payment-ledger
     */
    public function recordRefund($value, ?string $paidAt = null, ?string $method = null): void
    {
        $this->authorizeAction('update');

        if ($this->editingId === null) {
            return;
        }

        $label = gp247_language_render('order.totals.received');

        if (!is_numeric($value) || (float) $value <= 0) {
            $this->notify('error', gp247_language_render('validation.numeric', ['attribute' => $label]));

            return;
        }

        $order = $this->currentOrder();
        if ($order === null) {
            return;
        }

        if ($this->periodIsClosed($paidAt, (string) $order->store_id)) {
            return;
        }

        // WHY only here: a gateway or a carrier reports money that has already moved, so it is
        // always recorded; what a person types is checked against what the order holds.
        $movement = DB::connection(GP247_DB_CONNECTION)->transaction(function () use ($order, $value, $paidAt, $method) {
            ShopOrder::lockRow($order->id);
            $held = ShopOrderTransaction::netReceived($order->id);
            if ((float) $value > round($held, 2) + 0.001) {
                $this->notify('error', str_replace(':amount', gp247_currency_render_symbol(max(0, $held), (string) $order->currency), gp247_language_quickly(
                    'admin.order.refund_over_received',
                    'The refund cannot exceed what this order has received (:amount).'
                )));

                return null;
            }

            return $order->recordRefund(
                (float) $value,
                $method ?: ($order->payment_method ?: null),
                null,
                $paidAt ?: null,
                null,
                $this->adminId() ?: null
            );
        });

        if ($movement === null) {
            return;
        }

        $this->logHistory(
            'Refund recorded: ' . (float) $value . ' (' . ($movement->paid_at ?? '') . ')',
            (int) ($order->status ?? 0),
        );

        $this->refreshOrder();
        $this->notify('success', gp247_language_render('action.update_success'));
    }

    /**
     * Create a core payment request for this order and open it: `balance` collects what
     * is still due (the payment link is issued right away), `refund` gives the order's
     * money back to the customer. Needs the order write permission AND the payment
     * request screen's write permission.
     *
     * @param string $kind balance | refund
     * @return void
     * @throws \GP247\Core\AdminShell\Domain\AuthorizationException When denied.
     *
     * @aidlc-story US-SADM-order-payment-request-balance
     * @aidlc-story US-SADM-order-payment-request-refund
     */
    public function createPaymentRequest(string $kind): void
    {
        $this->authorizeAction('update');
        $order = $this->currentOrder();
        if ($order === null || !$this->canCreatePaymentRequest($kind)) {
            return;
        }

        $service = app(\GP247\Shop\Payment\PaymentRequestService::class);
        $isBalance = $kind === 'balance';
        try {
            $request = $service->create([
                'direction' => $isBalance ? 'in' : 'out',
                'purpose' => $isBalance ? \GP247\Shop\Payment\OrderBalancePurpose::KEY : \GP247\Shop\Payment\OrderRefundPurpose::KEY,
                'amount' => $isBalance ? $this->orderDue($order) : (float) $order->received,
                'currency' => (string) $order->currency,
                'subject_type' => \GP247\Shop\Payment\OrderPurpose::SUBJECT_TYPE,
                'subject_id' => (string) $order->id,
                'store_id' => (string) $order->store_id,
                'party_name' => trim((string) $order->first_name . ' ' . (string) $order->last_name) ?: null,
                'party_email' => $order->email ?: null,
                'party_phone' => $order->phone ?: null,
                'description' => gp247_language_render($isBalance ? 'admin.order.payment_request_desc_balance' : 'admin.order.payment_request_desc_refund', ['id' => $order->id]),
                'expires_at' => $isBalance ? now()->addDays(7)->format('Y-m-d') : null,
                'created_by' => (string) $this->adminId() ?: null,
            ]);
            if ($isBalance && Route::has(\GP247\Shop\Payment\PaymentRequestService::PAY_ROUTE)) {
                $service->issuePublicLink($request);
            }
        } catch (\InvalidArgumentException | \DomainException $e) {
            $this->notify('error', $e->getMessage());

            return;
        }

        $this->logHistory('Payment request #' . $request->id . ' created (' . $request->purpose . ', ' . $request->amount . ' ' . $request->currency . ')', (int) ($order->status ?? 0));
        $this->redirect(route('admin.payment_request.edit', ['id' => $request->id]));
    }

    /**
     * Whether the current admin may create a payment request of this kind for the open
     * order, and whether the order has money for it (due for `balance`, received for `refund`).
     *
     * @param string $kind balance | refund
     * @return bool
     */
    public function canCreatePaymentRequest(string $kind): bool
    {
        if (!in_array($kind, ['balance', 'refund'], true)
            || !class_exists(\GP247\Shop\Payment\PaymentRequestService::class)
            || !\GP247\Shop\Payment\PaymentRequestService::ready()
            || !Route::has('admin.payment_request.edit')) {
            return false;
        }
        $purpose = $kind === 'balance' ? \GP247\Shop\Payment\OrderBalancePurpose::KEY : \GP247\Shop\Payment\OrderRefundPurpose::KEY;
        if (!app(\GP247\Shop\Payment\PurposeRegistry::class)->isAvailable($purpose)) {
            return false;
        }
        $user = app(\GP247\Core\AdminShell\Domain\AdminUserContract::class);
        $prefix = defined('GP247_ADMIN_PREFIX') ? GP247_ADMIN_PREFIX : 'gp247_admin';
        if (!$user->isAdministrator() && !$user->canAccessUrl($prefix . '/payment_request', 'POST')) {
            return false;
        }
        $order = $this->currentOrder();
        if ($order === null) {
            return false;
        }

        return $kind === 'balance' ? $this->orderDue($order) > 0 : (float) $order->received > 0;
    }

    /**
     * Payment requests raised for the open order, newest first.
     *
     * @return \Illuminate\Support\Collection<int, \GP247\Shop\Payment\Models\PaymentRequest>
     */
    public function orderPaymentRequests(): \Illuminate\Support\Collection
    {
        if ($this->editingId === null
            || !class_exists(\GP247\Shop\Payment\PaymentRequestService::class)
            || !\GP247\Shop\Payment\PaymentRequestService::ready()) {
            return collect();
        }
        try {
            return \GP247\Shop\Payment\Models\PaymentRequest::where('subject_type', \GP247\Shop\Payment\OrderPurpose::SUBJECT_TYPE)
                ->where('subject_id', (string) $this->editingId)
                ->orderByDesc('id')
                ->limit(20)
                ->get();
        } catch (\Throwable $e) {
            return collect(); // core not upgraded yet (no payment_request table)
        }
    }

    /**
     * @param \GP247\Shop\Models\ShopOrder $order
     * @return float What is still due on the order.
     */
    private function orderDue($order): float
    {
        return max(0.0, round((float) $order->total - (float) $order->received, 3));
    }

    /**
     * Refuse to move money into an accounting period the books are closed on.
     *
     * WHY function_exists and not a dependency: period closing belongs to the InOut
     * accounting plugin, which core must not require — a shop without it simply has no
     * closed periods. The same soft-dependency shape core already uses for
     * gp247_order_success_finish() and the multi-store checks.
     *
     * WHY only here and not inside ShopOrder::recordPayment(): this guards a person
     * typing into a screen. A gateway callback reports money that has ALREADY moved —
     * refusing to record it would not un-take the customer's money, it would just leave
     * the books missing a payment that exists.
     *
     * @param string|null $paidAt  Date the money moved; today when omitted.
     * @param string      $storeId Store of the ORDER: the root admin records money for every
     *                             store, and each store closes its own books.
     * @return bool True when the entry was refused (and the admin told why).
     *
     * @aidlc-unit shop-admin
     * @aidlc-adr shop_order-payment-ledger
     */
    private function periodIsClosed(?string $paidAt, string $storeId): bool
    {
        if (!function_exists('inout_check_period_closed')) {
            return false;
        }

        $date = $paidAt ?: date('Y-m-d');

        if (!inout_check_period_closed($storeId, $date)) {
            return false;
        }

        $this->notify('error', gp247_language_render('Plugins/InOut::lang.period_closed_error'));

        return true;
    }

    /**
     * The order's payment history, newest first, for the detail screen.
     *
     * @return array<int, array<string, mixed>>
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-order-payment-ledger
     */
    public function paymentHistory(): array
    {
        if ($this->editingId === null) {
            return [];
        }

        return ShopOrderTransaction::where('order_id', $this->editingId)
            ->orderBy('paid_at', 'desc')
            ->get()
            ->map(fn ($row) => [
                'id' => (string) $row->id,
                'type' => (string) $row->type,
                'amount' => (float) $row->amount,
                'method' => (string) ($row->method ?? ''),
                'gateway_transaction_id' => (string) ($row->gateway_transaction_id ?? ''),
                'paid_at' => $row->paid_at ? $row->paid_at->format('Y-m-d H:i') : '',
                'note' => (string) ($row->note ?? ''),
            ])
            ->all();
    }

    // --- Invoice / email (reuse existing helpers) --------------------------

    /**
     * Re-run the order-success email side effect (config-gated helper; no-op when
     * email is disabled). Reused verbatim from the shop helper layer.
     *
     * @return void
     * @throws \GP247\Core\AdminShell\Domain\AuthorizationException When denied.
     */
    public function resendEmail(): void
    {
        $this->authorizeAction('update');

        if ($this->editingId === null) {
            return;
        }

        // WHY: mirror the guard inside gp247_order_process_after_success() so the
        // toast tells the truth. That helper silently sends nothing when the master
        // mail switch is off or no order-success recipient is enabled, yet this
        // action previously always reported success — misleading the admin (see the
        // "Send mail" tab in Shop configuration).
        if (!gp247_config('email_action_mode')) {
            $this->notify('warning', gp247_language_render('admin.shop.order_email_off'));

            return;
        }
        if (!gp247_config('order_success_to_admin') && !gp247_config('order_success_to_customer')) {
            $this->notify('warning', gp247_language_render('admin.shop.order_email_none_enabled'));

            return;
        }

        if (function_exists('gp247_order_process_after_success')) {
            gp247_order_process_after_success($this->editingId);
        }
        $this->notify('success', gp247_language_render('admin.shop.order_email_resent'));
    }

    /**
     * Printable-invoice URL — reuses the legacy invoice route (no new view).
     *
     * @return string
     */
    public function invoiceUrl(): string
    {
        if ($this->editingId !== null && Route::has('admin_order.invoice')) {
            // WHY: AdminOrderController::invoice() reads request('order_id'), not 'id'.
            return route('admin_order.invoice', ['order_id' => $this->editingId]);
        }

        return '#';
    }

    // --- ResourcePanel contract (order create/update is action-based) -------

    /**
     * Validation rules — none for the generic form; status/items use actions.
     *
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [];
    }

    /**
     * No-op: the order header is not saved via the generic form (status and line
     * items are mutated through dedicated, individually-logged actions).
     *
     * @param array<string, mixed> $data
     * @return void
     */
    protected function persist(array $data): void
    {
        // No-op — see changeOrderStatus()/saveItem().
    }

    /**
     * Delete an order, refusing outright when money has been recorded against it.
     *
     * WHY override delete() rather than deleteModel(): the base ResourcePanel shows a
     * success notice as soon as deleteModel() returns, so a delete the model guard
     * silently refused would still read as "deleted" — the admin would walk away
     * believing the order is gone. Intercepting here reports the reason and skips the
     * success path; ShopOrder::deleting stays the backstop for every other caller.
     *
     * @param int|string $id
     * @return void
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-order-delete-money-guard
     * @aidlc-adr shop-admin_order-delete-money-guard
     */
    public function delete($id): void
    {
        $this->authorizeAction('delete');

        $model = $this->baseQuery()->find($id);
        if ($model !== null && ($reason = $model->deleteBlockReason()) !== null) {
            $this->notify('error', gp247_language_render('admin.order.delete_blocked_' . $reason));

            return;
        }

        parent::delete($id);
    }

    /**
     * Delete an order (ShopOrder::boot cascades details/totals/history + stock).
     *
     * @param int|string $id
     * @return void
     */
    protected function deleteModel($id): void
    {
        $model = $this->baseQuery()->find($id);
        if ($model !== null) {
            $model->delete();
        }
    }

    // --- View option helpers ------------------------------------------------

    /**
     * @return array<int|string, string> Order-status options (id => name).
     */
    public function orderStatusOptions(): array
    {
        return (array) ShopOrderStatus::getIdAll();
    }

    /**
     * @return array<int|string, string> Payment-status options (id => name).
     */
    public function paymentStatusOptions(): array
    {
        return (array) ShopPaymentStatus::getIdAll();
    }

    /**
     * @return array<int|string, string> Shipping-status options (id => name).
     */
    public function shippingStatusOptions(): array
    {
        return (array) ShopShippingStatus::getIdAll();
    }

    /**
     * Country options (code => name) for the read-only address display.
     *
     * @return array<string, string>
     */
    public function countryOptions(): array
    {
        return (array) (new AdminCountry())->getCodeAll();
    }

    /**
     * Payment-extension options (id => label) for the header edit form — the
     * same source the legacy detail screen used (active:false so the method an
     * old order was placed with still resolves).
     *
     * @return array<string, string>
     */
    public function paymentMethodOptions(): array
    {
        return $this->extensionOptions('payment');
    }

    /**
     * Shipping-extension options (id => label) for the header edit form.
     *
     * @return array<string, string>
     */
    public function shippingMethodOptions(): array
    {
        return $this->extensionOptions('shipping');
    }

    /**
     * Extension list of a group as select options (id => rendered label).
     *
     * @param string $code Extension group code (payment|shipping).
     * @return array<string, string>
     */
    private function extensionOptions(string $code): array
    {
        $options = [];
        foreach (gp247_extension_get_via_code(code: $code, active: false) as $key => $value) {
            $options[$key] = (string) gp247_language_render($value->detail);
        }

        return $options;
    }

    /**
     * Map a legacy order-status style to a <x-gp247::badge> colour.
     *
     * @param int|string $statusId Order-status id.
     * @return string Badge colour token.
     */
    public function statusBadgeColor($statusId): string
    {
        $map = [
            '1' => 'blue',   // new (info)
            '2' => 'blue',   // processing (primary)
            '3' => 'amber',  // hold (warning)
            '4' => 'red',    // canceled (danger)
            '5' => 'green',  // done (success)
            '6' => 'gray',   // failed (default)
        ];

        return $map[(string) $statusId] ?? 'gray';
    }
}
