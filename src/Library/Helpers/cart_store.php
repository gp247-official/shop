<?php

/**
     * Initialize cart object
 */
if (!function_exists('gp247_cart') && !in_array('gp247_cart', config('gp247_functions_except', []))) {
    function gp247_cart($instance = null)
    {
        $cart = new \GP247\Shop\Services\CartService;
        
        if ($instance !== null) {
            $cart->instance($instance);
        }
        return $cart;
    }
}

// Get price of options
if (!function_exists('gp247_cart_options_price') && !in_array('gp247_cart_options_price', config('gp247_functions_except', []))) {
    function gp247_cart_options_price($options)
    {
        if (is_array($options)) {
            $price = 0;
            foreach ($options as $option) {
                $price += explode('__', $option)[1] ?? 0;
            }
            return $price;
        }
        return 0;
    }
}

/**
 * Rebuild the selected attribute options with server-side add_price values.
 *
 * WHY: the storefront submits form_attr[<group_id>] = "name__add_price" where the
 * add_price part comes straight from client HTML. Trusting it lets a shopper tamper
 * the surcharge (even negative) because every downstream price calc explodes '__'[1]
 * from this string. We keep only the client-supplied group_id + name to identify the
 * chosen option, then rebuild the string from the authoritative shop_product_attribute
 * row so the whole cart/checkout/order pipeline is trustworthy without touching it.
 *
 * An option whose (attribute_group_id, name) does not belong to the product is treated
 * as tampering/UI error and rejects the whole add (returns false) rather than silently
 * dropping it (ADR storefront_attribute-price-integrity, decision 2).
 *
 * The canonical string carries an optional 3rd segment name__add_price__slug: the
 * variant slug is likewise resolved server-side from shop_product_attribute (never
 * from the client) and appended when non-empty, so the whole cart→confirm→order
 * pipeline snapshots the slug without any write-site change (ADR
 * storefront_order-attribute-slug-encoding, mod 20260825T135923). An empty slug keeps
 * the legacy 2-segment form, so old orders and the '__'[1] price parsers are untouched.
 *
 * @param  int|string $productId Product UUID/id the options are being added for.
 * @param  array      $formAttr  Raw client options: ["<group_id>" => "name__add_price", ...].
 * @return array|false Canonical options with DB add_price[__slug], or false if any option is invalid.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-LW-004
 * @aidlc-story US-LW-attribute-slug-order
 * @aidlc-adr storefront_attribute-price-integrity
 * @aidlc-adr storefront_order-attribute-slug-encoding
 */
if (!function_exists('gp247_cart_options_canonicalize') && !in_array('gp247_cart_options_canonicalize', config('gp247_functions_except', []))) {
    function gp247_cart_options_canonicalize($productId, $formAttr)
    {
        if (!is_array($formAttr) || !$formAttr) {
            return [];
        }

        // Index the product's real attributes by "<group_id>||<name>" → add_price and slug.
        $attributes = \GP247\Shop\Models\ShopProductAttribute::where('product_id', $productId)->get();
        $priceByKey = [];
        $slugByKey  = [];
        foreach ($attributes as $attribute) {
            $mapKey = $attribute->attribute_group_id . '||' . $attribute->name;
            $priceByKey[$mapKey] = $attribute->add_price;
            $slugByKey[$mapKey]  = (string) ($attribute->slug ?? '');
        }

        $clean = [];
        foreach ($formAttr as $groupId => $raw) {
            // Keep only the name segment from the client; the add_price segment is discarded.
            $name = explode('__', (string) $raw)[0];
            $key  = $groupId . '||' . $name;
            if (!array_key_exists($key, $priceByKey)) {
                // Group/name not owned by this product → reject the whole add.
                return false;
            }
            $encoded = $name . '__' . $priceByKey[$key];
            // Append the server-resolved slug as a 3rd segment only when set, so
            // empty-slug variants stay backward-compatible 2-segment strings.
            $slug = $slugByKey[$key] ?? '';
            if ($slug !== '') {
                $encoded .= '__' . $slug;
            }
            $clean[$groupId] = $encoded;
        }
        return $clean;
    }
}

