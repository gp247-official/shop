<?php
namespace GP247\Shop\Admin\Controllers;

use GP247\Core\Controllers\RootAdminController;
use GP247\Core\Models\AdminStore;
use GP247\Shop\Exceptions\OutOfStockException;
use GP247\Shop\Models\ShopAttributeGroup;
use GP247\Core\Models\AdminCountry;
use GP247\Shop\Models\ShopCurrency;
use GP247\Shop\Models\ShopOrderDetail;
use GP247\Shop\Models\ShopOrderStatus;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Models\ShopProductAttribute;
use GP247\Shop\Models\ShopPaymentStatus;
use GP247\Shop\Models\ShopShippingStatus;
use GP247\Shop\Admin\Models\AdminCustomer;
use GP247\Shop\Admin\Models\AdminOrder;
use GP247\Shop\Models\ShopOrderTotal;
use GP247\Shop\Models\ShopTax;
use Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminOrderController extends RootAdminController
{
    public $statusPayment;
    public $statusOrder;
    public $statusShipping;
    public $statusOrderMap;
    public $statusShippingMap;
    public $statusPaymentMap;
    public $currency;
    public $country;
    public $countryMap;

    public function __construct()
    {
        parent::__construct();
        $this->statusOrder    = ShopOrderStatus::getIdAll();
        $this->currency       = ShopCurrency::getListActive();
        $this->country        = AdminCountry::getCodeAll();
        $this->statusPayment  = ShopPaymentStatus::getIdAll();
        $this->statusShipping = ShopShippingStatus::getIdAll();
    }

    /**
     * Resolve the admin store scope for the order screens: [scopeStore, showAll].
     * showAll is true only for the root admin under an active multi-store plugin
     * (session store = root) — parity with OrderManager::showAllStores(). A store-scoped
     * session (session store != root) is locked to that store.
     *
     * @param bool $multiStore Whether a multi-store/multi-vendor plugin is active.
     * @return array{0:int|string,1:bool} [scope store id, show-all-stores]
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-admin-order-store-scope
     */
    private function adminScopeStore(bool $multiStore): array
    {
        $root = defined('GP247_STORE_ID_ROOT') ? GP247_STORE_ID_ROOT : 1;
        $scopeStore = session('adminStoreId', $root);
        $showAll = $multiStore && (string) $scopeStore === (string) $root;

        return [$scopeStore, $showAll];
    }

    /**
     * Form create new item in admin
     * @return [type] [description]
     */
    public function create()
    {
        $data = [
            'title'             => gp247_language_render('admin.order.add_new_title'),
            'subTitle'          => '',
            'title_description' => gp247_language_render('admin.order.add_new_des'),
            'icon'              => 'fa fa-plus',
        ];
        $paymentMethod = [];
        $shippingMethod = [];
        $paymentMethodTmp = gp247_extension_get_via_code(code: 'payment', active: false);
        foreach ($paymentMethodTmp as $key => $value) {
            $paymentMethod[$key] = gp247_language_render($value->detail);
        }
        $shippingMethodTmp = gp247_extension_get_via_code(code: 'shipping', active: false);
        foreach ($shippingMethodTmp as $key => $value) {
            $shippingMethod[$key] = gp247_language_render($value->detail);
        }
        $orderStatus            = $this->statusOrder;
        $currencies             = $this->currency;
        $countries              = $this->country;
        $currenciesRate         = json_encode(ShopCurrency::getListRate());
        $users                  = AdminCustomer::getListAll();
        // WHY: products are now fetched on demand via the searchable picker
        // (admin_order.product_search), so the full catalog is no longer dumped
        // into the page — keeps the create screen light on large catalogs.
        $multiStore             = gp247_store_check_multi_partner_installed() || gp247_store_check_multi_store_installed();
        $data['users']          = $users;
        $data['currencies']     = $currencies;
        $data['countries']      = $countries;
        $data['orderStatus']    = $orderStatus;
        $data['currenciesRate'] = $currenciesRate;
        $data['paymentMethod']  = $paymentMethod;
        $data['shippingMethod'] = $shippingMethod;
        $data['multiStore']     = $multiStore;
        // WHY store-scope: the create screen must honour the admin store context like the
        // order LIST does (OrderManager::showAllStores) — a store-scoped admin (session
        // store != root) may only create orders for their own store, so lock the picker to
        // it; the root admin (session = root) still chooses among all stores.
        $storeTitles            = AdminStore::getListTitle();
        [$scopeStore, $showAll] = $this->adminScopeStore($multiStore);
        $data['storeList']      = $multiStore
            ? ($showAll ? $storeTitles : array_intersect_key($storeTitles, [(string) $scopeStore => true]))
            : [];
        // Show the store picker only for the ROOT admin: a store-scoped admin is locked
        // to their own store (forced server-side on post), so the "which store" chrome is
        // redundant and hidden (US-admin-shell-store-scope-ui-root-only). store_id is still
        // resolved from the session for them in postCreate().
        $data['showStorePicker'] = $multiStore && $showAll;
        $data['oldLines'] = $this->oldLines();

        return view('gp247-shop-admin::order-create')
            ->with($data);
    }

    /**
     * Post create new item in admin
     * @return [type] [description]
     */
    public function postCreate()
    {
        $data = request()->all();
        $validate = [
            'first_name'      => config('validation.customer.first_name', 'required|string|max:100'),
            'email'           => gp247_config_admin('customer_email')
                ? (gp247_config_admin('customer_email_required') ? 'required|string|email|max:255' : 'nullable|string|email|max:255')
                : 'sometimes',
            'exchange_rate'   => 'required',
            'currency'        => 'required',
            'status'          => ['required', 'integer', Rule::in(array_map('intval', array_keys(ShopOrderStatus::getIdAll())))],
            // Money inputs are MAGNITUDES: never negative, whatever their role in the
            // formula (ADR shop-admin_money-sign-convention D1). Rejecting at the gate
            // beats normalising silently — an admin who types "-20" into Discount meant
            // something, and should be told rather than have it reinterpreted.
            'shipping'        => 'nullable|numeric|min:0',
            'discount'        => 'nullable|numeric|min:0',
            'received'        => 'nullable|numeric|min:0',
            'products'              => 'required|array|min:1',
            'products.*.product_id' => 'required|string',
            'products.*.qty'        => 'required|' . gp247_qty_rule() . '|gt:0',
            'products.*.price'      => 'nullable|numeric|min:0',
            'products.*.tax'        => 'nullable|numeric|min:0|max:' . ShopTax::MAX_VALUE,
        ];
        if (gp247_config('use_payment')) {
            $validate['payment_method'] = 'required';
        }
        if (gp247_config('use_shipping')) {
            $validate['shipping_method'] = 'required';
        }
        // store_id is required from the form ONLY for the root admin, who picks it. A
        // store-scoped admin has no picker (chrome hidden) and their store_id is forced
        // from the session below, so requiring it from the (absent) form would wrongly
        // block their submit (US-admin-shell-store-scope-ui-root-only).
        $multiStoreValidate = gp247_store_check_multi_partner_installed() || gp247_store_check_multi_store_installed();
        if ($multiStoreValidate) {
            [, $showAllValidate] = $this->adminScopeStore($multiStoreValidate);
            if ($showAllValidate) {
                $validate['store_id'] = 'required|string';
            }
        }
        if (gp247_config_admin('customer_lastname')) {
            if (gp247_config_admin('customer_lastname_required')) {
                $validate['last_name'] = config('validation.customer.last_name_required', 'required|string|max:100');
            } else {
                $validate['last_name'] = config('validation.customer.last_name_null', 'nullable|string|max:100');
            }
        }
        // Address fields: shown / required / rules come from the one resolver every address
        // form shares (AddressForm), read for the store this admin works in — the ward is
        // validated like the others and the country must be one of the shop's.
        $adminStoreId = session('adminStoreId');
        $addressSet = \GP247\Shop\Address\AddressForm::make()->resolve(
            $adminStoreId === null ? null : (string) $adminStoreId,
            isset($data['country']) && is_string($data['country']) ? $data['country'] : null,
            \GP247\Shop\Address\AddressForm::CONTEXT_ADMIN_ORDER
        );
        $validate = array_merge($validate, $addressSet->rulesFor(['city', 'district', 'ward', 'address1', 'address2', 'address3']));
        if (gp247_config_admin('customer_phone')) {
            if (gp247_config_admin('customer_phone_required')) {
                $validate['phone'] = config('validation.customer.phone_required', 'required|regex:/^0[^0][0-9\-]{6,12}$/');
            } else {
                $validate['phone'] = config('validation.customer.phone_null', 'nullable|regex:/^0[^0][0-9\-]{6,12}$/');
            }
        }
        $validate = array_merge($validate, $addressSet->rulesFor(['country', 'postcode']));
        if (gp247_config_admin('customer_company')) {
            if (gp247_config_admin('customer_company_required')) {
                $validate['company'] = config('validation.customer.company_required', 'required|string|max:100');
            } else {
                $validate['company'] = config('validation.customer.company_null', 'nullable|string|max:100');
            }
        }
        $messages = [
            'last_name.required'       => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('cart.last_name')]),
            'first_name.required'      => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('cart.first_name')]),
            'email.required'           => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('cart.email')]),
            'city.required'            => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('cart.city')]),
            'district.required'        => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('cart.district')]),
            'address1.required'        => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('cart.address1')]),
            'address2.required'        => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('cart.address2')]),
            'address3.required'        => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('cart.address3')]),
            'phone.required'           => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('cart.phone')]),
            'country.required'         => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('cart.country')]),
            'postcode.required'        => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('cart.postcode')]),
            'company.required'         => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('cart.company')]),
            'sex.required'             => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('cart.sex')]),
            'birthday.required'        => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('cart.birthday')]),
            'email.email'              => gp247_language_render('validation.email', ['attribute'=> gp247_language_render('cart.email')]),
            'phone.regex'              => gp247_language_render('customer.phone_regex'),
            'postcode.min'             => gp247_language_render('validation.min', ['attribute'=> gp247_language_render('cart.postcode')]),
            'country.min'              => gp247_language_render('validation.min', ['attribute'=> gp247_language_render('cart.country')]),
            'first_name.max'           => gp247_language_render('validation.max', ['attribute'=> gp247_language_render('cart.first_name')]),
            'email.max'                => gp247_language_render('validation.max', ['attribute'=> gp247_language_render('cart.email')]),
            'city.max'                 => gp247_language_render('validation.max', ['attribute'=> gp247_language_render('cart.city')]),
            'district.max'             => gp247_language_render('validation.max', ['attribute'=> gp247_language_render('cart.district')]),
            'address1.max'             => gp247_language_render('validation.max', ['attribute'=> gp247_language_render('cart.address1')]),
            'address2.max'             => gp247_language_render('validation.max', ['attribute'=> gp247_language_render('cart.address2')]),
            'address3.max'             => gp247_language_render('validation.max', ['attribute'=> gp247_language_render('cart.address3')]),
            'last_name.max'            => gp247_language_render('validation.max', ['attribute'=> gp247_language_render('cart.last_name')]),
            'birthday.date'            => gp247_language_render('validation.date', ['attribute'=> gp247_language_render('cart.birthday')]),
            'birthday.date_format'     => gp247_language_render('validation.date_format', ['attribute'=> gp247_language_render('cart.birthday')]),
            'shipping_method.required' => gp247_language_render('cart.validation.shippingMethod_required'),
            'payment_method.required'  => gp247_language_render('cart.validation.paymentMethod_required'),
            'store_id.required'        => gp247_language_render('validation.required', ['attribute' => gp247_language_render('admin.store')]),
        ];


        // Security: a store-scoped admin may only create orders for THEIR store — force
        // store_id to the session store, ignoring any posted value (defence against a
        // forged store_id). The root admin keeps the store chosen on the form.
        $multiStore = gp247_store_check_multi_partner_installed() || gp247_store_check_multi_store_installed();
        [$scopeStore, $showAll] = $this->adminScopeStore($multiStore);
        if (!$showAll && $multiStore) {
            $data['store_id'] = (string) $scopeStore;
        }

        $validator = Validator::make($data, $validate, $messages)->setAttributeNames($this->lineLabels($data));
        $products = [];
        $validator->after(function ($validator) use ($data, $multiStore, &$products): void {
            $products = $this->orderableProducts($validator, $data, $multiStore);
        });

        if ($validator->fails()) {
            return redirect()->back()
                ->withErrors($validator)
                ->withInput();
        }

        // Address plugin of the country (when one serves it): its names replace the typed
        // ones and its codes are stored with the order; a value outside its list goes back
        // to the form as a field error.
        $addressResolution = \GP247\Shop\Address\AddressService::make()->normalizeSet($addressSet, $data);
        if (!$addressResolution->passes()) {
            return redirect()->back()
                ->withErrors($addressResolution->errors)
                ->withInput();
        }
        $data = array_merge($data, $addressResolution->values);

        //Create new order
        $dataCreate = [
            'customer_id'     => $data['customer_id'] ?? "",
            'first_name'      => $data['first_name'],
            'last_name'       => $data['last_name'] ?? '',
            'status'          => $data['status'],
            'currency'        => $data['currency'],
            'city'            => $data['city'] ?? '',
            'district'        => $data['district'] ?? '',
            'ward'        => $data['ward'] ?? '',
            'address1'        => $data['address1'] ?? '',
            'address2'        => $data['address2'] ?? '',
            'address3'        => $data['address3'] ?? '',
            'country'         => $data['country'] ?? '',
            'company'         => $data['company'] ?? '',
            'postcode'        => $data['postcode'] ?? '',
            'phone'           => $data['phone'] ?? '',
            'payment_method'  => $data['payment_method'] ?? null,
            'shipping_method' => $data['shipping_method'] ?? null,
            'exchange_rate'   => $data['exchange_rate'],
            'email'           => $data['email'] ?? '',
            'comment'         => $data['comment'] ?? '',
            // WHY: admin is always root and manages all stores, so store_id must be chosen
            // explicitly on the create form (validated required when multi-store is active).
            // Fallback to GP247_STORE_ID_ROOT for single-store installs where the field is absent.
            // store_id is immutable after creation (ADR shop-admin_admin-order-store-assignment,
            // modification 20260827T142602).
            'store_id'        => (string) ($data['store_id'] ?? GP247_STORE_ID_ROOT),
        ];
        if ($addressResolution->meta !== null && \GP247\Shop\Address\AddressService::make()->storesMeta()) {
            $dataCreate['address_meta'] = $addressResolution->meta;
        }
        $dataCreate = gp247_text_plain($dataCreate, [], true);
        // An order that is born cancelled holds no goods: nothing is taken from stock now, and
        // reopening it takes them (US-SADM-order-stock-parity).
        $takesStock = (int) $dataCreate['status'] !== ShopOrderStatus::CANCELED;
        if (!$takesStock) {
            $dataCreate['stock_returned_at'] = gp247_time_now();
        }
        // WHY: create order + line items + totals and decrement stock atomically,
        // parity with the storefront ShopOrder::createOrder (US-SADM-order-stock-parity,
        // ADR shop-admin_order-stock-parity). A partial failure must not leave an
        // order/detail/stock in an inconsistent half-written state.
        try {
            \DB::connection(GP247_DB_CONNECTION)->beginTransaction();
            $order = AdminOrder::create($dataCreate);

            $subtotal = 0;
            foreach ($data['products'] as $index => $item) {
                $product = $products[$index];
                // WHY: rounding precision follows product_qty_decimal (modification
                // 20260705T093328, ADR-016) — whole units by default, 2dp when enabled.
                $qty = round((float) $item['qty'], gp247_qty_decimal_enabled() ? 2 : 0);
                $price = (float) ($item['price'] ?? 0);
                // The percent the admin sees on the line is the one the order keeps, 0
                // included; a caller that sends none gets the product's.
                $taxRate = array_key_exists('tax', $item) ? round((float) $item['tax'], 4) : (float) $product->getTaxValue();

                // WHY: the persisted line follows the shared contract (domain model
                // shop_order-line-item / NFR-MAINT-order-line-truth): detail.tax is an
                // AMOUNT and total_price excludes tax.
                $itemSubtotal = $qty * $price;
                $subtotal += $itemSubtotal;

                // WHY: unified hard block across front + admin (ADR
                // shop-admin_order-stock-parity, revised 2026-08-16). Reject over-stock
                // BEFORE writing the line; the throw rolls back the whole transaction.
                // To sell beyond stock, enable product_buy_out_of_stock.
                if ($takesStock && !$product->hasStockForOrder($qty)) {
                    throw new OutOfStockException(gp247_language_render('cart.item_over_qty', ['sku' => $product->sku, 'qty' => $qty]));
                }

                // WHY: rebuild the attribute selection server-side (add_price from the DB,
                // never client input) and require a complete selection when the product has
                // attributes (US-SADM-order-item-attribute-select,
                // NFR-SEC-attribute-price-integrity). No attributes yields [] and stores null.
                $options = gp247_cart_options_complete($item['product_id'], $item['attributes'] ?? []);
                if ($options === false) {
                    throw new \Exception(gp247_language_render('product.please_select_attribute'));
                }

                // WHY: addNewDetail inserts AND decrements stock/sold (parity with
                // storefront createOrder; RISK-BIZ-admin-oversell).
                (new ShopOrderDetail)->addNewDetail([[
                    'id' => gp247_uuid(),
                    'order_id' => $order->id,
                    'product_id' => $item['product_id'],
                    'name' => ($item['name'] ?? '') ?: ($product->getName() ?: $product->sku),
                    'sku' => $product->sku,
                    'price' => $price,
                    'qty' => $qty,
                    'total_price' => $itemSubtotal,
                    // Freeze the rate on the document (D5); the amount is re-derived from it
                    // once the discount is allocated.
                    'tax' => round($itemSubtotal * $taxRate / 100, 2),
                    'tax_rate' => $taxRate,
                    'attribute' => $options === [] ? '[]' : json_encode($options),
                    'currency' => $data['currency'],
                    'exchange_rate' => $data['exchange_rate'],
                    'store_id' => $dataCreate['store_id'],
                    'created_at' => gp247_time_now(),
                ]], $takesStock);
            }

            // Get shipping, discount and received from form.
            // WHY max(0, …): the sign contract stores magnitudes only, so a negative
            // input is clamped rather than silently re-interpreted as its opposite
            // (ADR shop-admin_money-sign-convention D1). The form also validates
            // `min:0`, so this is the second line of defence, not the first.
            $shipping = max(0, (float)($data['shipping'] ?? 0));
            // At most the PRE-TAX subtotal: a discount bigger than the goods produced an order with
            // a negative total (F17, ADR shop-admin_order-discount-pre-tax D1). Refused, not capped:
            // the admin would not know the order holds another number than the one typed.
            $discount = max(0, (float)($data['discount'] ?? 0));
            if (round($discount - $subtotal, 2) > 0) {
                throw ValidationException::withMessages(['discount' => gp247_language_render('order.discount_over_goods', [
                    'max' => gp247_currency_render_symbol((float) $subtotal, (string) $data['currency']),
                ])]);
            }
            $discount = min($discount, $subtotal);
            $received = max(0, (float)($data['received'] ?? 0));
            // WHY a variable for a value the form cannot set: the component still
            // enters the total through signOf() below, so a future other_fee field
            // cannot silently diverge from SIGN_MAP the way the old inline formula
            // did — it simply omitted other_fee (P0-3, rà soát 2026-08-30).
            $otherFee = 0.0;

            // Same rule as the storefront: the discount comes off before tax is charged.
            // An order typed by an admin and the same basket bought by a customer must
            // not report two different tax figures (QĐ-5a) — so the allocation runs from
            // the one shared path, over the rows just written.
            $order->discount = $discount;
            $sums = $order->reallocateDiscountAndTax();
            $taxTotal = $sums['tax'];
            // The one sign convention (ADR shop-admin_money-sign-convention D2):
            // total = subtotal + tax + Σ(signOf(code) × value).
            $total = $subtotal + $taxTotal
                + ShopOrderTotal::signOf('shipping') * $shipping
                + ShopOrderTotal::signOf('other_fee') * $otherFee
                + ShopOrderTotal::signOf('discount') * $discount;

            // Insert order totals with calculated values
            AdminOrder::insertOrderTotal([
                ['id' => gp247_uuid(),'code' => 'subtotal', 'value' => $subtotal, 'title' => gp247_language_render('order.totals.sub_total'), 'sort' => ShopOrderTotal::POSITION_SUBTOTAL, 'order_id' => $order->id],
                ['id' => gp247_uuid(),'code' => 'tax', 'value' => $taxTotal, 'title' => gp247_language_render('order.totals.tax'), 'sort' => ShopOrderTotal::POSITION_TAX, 'order_id' => $order->id],
                ['id' => gp247_uuid(),'code' => 'shipping', 'value' => $shipping, 'title' => gp247_language_render('order.totals.shipping'), 'sort' => ShopOrderTotal::POSITION_SHIPPING_METHOD, 'order_id' => $order->id],
                ['id' => gp247_uuid(),'code' => 'discount', 'value' => $discount, 'title' => gp247_language_render('order.totals.discount'), 'sort' => ShopOrderTotal::POSITION_TOTAL_METHOD, 'order_id' => $order->id],
                ['id' => gp247_uuid(),'code' => 'other_fee', 'value' => $otherFee, 'title' => gp247_language_render('order.totals.other_fee'), 'sort' => ShopOrderTotal::POSITION_OTHER_FEE, 'order_id' => $order->id],
                ['id' => gp247_uuid(),'code' => 'total', 'value' => $total, 'title' => gp247_language_render('order.totals.total'), 'sort' => ShopOrderTotal::POSITION_TOTAL, 'order_id' => $order->id],
                // WHY no `received` row: a payment is not a component of the order
                // document, so it lives on shop_order.received alone (D3).
            ]);

            // WHY no received/balance/payment_status here: received is DERIVED from
            // the payment ledger (ADR shop_order-payment-ledger). Writing the columns
            // directly created money the ledger never saw, and the next recalc
            // (AdminOrder::updateSubTotal reads netReceived()) silently reset it to 0
            // (RISK-BIZ-admin-create-received-drift).
            $order->update([
                'subtotal' => $subtotal,
                'shipping' => $shipping,
                'discount' => $discount,
                'tax' => $taxTotal,
                'total' => $total,
            ]);

            // Money typed by an admin respects the accounting period lock, same as
            // the record-payment button on the detail screen. The ORDER is still
            // created — a closed period locks money entries, not selling (QĐ-2,
            // mod 20260830T091705).
            $periodClosedRefusal = $received > 0
                && $this->receivedPeriodClosed((string) $dataCreate['store_id']);
            if ($periodClosedRefusal) {
                $received = 0;
            }
            if ($received > 0) {
                $order->recordPayment(
                    $received,
                    $data['payment_method'] ?? null,
                    null,
                    null,
                    'Recorded at order creation',
                    $this->adminId()
                );
            } else {
                // recordPayment() already recalcs; this branch keeps balance and
                // payment_status derived even when nothing was collected.
                $order->recalcReceived();
            }

            // Parity with the storefront createOrder: an admin-created order leaves
            // an audit trail of who created it (P0-3, rà soát 2026-08-30).
            (new AdminOrder)->addOrderHistory([
                'order_id' => $order->id,
                'content' => 'New order',
                'admin_id' => $this->adminId(),
                'order_status_id' => (int) ($dataCreate['status'] ?? 0),
            ]);

            \DB::connection(GP247_DB_CONNECTION)->commit();
        } catch (ValidationException $e) {
            \DB::connection(GP247_DB_CONNECTION)->rollBack();

            return redirect()->back()->withInput()->withErrors($e->errors())->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            \DB::connection(GP247_DB_CONNECTION)->rollBack();

            return redirect()->back()->withInput()
                ->with('error', gp247_language_render('admin.toast_error') . ' ' . $e->getMessage());
        }

        $redirect = redirect(gp247_route_admin('admin_order.index'))
            ->with('success', gp247_language_render('action.create_success'));
        if ($periodClosedRefusal) {
            // Rendered by the shared flash→toast bridge (admin layout).
            $redirect->with('warning', gp247_language_render('Plugins/InOut::lang.period_closed_error'));
        }

        return $redirect;
    }

    /**
     * Labels of the line fields ("#2 Quantity"), so an error says which line it is about.
     *
     * @param array<string, mixed> $data Posted form.
     * @return array<string, string>
     *
     * @aidlc-story US-SADM-order-create-line-normalization
     */
    private function lineLabels(array $data): array
    {
        $labels = ['products' => gp247_language_render('order.product')];
        $fields = ['product_id' => 'order.product', 'qty' => 'product.quantity', 'price' => 'product.price', 'tax' => 'product.tax'];
        foreach (array_keys((array) ($data['products'] ?? [])) as $position => $index) {
            foreach ($fields as $field => $label) {
                $labels['products.' . $index . '.' . $field] = '#' . ($position + 1) . ' ' . gp247_language_render($label);
            }
        }

        return $labels;
    }

    /**
     * The product of every line, or a named error on the line that cannot be sold: the product
     * is gone, is a group (a container without price), or belongs to another store. A hidden
     * product is accepted — an order taken by phone may well be for one.
     *
     * @param \Illuminate\Validation\Validator $validator
     * @param array<string, mixed>             $data       Posted form, store already forced.
     * @param bool                             $multiStore
     * @return array<int|string, ShopProduct> Line index => product.
     *
     * @aidlc-story US-SADM-order-create-line-normalization
     */
    private function orderableProducts($validator, array $data, bool $multiStore): array
    {
        $products = [];
        $position = 0;
        foreach (is_array($data['products'] ?? null) ? $data['products'] : [] as $index => $item) {
            $position++;
            $id = is_array($item) ? ($item['product_id'] ?? null) : null;
            if (!is_string($id) || $id === '') {
                continue; // the rule of the field reports it
            }
            $product = ShopProduct::whereKey($id)
                ->where('kind', '!=', GP247_PRODUCT_GROUP)
                ->when($multiStore && !empty($data['store_id']), fn ($query) => $query->where('store_id', (string) $data['store_id']))
                ->first();
            if ($product === null) {
                $validator->errors()->add('products.' . $index . '.product_id', '#' . $position . ' ' . gp247_language_quickly(
                    'admin.order.line_product_unavailable',
                    'This product cannot be sold in this order: it was deleted, is a product group, or belongs to another store.'
                ));
                continue;
            }
            $products[$index] = $product;
        }

        return $products;
    }

    /**
     * Lines of a refused form, in the shape the screen keeps them, so nothing has to be typed again.
     *
     * @return list<array<string, mixed>>
     *
     * @aidlc-story US-SADM-order-create-line-normalization
     */
    private function oldLines(): array
    {
        $lines = [];
        $groupNames = null;
        foreach (is_array(old('products')) ? old('products') : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = is_string($item['product_id'] ?? null) ? $item['product_id'] : '';
            $product = $id !== '' ? ShopProduct::find($id) : null;
            $groupNames ??= ShopAttributeGroup::pluck('name', 'id');
            $name = is_string($item['name'] ?? null) ? $item['name'] : '';
            $lines[] = [
                'product_id' => $product !== null ? $id : '',
                'name' => $name,
                'sku' => (string) ($product->sku ?? ''),
                'qty' => (float) ($item['qty'] ?? 1),
                'price' => (float) ($item['price'] ?? 0),
                'tax' => (float) ($item['tax'] ?? 0),
                'stock' => $product !== null ? (float) $product->stock : null,
                'limited' => $product !== null && $product->stockIsLimited(),
                'search' => $product !== null ? $product->sku . ' — ' . $name : '',
                'results' => [],
                'open' => false,
                'attributeGroups' => $product !== null ? $this->productAttributeGroups($product->id, $groupNames) : [],
                'attributes' => (object) array_filter((array) ($item['attributes'] ?? []), 'is_string'),
            ];
        }

        return $lines;
    }

    /**
     * Whether admin-typed money is refused right now because the accounting
     * period covering today is closed (InOut plugin, soft dependency).
     *
     * Mirrors OrderManager::periodIsClosed(): only MANUAL money entry is
     * gated — gateway callbacks are never refused, the customer's money has
     * already moved. Installs without the InOut plugin: always false.
     *
     * @param string $storeId Store the order belongs to.
     * @return bool True when the period is closed and the entry must be refused.
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-order-payment-ledger
     * @aidlc-adr shop_order-payment-ledger
     */
    private function receivedPeriodClosed(string $storeId): bool
    {
        if (!function_exists('inout_check_period_closed')) {
            return false;
        }

        return inout_check_period_closed($storeId, date('Y-m-d'));
    }

    /**
     * Current admin user id (0 when unavailable, e.g. in tests) — same guarded
     * lookup as OrderManager::adminId().
     *
     * @return int|string
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-order-payment-ledger
     */
    private function adminId()
    {
        if (function_exists('admin') && admin()->user()) {
            return admin()->user()->id;
        }

        return 0;
    }

    /**
     * [getInfoUser description]
     * @param   [description]
     * @return [type]           [description]
     */
    public function getInfoUser()
    {
        $id = request('id');
        return AdminCustomer::getCustomerAdminJson($id);
    }

    /**
     * Build the attribute groups + options a product offers, for the create-order
     * picker JSON (one <select> per group on the Alpine screen).
     *
     * @param int|string $productId
     * @param \Illuminate\Support\Collection<int|string, string> $groupNames Attribute-group id => name map.
     * @return array<int, array{group_id: int|string, group_name: string, options: array<int, array{name: string, add_price: float}>}>
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-order-item-attribute-select
     */
    private function productAttributeGroups($productId, $groupNames): array
    {
        $rows = ShopProductAttribute::where('product_id', $productId)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return [];
        }

        $groups = [];
        foreach ($rows->groupBy('attribute_group_id') as $groupId => $options) {
            $groups[] = [
                'group_id' => $groupId,
                'group_name' => (string) ($groupNames[$groupId] ?? ('#' . $groupId)),
                'options' => $options->map(static fn ($o): array => [
                    'name' => (string) $o->name,
                    'add_price' => (float) $o->add_price,
                ])->values()->all(),
            ];
        }

        return $groups;
    }

    /**
     * Product picker search for the create-order screen (Alpine fetch). Returns
     * sellable products matching sku / alias / name (current locale) as JSON,
     * mirroring the edit-order (Livewire) picker via the shared query.
     *
     * @return \Illuminate\Http\JsonResponse List of {id, sku, name, price, stock, stock_raw, attributes}.
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-003
     */
    public function getSearchProduct()
    {
        $term = (string) request('term', '');
        // Scope the picker to the order's store: a store-scoped admin is forced to their
        // store; the root admin filters by the store chosen on the form (null = not yet
        // chosen → unscoped). Keeps an order's lines within its own store's catalog.
        $multiStore = gp247_store_check_multi_partner_installed() || gp247_store_check_multi_store_installed();
        // Only scope under an active multi-store plugin — single-store installs keep the
        // unfiltered picker (their products may predate the store_id column).
        $storeFilter = null;
        if ($multiStore) {
            [$scopeStore, $showAll] = $this->adminScopeStore($multiStore);
            $storeFilter = $showAll ? (request('store_id') ?: null) : $scopeStore;
        }
        $products = ShopProduct::searchForAdminOrderPicker($term, 15, $storeFilter);

        // WHY: preload attribute group names once so building each product's
        // attribute groups stays a single query (not N per result).
        $groupNames = ShopAttributeGroup::pluck('name', 'id');

        return response()->json(
            $products->map(function ($product) use ($groupNames) {
                return [
                    'id' => (string) $product->id,
                    'sku' => (string) $product->sku,
                    // WHY: name lives on the description relation (getName()), so use
                    // it — $product->name is usually null — falling back to sku.
                    'name' => (string) ($product->getName() ?: $product->sku),
                    'price' => (float) $product->price,
                    // WHY: display-only on-hand stock beside the name — pre-formatted
                    // (gp247_qty_format) to match the edit-order picker exactly.
                    'stock' => gp247_qty_format((float) $product->stock),
                    // WHY: raw numeric stock so the create screen can warn client-side
                    // when qty > stock before submit (US-SADM-order-create-stock-feedback).
                    // The formatted 'stock' above may carry a thousands separator and is
                    // not safe to compare numerically.
                    'stock_raw' => (float) $product->stock,
                    // Decided by the store that owns the product, like the check on save.
                    'limited' => $product->stockIsLimited(),
                    // Percent pre-filled on the line; the order keeps what the line shows.
                    'tax' => (float) $product->getTaxValue(),
                    // WHY: ship the attribute groups + options so the Alpine create
                    // screen can render one <select> per group and suggest the
                    // effective price (US-SADM-order-item-attribute-select). add_price
                    // is authoritative here but rebuilt from the DB again on save.
                    'attributes' => $this->productAttributeGroups($product->id, $groupNames),
                ];
            })->all()
        );
    }

    /**
     * Process invoice
     */
    public function invoice()
    {
        $orderId = request('order_id') ?? null;
        // The order of another store answers like one that does not exist.
        $multiStore = gp247_store_check_multi_partner_installed() || gp247_store_check_multi_store_installed();
        [$scopeStore, $showAll] = $this->adminScopeStore($multiStore);
        $order = AdminOrder::getOrderAdmin($orderId, $multiStore && !$showAll ? $scopeStore : null);
        if ($order) {
            $data                    = array();
            $data['name']            = $order['first_name'] . ' ' . $order['last_name'];
            // Canonical order (city -> district -> address1..3 -> country); drop
            // empty segments so old/optional fields don't leave dangling commas.
            $data['address']         = implode(', ', array_filter([
                $order['city'], $order['district'], $order['ward'] ?? '', $order['address1'],
                $order['address2'], $order['address3'], $order['country'],
            ]));
            $data['phone']           = $order['phone'];
            $data['email']           = $order['email'];
            $data['comment']         = $order['comment'];
            $data['payment_method']  = $order['payment_method'];
            $data['shipping_method'] = $order['shipping_method'];
            $data['created_at']      = $order['created_at'];
            $data['currency']        = $order['currency'];
            $data['exchange_rate']   = $order['exchange_rate'];
            $data['subtotal']        = $order['subtotal'];
            $data['tax']             = $order['tax'];
            $data['shipping']        = $order['shipping'];
            $data['discount']        = $order['discount'];
            $data['total']           = $order['total'];
            $data['received']        = $order['received'];
            $data['balance']         = $order['balance'];
            $data['other_fee']       = $order['other_fee'] ?? 0;
            $data['comment']         = $order['comment'];
            $data['country']         = $order['country'];
            $data['id']              = $order->id;
            $data['details'] = [];

            $attributesGroup =  ShopAttributeGroup::pluck('name', 'id')->all();

            if ($order->details) {
                foreach ($order->details as $key => $detail) {
                    $arrAtt = json_decode($detail->attribute, true);
                    if ($arrAtt) {
                        $htmlAtt = '';
                        foreach ($arrAtt as $groupAtt => $att) {
                            $htmlAtt .= $attributesGroup[$groupAtt] .':'.gp247_render_option_price($att, $order['currency'], $order['exchange_rate']);
                            // Append the snapshot slug (3rd '__' segment) when present so the
                            // invoice line carries it too (US-SADM-order-attribute-slug, mod
                            // 20260825T135923); empty-safe for legacy 2-segment orders.
                            $slug = explode('__', (string) $att)[2] ?? '';
                            if ($slug !== '') {
                                $htmlAtt .= ' ('.$slug.')';
                            }
                        }
                        $name = $detail->name.'('.strip_tags($htmlAtt).')';
                    } else {
                        $name = $detail->name;
                    }
                    $data['details'][] = [
                        'no' => $key + 1, 
                        'sku' => $detail->sku, 
                        'name' => $name, 
                        'qty' => $detail->qty, 
                        'price' => $detail->price, 
                        'total_price' => $detail->total_price,
                    ];
                }
            }

            return view('gp247-shop-admin::format.invoice')
            ->with($data);
        } else {
            return redirect(gp247_route_admin('admin.data_not_found'))->with(['url' => url()->full()]);
        }
    }

}