/**
 * Canonicalize AND require a complete attribute selection for an admin order line.
 *
 * WHY: the admin order screens (add/edit line, create order) let staff pick one
 * option per attribute group. Like the storefront we never trust a client-sent
 * add_price — we rebuild it from shop_product_attribute (via
 * gp247_cart_options_canonicalize). On top of that, an admin line for a product
 * that HAS attributes must cover EVERY group (US-SADM-order-item-attribute-select,
 * ADR shop-admin_order-item-attribute-select): a partial/empty selection is
 * rejected instead of silently persisting a line missing its variant.
 *
 * A product with no attributes yields [] (no selection required). Any option that
 * does not belong to the product, or a missing group, returns false so the caller
 * blocks the save.
 *
 * @param  int|string $productId Product id the line is being added for.
 * @param  array      $formAttr  Admin selection: ["<group_id>" => "<name>", ...]
 *                               (name only; any add_price segment is ignored).
 * @return array|false Canonical options with DB add_price, or false when the
 *                     selection is incomplete or contains an option not on the product.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-order-item-attribute-select
 * @aidlc-adr shop-admin_order-item-attribute-select
 */
if (!function_exists('gp247_cart_options_complete') && !in_array('gp247_cart_options_complete', config('gp247_functions_except', []))) {
    function gp247_cart_options_complete($productId, $formAttr)
    {
        // The attribute groups this product actually offers.
        $groupIds = \GP247\Shop\Models\ShopProductAttribute::where('product_id', $productId)
            ->pluck('attribute_group_id')
            ->unique()
            ->values();

        // No attributes → nothing to select; an empty options set is valid.
        if ($groupIds->isEmpty()) {
            return [];
        }

        $formAttr = is_array($formAttr) ? $formAttr : [];

        // Every offered group must be chosen (mandatory selection).
        foreach ($groupIds as $groupId) {
            $picked = $formAttr[$groupId] ?? '';
            if ($picked === '' || $picked === null) {
                return false;
            }
        }

        // Rebuild each option's add_price from the DB (server-authoritative); an
        // option not owned by the product makes canonicalize return false.
        return gp247_cart_options_canonicalize($productId, $formAttr);
    }
}


// Process data cart
if (!function_exists('gp247_cart_process_data') && !in_array('gp247_cart_process_data', config('gp247_functions_except', []))) {
    function gp247_cart_process_data($cartItem)
    {
        $attributesGroup = \GP247\Shop\Models\ShopAttributeGroup::pluck('name', 'id')->all();
        // A line put in the cart before the store hid its prices is still listed, without amounts.
        $pricesShown = \GP247\Shop\Models\ShopProduct::pricesShown();
        $dataFinal = [];
        foreach ($cartItem as $item) {
            $product = (new \GP247\Shop\Models\ShopProduct)->start()->getDetail($item->id, null, $item->storeId);
            if(!$product) {
                continue;
            }
            $url = $product->getUrl();
            $priceItem = $product->getFinalPrice();
            $priceItem += gp247_cart_options_price($item->options);
            $priceTotal = $priceItem * $item->qty;
            $processOptions = [];
            foreach ($item->options as $groupAtt => $att) {
                $processOptions[] = [
                    'name' => $attributesGroup[$groupAtt],
                    'value' => gp247_render_option_price($pricesShown ? $att : explode('__', (string) $att)[0]),
                    // Snapshot slug (3rd '__' segment), empty-safe for legacy 2-segment
                    // options; surfaced so the checkout confirm step can display it
                    // (US-LW-attribute-slug-order, mod 20260825T135923).
                    'slug' => explode('__', (string) $att)[2] ?? '',
                ];
            }
            $dataFinal[] = [
                'process_product_name' => $product->name,
                'process_product_id' => $item->id,
                'process_product_sku' => $product->sku,
                'process_product_image' => $product->getImage(),
                'process_product_url' => $url,
                'process_product_show_price' => $product->showPrice(),
                'process_product_price_subtotal' => $pricesShown ? $priceTotal : 0,
                'process_product_display_vendor' => $product->displayVendor(),
                'process_cart_id' => $item->rowId,
                'process_store_id' => $item->storeId,
                'process_qty' => $item->qty,
                'process_attributes' => $processOptions,
            ];
        }
        return $dataFinal;
    }
}




/*
    Return price with tax
*/
if (!function_exists('gp247_tax_price') && !in_array('gp247_tax_price', config('gp247_functions_except', []))) {
    function gp247_tax_price($price, $tax)
    {
        return round($price * (100 + $tax) /100, 2);
    }
}

/**
 * Compute the tax amount for a whole order line, rounded once at the line level.
 *
 * Single source of the tax-rounding rule (ADR shop-admin_tax-standardization, D2/D4):
 * every tax touchpoint — cart (ShopCurrency::sumCartCheckout), order total
 * (ShopOrderTotal::processDataTotal), storefront persistence
 * (ShopCartController::addOrder) and admin (AdminOrder) — must reuse this so that
 * shop_order.tax == Σ shop_order_detail.tax stays exact. Rounding the line once
 * (not each unit) avoids the per-unit cent drift of gp247_tax_price × qty.
 *
 * @param float $unitPriceWithOption Unit price incl. option surcharges, already in the target currency.
 * @param float $qty                 Line quantity.
 * @param float $rate                Tax rate as a percent (e.g. 8.5 for 8.5%).
 * @return float Tax amount for the line, rounded to 2 decimals.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-003
 * @aidlc-adr shop-admin_tax-standardization
 */
if (!function_exists('gp247_line_tax') && !in_array('gp247_line_tax', config('gp247_functions_except', []))) {
    function gp247_line_tax($unitPriceWithOption, $qty, $rate)
    {
        return round((float) $unitPriceWithOption * (float) $qty * (float) $rate / 100, 2);
    }
}

/**
 * Split an order-level discount across its lines, in proportion to line totals.
 *
 * The whole point is the LAST line. Rounding each share independently gives a set that
 * does not add up — three lines sharing 10.00 round to 3.33 each and lose a cent — so
 * the final line takes whatever is left rather than its own rounded share. That keeps
 * `Σ shares = discount` exactly, which is what every later reconciliation compares, and
 * it makes the split deterministic: the same inputs always produce the same output.
 * The remainder never leaves a line below zero or above its own amount
 * (gp247_allocate_discount_bound_last).
 *
 * Deliberately a pure function of (line totals, discount). It never reads the shares
 * already stored on the order, because this runs again on every single line edit; an
 * allocation that fed on its own previous output would creep a little further each save,
 * with nothing to show for it (RISK-TECH-discount-allocation-drift).
 *
 * @param array<int, float> $lineTotals Gross line amounts, in order.
 * @param float             $discount   Order-level discount magnitude (>= 0).
 * @return array<int, float> Per-line shares, same order and length as $lineTotals.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-order-discount-pre-tax
 * @aidlc-story US-CMP-002
 * @aidlc-adr shop-admin_order-discount-pre-tax
 */
if (!function_exists('gp247_allocate_discount') && !in_array('gp247_allocate_discount', config('gp247_functions_except', []))) {
    function gp247_allocate_discount(array $lineTotals, $discount)
    {
        $count = count($lineTotals);
        if ($count === 0) {
            return [];
        }

        $subtotal = 0.0;
        foreach ($lineTotals as $amount) {
            $subtotal += (float) $amount;
        }

        $discount = (float) $discount;
        if ($discount <= 0 || $subtotal <= 0) {
            return array_fill(0, $count, 0.0);
        }

        // A discount larger than what is being discounted is a data-entry accident, not
        // a generous offer: cap it so the order can never total less than nothing (F17).
        $discount = min($discount, $subtotal);

        $shares = [];
        $allocated = 0.0;
        foreach ($lineTotals as $index => $amount) {
            if ($index === $count - 1) {
                $shares[$index] = round($discount - $allocated, 2);
                continue;
            }
            $share = round($discount * (float) $amount / $subtotal, 2);
            $allocated += $share;
            $shares[$index] = $share;
        }

        return gp247_allocate_discount_bound_last($lineTotals, $shares);
    }
}

/**
 * Keep the last share of a discount split within [0, last line], moving the excess back.
 *
 * Rounding every earlier share to the cent can leave the remainder for the last line
 * below zero ([1, 1, 1, 0.01] sharing 0.50 rounds to 0.17 × 3 = 0.51) or above that
 * line's own amount ([0.04, 0.04, 0.04, 0.01] sharing 0.11 leaves 0.02 for a 0.01 line).
 * Either way that line would be taxed on a negative base. Only then is the last share
 * clamped and the difference handed back to the earlier lines, from the next-to-last
 * upwards, each kept within [0, its own amount]. A remainder already inside the range is
 * returned untouched, so ordinary splits — and the shares stored on existing orders,
 * recomputed on every edit — do not change.
 *
 * @param array<int, float> $lineTotals Gross line amounts, in order.
 * @param array<int, float> $shares     Shares from gp247_allocate_discount(), same order.
 * @return array<int, float> Shares with every value in [0, its line], same total.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-002
 * @aidlc-adr shop-admin_order-discount-pre-tax
 */
if (!function_exists('gp247_allocate_discount_bound_last') && !in_array('gp247_allocate_discount_bound_last', config('gp247_functions_except', []))) {
    function gp247_allocate_discount_bound_last(array $lineTotals, array $shares)
    {
        $last = count($shares) - 1;
        $lastAmount = round((float) $lineTotals[$last], 2);
        $remainder = $shares[$last];
        $bounded = min(max($remainder, 0.0), max($lastAmount, 0.0));
        $pending = round($remainder - $bounded, 2);
        if ($pending == 0.0) {
            return $shares;
        }

        $shares[$last] = $bounded;
        for ($index = $last - 1; $index >= 0 && $pending != 0.0; $index--) {
            // Negative pending: the earlier lines took too much, give some back.
            // Positive pending: they took too little, fill the room they have left.
            $move = $pending < 0
                ? -min($shares[$index], -$pending)
                : min(max(round((float) $lineTotals[$index], 2) - $shares[$index], 0.0), $pending);
            $shares[$index] = round($shares[$index] + $move, 2);
            $pending = round($pending - $move, 2);
        }

        return $shares;
    }
}

/**
 * Render html option price
 *
 * @param   string $arrtribute  format: attribute-name__value-option-price
 * @param   string $currency    code currency
 * @param   string  $rate        rate exchange
 * @param   string               [ description]
 *
 * @return  [type]             [return description]
 */
if (!function_exists('gp247_render_option_price') && !in_array('gp247_render_option_price', config('gp247_functions_except', []))) {
    function gp247_render_option_price($arrtribute, $currency = null, $rate = null, $format = '%s<span class="option_price">%s</span>')
    {
        $html = '';
        $tmpAtt = explode('__', (string) $arrtribute);
        $add_price = $tmpAtt[1] ?? 0;
        // WHY: the option name is text a user typed (catalog, imported order); escape it so
        // callers can keep printing the price markup with {!! !!} (US-CMP-raw-output-guard).
        // double_encode=false keeps names already stored encoded by gp247_clean() readable.
        $name = e($tmpAtt[0], false);
        if ($add_price) {
            $html = sprintf($format, $name, "(+".gp247_currency_render($add_price, $currency, $rate).")");
        } else {
            $html = sprintf($format, $name, "");
        }
        return $html;
    }
}



/**
 * Get list store of product detail
 */
if (!function_exists('gp247_get_list_store_of_product_detail') && !in_array('gp247_get_list_store_of_product_detail', config('gp247_functions_except', []))) {
    function gp247_get_list_store_of_product_detail($pId):array
    {
        // WHY: 1-1 ownership — a product now owns a single store_id column; return
        // it as a 1-element array to keep the historical array return shape.
        $storeId = \GP247\Shop\Models\ShopProduct::where('id', $pId)->value('store_id');
        return $storeId ? [$storeId] : [];
    }
}



/**
 * Get store list of supplier
 */
if (!function_exists('gp247_get_list_store_of_supplier') && !in_array('gp247_get_list_store_of_supplier', config('gp247_functions_except', []))) {
    function gp247_get_list_store_of_supplier(array $arrSupplierId)
    {
        $tableStore = (new \GP247\Core\Models\AdminStore)->getTable();
        $tableSupplier = (new \GP247\Shop\Models\ShopSupplier)->getTable();
        return \GP247\Shop\Models\ShopSupplier::selectRaw($tableStore.'.code,'.$tableStore.'.id,'.$tableSupplier.'.id as supplier_id')
            ->leftJoin($tableStore, $tableStore.'.id', $tableSupplier.'.store_id')
            ->whereIn($tableSupplier.'.id', $arrSupplierId)
            ->get()
            ->groupBy('supplier_id');
    }
}

/**
 * Get store list of banners
 */
if (!function_exists('gp247_get_list_store_of_banner') && !in_array('gp247_get_list_store_of_banner', config('gp247_functions_except', []))) {
    function gp247_get_list_store_of_banner(array $arrBannerId)
    {
        // WHY: 1-1 ownership — resolve each banner's owning store from its own
        // store_id column (join admin_store) and keep the groupBy('banner_id') shape.
        $tableStore = (new \GP247\Core\Models\AdminStore)->getTable();
        $tableBanner = (new \GP247\Front\Models\FrontBanner)->getTable();
        return \GP247\Front\Models\FrontBanner::select($tableStore.'.code', $tableStore.'.id', $tableBanner.'.id as banner_id')
            ->join($tableStore, $tableStore.'.id', $tableBanner.'.store_id')
            ->whereIn($tableBanner.'.id', $arrBannerId)
            ->get()
            ->groupBy('banner_id');
    }
}
/**
 * Get store list of pages
 */
if (!function_exists('gp247_get_list_store_of_page') && !in_array('gp247_get_list_store_of_page', config('gp247_functions_except', []))) {
    function gp247_get_list_store_of_page(array $arrPageId)
    {
        // WHY: 1-1 ownership — resolve each page's owning store from its own
        // store_id column (join admin_store) and keep the groupBy('page_id') shape.
        $tableStore = (new \GP247\Core\Models\AdminStore)->getTable();
        $tablePage = (new \GP247\Front\Models\FrontPage)->getTable();
        return \GP247\Front\Models\FrontPage::select($tableStore.'.code', $tableStore.'.id', $tablePage.'.id as page_id')
            ->join($tableStore, $tableStore.'.id', $tablePage.'.store_id')
            ->whereIn($tablePage.'.id', $arrPageId)
            ->get()
            ->groupBy('page_id');
    }
}

/**
 * Get list store of banner detail
 */
if (!function_exists('gp247_get_list_store_of_banner_detail') && !in_array('gp247_get_list_store_of_banner_detail', config('gp247_functions_except', []))) {
    function gp247_get_list_store_of_banner_detail($bId):array
    {
        // WHY: 1-1 ownership — a banner owns a single store_id column; return it as
        // a 1-element array to keep the historical array return shape.
        $storeId = \GP247\Front\Models\FrontBanner::where('id', $bId)->value('store_id');
        return $storeId ? [$storeId] : [];
    }
}

/**
 * Get store list of orders
 */
if (!function_exists('gp247_get_list_store_of_order') && !in_array('gp247_get_list_store_of_order', config('gp247_functions_except', []))) {
    function gp247_get_list_store_of_order(array $arrOrderId)
    {
        $tableStore = (new \GP247\Core\Models\AdminStore)->getTable();
        $tableOrder = (new \GP247\Shop\Models\ShopOrder)->getTable();
        return \GP247\Shop\Models\ShopOrder::select($tableStore.'.code', $tableOrder.'.id')
            ->leftJoin($tableStore, $tableStore.'.id', $tableOrder.'.store_id')
            ->whereIn($tableOrder.'.id', $arrOrderId)
            ->get()
            ->groupBy('id');
    }
}

/**
 * Get store list of categories
 */
if (!function_exists('gp247_get_list_store_of_category') && !in_array('gp247_get_list_store_of_category', config('gp247_functions_except', []))) {
    function gp247_get_list_store_of_category(array $arrCategoryId)
    {
        // WHY: 1-1 ownership — resolve each category's owning store from its own
        // store_id column (join admin_store) and keep the groupBy('category_id') shape.
        $tableStore = (new \GP247\Core\Models\AdminStore)->getTable();
        $tableCategory = (new \GP247\Shop\Models\ShopCategory)->getTable();
        return \GP247\Shop\Models\ShopCategory::select($tableStore.'.code', $tableStore.'.id', $tableCategory.'.id as category_id')
            ->join($tableStore, $tableStore.'.id', $tableCategory.'.store_id')
            ->whereIn($tableCategory.'.id', $arrCategoryId)
            ->get()
            ->groupBy('category_id');
    }
}


/**
 * Get list store of category detail
 */
if (!function_exists('gp247_get_list_store_of_category_detail') && !in_array('gp247_get_list_store_of_category_detail', config('gp247_functions_except', []))) {
    function gp247_get_list_store_of_category_detail($cId):array
    {
        // WHY: 1-1 ownership — a category owns a single store_id column; return it as
        // a 1-element array to keep the historical array return shape.
        $storeId = \GP247\Shop\Models\ShopCategory::where('id', $cId)->value('store_id');
        return $storeId ? [$storeId] : [];
    }
}

/**
 * Path vendor
 */
if (!function_exists('gp247_path_vendor') && !in_array('gp247_path_vendor', config('gp247_functions_except', []))) {
    function gp247_path_vendor($code = null)
        {
            if (!$code) {
                return null;
            }
            // WHY: the marketplace plugin (MultiVendor 1.x+) names its store page
            // `MultiVendor.detail`; older builds registered `MultiVendorPro.detail`.
            // Resolving by presence keeps the label linked on both instead of the
            // dead "#MultiVendorPro.detail" href the fixed name produced.
            $name = \Illuminate\Support\Facades\Route::has('MultiVendor.detail') ? 'MultiVendor.detail' : 'MultiVendorPro.detail';

            return gp247_route_front($name, ['code' => $code]);
        }
}