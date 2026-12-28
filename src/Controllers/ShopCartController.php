<?php
namespace GP247\Shop\Controllers;


use GP247\Shop\Support\SameSiteRequest;
use GP247\Shop\Support\ShopLayoutPage;
use GP247\Front\Controllers\RootFrontController;
use GP247\Shop\Models\ShopAttributeGroup;
use GP247\Core\Models\AdminCountry;
use GP247\Shop\Models\ShopOrder;
use GP247\Shop\Models\ShopOrderTotal;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Services\CartItem;
use GP247\Shop\Services\CartService as Cart;
use GP247\Shop\Services\Checkout\CheckoutContext;
use GP247\Shop\Services\Checkout\CheckoutService;
use GP247\Shop\Services\Checkout\OrderResult;
use GP247\Shop\Services\Checkout\PlaceOrderResult;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ShopCartController extends RootFrontController
{
    /** Order whose purchase event waits for its money to arrive. */
    private const SESSION_PURCHASE_WAITING = 'orderPurchaseWaiting';

    /** The captcha of the page-by-page checkout was answered; good for one order. */
    private const CAPTCHA_PASSED = 'gp247_checkout_captcha_passed';

    const ORDER_STATUS_NEW = CheckoutService::ORDER_STATUS_NEW;
    const PAYMENT_UNPAID   = CheckoutService::PAYMENT_UNPAID;
    const SHIPPING_NOTSEND = CheckoutService::SHIPPING_NOTSEND;

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Process front get cart
     *
     * Step 01.1
     *
     * @param [type] ...$params
     * @return void
     */
    public function getCartFront(...$params)
    {
        if (GP247_SEO_LANG) {
            $lang = $params[0] ?? '';
            gp247_lang_switch($lang);
        }
        return $this->_getCart();
    }

    /**
     * Get list cart: screen get cart
     * Step 01.2
     * @return [type] [description]
     */
    private function _getCart()
    {
        // WHY not while an order waits at its gateway: the shopper may look at the cart in another
        // tab, and coming back from the gateway needs the order, its lines and its methods.
        if (!$this->orderWaitsForPayment()) {
            $this->clearSession();
        }

        $cart = (new Cart)->content();

        $subPath = 'screen.shop_cart';
        $view = gp247_shop_process_view($this->GP247TemplatePath,$subPath);
        gp247_check_view($view);
        return view(
            $view,
            [
                'title'           => gp247_language_render('cart.cart_title'),
                'description'     => '',
                'keyword'         => '',
                'cart'            => $cart,
                'attributesGroup' => ShopAttributeGroup::pluck('name', 'id')->all(),
                'layout_page'     => ShopLayoutPage::Cart->value,
                'breadcrumbs'  => [
                    ['url' => '', 'title' => gp247_language_render('cart.cart_title')],
                ],
            ]
        );
    }


    /**
     * Prepare data checkout, receive data from page cart
     * Step 02
     */
    public function prepareCheckout()
    {
        $customer = customer()->user();

        //Not allow for guest
        if (!gp247_config('shop_allow_guest') && !$customer) {
            return redirect(gp247_route_front('customer.login'));
        }

        // Starting a checkout afresh from the cart drops any previous idempotency
        // token, so a genuinely new order gets a new token (the confirm step stamps
        // it) — US-LW-checkout-idempotency.
        $this->checkoutState()->forgetToken();
        if ($this->orderWaitsForPayment()) {
            $this->clearSession();
        }
        session()->forget(\GP247\Shop\Services\Checkout\SessionCheckoutState::WIZARD_KEYS);
        // A new checkout starts without a previously quoted shipping rate (US-shop-shipping-rate-snapshot).
        \GP247\Shop\Shipping\ShippingCheckout::forget();

        $data = request()->all();

        $storeId = $data['store_id'] ?? 0;

        //If not exist store Id
        if (!$storeId) {
            return redirect(gp247_route_front('cart'))->with(['error' => gp247_language_render('cart.item_notfound', ['item' => 'storeId'])]);
        }

        $cartGroup = (new Cart)->getItemsGroupByStore();

        //Check cart store empty
        if (empty($cartGroup[$storeId])) {
            return redirect(gp247_route_front('cart'))->with(['error' => gp247_language_render('cart.item_empty', ['item' => 'Cart Store'])]);
        }

        $cart = $cartGroup[$storeId];

        // WHY: validate every qty-* before touching the cart, so a tampered/bot
        // request neither 500s nor gets its junk read as "qty 0 = remove line"
        // (RISK-TECH-checkout-prepare-raw-qty).
        if ($this->hasMalformedCheckoutQty($cart, $data)) {
            return redirect(gp247_route_front('cart'))->with(['error' => gp247_language_render('cart.have_error')]);
        }

        //Check minimum
        $arrCheckQty = [];
        foreach ($cart as $key => $row) {
            //Qty get from input
            $qtyUpdate = round((float)($data['qty-'.$row->rowId] ?? 0), 2);
            //Update cart
            try {
                (new Cart)->update($row->rowId, $qtyUpdate);
            } catch (\InvalidArgumentException $e) {
                // WHY: CartService::update() now enforces the whole-number qty
                // rule (ADR-016) via CartItem::setQuantity() — surface it as a
                // friendly redirect instead of a 500.
                return redirect(gp247_route_front('cart'))
                    ->with(['error' => gp247_language_render($this->quantityErrorKey($qtyUpdate))]);
            }

            // WHY: the minimum applies per product, so lines of the same product
            // with different attributes are summed under the product id.
            $arrCheckQty[$row->id] = ($arrCheckQty[$row->id] ?? 0) + $qtyUpdate;
        }
        $arrErrorQty = $this->checkoutService()->minimumShortfall($arrCheckQty);
        if (count($arrErrorQty)) {
            return redirect(gp247_route_front('cart'))->with(['arrErrorQty' => $arrErrorQty, 'error'=> gp247_language_render('cart.have_error')]);
        }
        //End check minimum

        // Told here, not after the whole checkout: more than the shop can sell (US-LW-cart-stock-notice).
        foreach (ShopProduct::whereIn('id', array_keys($arrCheckQty))->get() as $product) {
            if (!$product->hasStockForOrder($arrCheckQty[$product->id])) {
                return redirect(gp247_route_front('cart'))
                    ->with(['error' => gp247_language_render('cart.item_over_qty', ['sku' => $product->sku, 'qty' => $arrCheckQty[$product->id]])]);
            }
        }

        //Set session
        $this->checkoutState()->setStoreId($storeId);

        return redirect(gp247_route_front('checkout'));
    }


    /**
     * Tell whether any submitted qty-<rowId> field of the store's cart lines is not a plain number.
     *
     * A field that is absent keeps the historical meaning (qty 0); a field that is present must be a
     * numeric scalar. An empty input reaches here as null (ConvertEmptyStringsToNull) and is malformed.
     *
     * @param iterable $cart Cart lines of the store being checked out.
     * @param array    $data Request payload.
     * @return bool True when at least one present qty field is malformed.
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-004
     */
    private function hasMalformedCheckoutQty(iterable $cart, array $data): bool
    {
        foreach ($cart as $row) {
            $field = 'qty-'.$row->rowId;
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $qty = $data[$field];
            if (!is_scalar($qty) || !is_numeric($qty)) {
                return true;
            }
        }

        return false;
    }


    /**
     * Process front checkout screen
     *
     * Step 03.1
     *
     * @param [type] ...$params
     * @return void
     */
    public function getCheckoutFront(...$params)
    {
        if (GP247_SEO_LANG) {
            $lang = $params[0] ?? '';
            gp247_lang_switch($lang);
        }
        return $this->_getCheckout();
    }


    /**
     * Screen checkout
     *
     * Step 03.2
     *
     * @return [type] [description]
     */
    private function _getCheckout()
    {
        $storeCheckout = $this->checkoutState()->storeId() ?? '';
        if (!$storeCheckout) {
            return redirect(gp247_route_front('cart'))->with(['error' => gp247_language_render('cart.item_notfound', ['item' => 'storeCheckout'])]);
        }
        $cartGroup = (new Cart)->getItemsGroupByStore();
        $dataCheckout = $cartGroup[$storeCheckout] ?? [];

        //If cart info empty
        if (!$dataCheckout) {
            return redirect(gp247_route_front('cart'))->with(['error' => gp247_language_render('cart.cart_empty')]);
        }
        // Lines are checked before the totals are: totals computed from a negative
        // line still "agree" with each other (US-LW-cart-qty-positive).
        $service = $this->checkoutService();
        if ($service->hasInvalidQuantity($dataCheckout)) {
            return redirect(gp247_route_front('cart'))->with(['error' => gp247_language_render('cart.have_error')]);
        }
        //Set session dataCheckout
        $this->checkoutState()->setLines($dataCheckout);
        \GP247\Shop\Events\CommerceEventOccurred::emit('begin_checkout', static fn () => \GP247\Shop\Tracking\CommercePayload::forCartLines($dataCheckout));

        $shippingMethod = $service->availableShippingMethods();
        $paymentMethod  = $service->availablePaymentMethods();
        //Total — dual-read Promotion ∪ legacy Total (mod 20260904T225634), shared seam.
        $totalMethod    = $service->availableTotalMethods();

        // Shipping address
        $customer = customer()->user();
        $shippingAddress = $this->checkoutState()->shippingAddress() ?? $service->defaultAddress($customer);
        $objects = ShopOrderTotal::getObjectOrderTotal();

        //Process captcha
        $viewCaptcha = gp247_captcha_processview('checkout', gp247_language_render('cart.checkout'));

        //Check view
        $subPath = 'screen.shop_checkout';
        $view = gp247_shop_process_view($this->GP247TemplatePath,$subPath);
        gp247_check_view($view);
        return view(
            $view,
            [
                'title'           => gp247_language_render('cart.checkout'),
                'description'     => '',
                'keyword'         => '',
                'cartItem'        => $dataCheckout,
                'storeCheckout'   => $storeCheckout,
                'shippingMethod'  => $shippingMethod,
                'paymentMethod'   => $paymentMethod,
                'totalMethod'     => $totalMethod,
                'addressList'     => $customer ? $customer->addresses : [],
                'dataTotal'       => ShopOrderTotal::processDataTotal($objects),
                'shippingAddress' => $shippingAddress,
                'countries'       => AdminCountry::getCodeAll(),
                'attributesGroup' => ShopAttributeGroup::pluck('name', 'id')->all(),
                'viewCaptcha'     => $viewCaptcha,
                'layout_page'     => ShopLayoutPage::Checkout->value,
                'breadcrumbs'     => [
                    ['url'        => '', 'title' => gp247_language_render('cart.checkout')],
                ],
            ]
        );
    }


    /**
     * Checkout process, from screen checkout to checkout confirm
     *
     * Step 04
     *
     */
    public function processCheckout()
    {
        $dataCheckout  = $this->checkoutState()->lines() ?? '';
        $storeCheckout = $this->checkoutState()->storeId() ?? '';
        //If cart info empty
        if (!$dataCheckout || !$storeCheckout) {
            return redirect(gp247_route_front('cart'))->with(['error' => gp247_language_render('cart.cart_empty')]);
        }

        $customer = customer()->user();

        //Not allow for guest
        if (!gp247_config('shop_allow_guest') && !$customer) {
            return redirect(gp247_route_front('customer.login'));
        }

        $data = request()->all();

        $dataMap = gp247_order_mapping_validate();
        $validate = $dataMap['validate'];
        $messages = $dataMap['messages'];

        //Process captcha
        if (gp247_captcha_method() && in_array('checkout', gp247_captcha_page())) {
            $data['captcha_field'] = $data[gp247_captcha_method()->getField()] ?? '';
            $validate['captcha_field'] = ['required', 'string', new \GP247\Core\Rules\CaptchaRule];
        }

        $v = Validator::make(
            $data,
            $validate,
            $messages
        );

        if ($v->fails()) {
            return redirect()->back()
                ->withInput()
                ->withErrors($v->errors());
        }

        // Address plugin of the country (when one serves it): its names replace the typed
        // ones, a value outside its list is a field error (same check as the wizard).
        $country = request('country');
        $addressResolution = \GP247\Shop\Address\AddressService::make()->normalize(
            null,
            is_string($country) && $country !== '' ? $country : null,
            $data,
            \GP247\Shop\Address\AddressForm::CONTEXT_CHECKOUT
        );
        if (!$addressResolution->passes()) {
            return redirect()->back()
                ->withInput()
                ->withErrors($addressResolution->errors);
        }

        if (isset($validate['captcha_field'])) {
            session()->put(self::CAPTCHA_PASSED, true);
        }

        //Set session shippingMethod
        if (\GP247\Shop\Shipping\ShippingCheckout::required()) {
            $this->checkoutState()->setShippingMethod(request('shippingMethod'));
        }

        //Set session paymentMethod
        if (gp247_config('use_payment')) {
            $this->checkoutState()->setPaymentMethod(request('paymentMethod'));
        }

        //Set session address process
        $this->checkoutState()->setAddressProcess(request('address_process'));
        
        //Set session shippingAddress
        $this->checkoutState()->setShippingAddress(array_merge([
            'first_name'      => request('first_name'),
            'last_name'       => request('last_name'),
            'first_name_kana' => request('first_name_kana'),
            'last_name_kana'  => request('last_name_kana'),
            'email'           => request('email'),
            'country'         => request('country'),
            'city'            => request('city'),
            'district'        => request('district'),
            'ward'            => request('ward'),
            'address1'        => request('address1'),
            'address2'        => request('address2'),
            'address3'        => request('address3'),
            'phone'           => request('phone'),
            'postcode'        => request('postcode'),
            'company'         => request('company'),
            'comment'         => request('comment'),
        ], $addressResolution->values, ['address_meta' => $addressResolution->meta]));

        //Check minimum
        $service = $this->checkoutService();
        $arrErrorQty = $service->minimumShortfall($service->qtyByProduct($dataCheckout));
        if (count($arrErrorQty)) {
            return redirect(gp247_route_front('cart'))->with(['arrErrorQty' => $arrErrorQty, 'error'=> gp247_language_render('cart.have_error')]);
        }
        //End check minimum

        return redirect(gp247_route_front('checkout.confirm'))->with('step', 'checkout.confirm');
    }



    /**
     * Process front checkout confirm screen
     *
     * Step 05.1
     *
     * @param [type] ...$params
     * @return void
     */
    public function getCheckoutConfirmFront(...$params)
    {
        if (GP247_SEO_LANG) {
            $lang = $params[0] ?? '';
            gp247_lang_switch($lang);
        }
        return $this->_getCheckoutConfirm();
    }

    /**
     * Checkout screen
     *
     * Step 05.2
     *
     * @return [view]
     */
    private function _getCheckoutConfirm()
    {
        //Check shipping address
        if (
            !$this->checkoutState()->shippingAddress()
        ) {
            return redirect(gp247_route_front('cart'))->with(['error' => gp247_language_render('cart.item_notfound', ['item' => 'shippingAddress'])]);
        }
        $shippingAddress = $this->checkoutState()->shippingAddress();


        //Shipping method
        $shippingMethodData  =  null;
        if (\GP247\Shop\Shipping\ShippingCheckout::required()) {
            if (!$this->checkoutState()->shippingMethod()) {
                return redirect(gp247_route_front('cart'))->with(['error' => gp247_language_render('cart.item_notfound', ['item' => 'shippingMethod'])]);
            }

            if (!gp247_config($this->checkoutState()->shippingMethod())) {
                return redirect(gp247_route_front('cart'))->with(['error' => 'Plugin shipping invalid!']);
            }

            $shippingMethod = $this->checkoutState()->shippingMethod();
            $classShippingMethod = gp247_extension_get_namespace(type: 'Plugins', key: $shippingMethod);
            $classShippingMethod = $classShippingMethod . '\AppConfig';
            if (class_exists($classShippingMethod)) {
                $shippingMethodData = (new $classShippingMethod)->getInfo();
            }
        }

        //Payment method
        $paymentMethodData = null;
        if (gp247_config('use_payment')) {
            if (!$this->checkoutState()->paymentMethod()) {
                return redirect(gp247_route_front('cart'))->with(['error' => gp247_language_render('cart.item_notfound', ['item' => 'paymentMethod'])]);
            }
            
            if (!gp247_config($this->checkoutState()->paymentMethod())) {
                return redirect(gp247_route_front('cart'))->with(['error' => 'Plugin payment invalid!']);
            }
            
            $paymentMethod = $this->checkoutState()->paymentMethod();
            $classPaymentMethod = gp247_extension_get_namespace(type: 'Plugins', key: $paymentMethod);
            $classPaymentMethod = $classPaymentMethod . '\AppConfig';
            if (class_exists($classPaymentMethod)) {
                $paymentMethodData = (new $classPaymentMethod)->getInfo();
            }
        }

        
        //Screen confirm only active if submit from screen checkout
        if ($this->checkoutState()->step() != 'checkout.confirm') {
            return redirect(gp247_route_front('checkout'));
        }

        // Totals kept for addOrder() + one idempotency token per checkout session, so a
        // Back / refresh / double-click cannot create a second order. Rotated whenever the
        // cart or checkout is redone (see prepareCheckout / clearSession)
        // (US-LW-checkout-idempotency, ADR storefront_checkout-idempotency).
        $dataTotal = $this->checkoutService()->recomputeTotals();

        $subPath = 'screen.shop_checkout_confirm';
        $view = gp247_shop_process_view($this->GP247TemplatePath,$subPath);

        // A template does not have to own a separate confirm SCREEN: GP247Front
        // renders confirm as step 4 of the CheckoutWizard Livewire component on the
        // checkout screen, so it ships no screen.shop_checkout_confirm at all
        // (the 1.x blade went away with the core 2.0 port, commit 398bb4d).
        // Without this branch gp247_check_view() below echoes a bare "view not
        // found" and exit()s, which is what a shopper actually hit: addOrder()'s
        // price-changed guard redirects here to re-confirm, so a price moving
        // mid-checkout ended the checkout on a blank page with no order placed
        // (RISK-BIZ-price-change-mid-checkout was meant to protect them).
        // Send them to the wizard instead; the step marker stays set (and is
        // re-persisted here because processCheckout() only FLASHES it) so
        // CheckoutWizard::mount() resumes on confirm with their answers intact.
        // reflash() carries the 'price changed, please review' notice across.
        if (!view()->exists($view)) {
            $this->checkoutState()->markConfirmStep();
            session()->reflash();

            return redirect(gp247_route_front('checkout'));
        }

        gp247_check_view($view);
        return view(
            $view,
            [
                'title'              => gp247_language_render('checkout.page_title'),
                'cartItem'           => $this->checkoutState()->lines(),
                'dataTotal'          => $dataTotal,
                'paymentMethodData'  => $paymentMethodData,
                'shippingMethodData' => $shippingMethodData,
                'shippingAddress'    => $shippingAddress,
                'attributesGroup'    => ShopAttributeGroup::getListAll(),
                'layout_page'        => ShopLayoutPage::CheckoutConfirm->value,
                'breadcrumbs'        => [
                    ['url'           => '', 'title' => gp247_language_render('checkout.page_title')],
                ],
            ]
        );
    }

    /**
     * Create new order
     *
     * Step 06
     *
     * @return [redirect]
     */
    public function addOrder(Request $request)
    {
        if ($this->captchaStopsOrder($request)) {
            return redirect(gp247_route_front('checkout.captcha'))->with(['captcha_failed' => true]);
        }

        $result = $this->checkoutService()->placeOrder(CheckoutContext::fromRequest($request));
        if (!$result->isPlaced()) {
            if ($result->status === PlaceOrderResult::REPLAYED) {
                OrderResult::remember($result->orderId, false);
            }
            return $this->placeOrderRedirect($result);
        }
        OrderResult::remember($result->orderId, false);

        $paymentMethod = gp247_extension_get_namespace(type: 'Plugins', key: $this->checkoutState()->paymentMethod());
        $paymentMethod = $paymentMethod . '\Controllers\FrontController';
        //Check class exist
        if (class_exists($paymentMethod) && method_exists($paymentMethod, 'processOrder')) {
            return (new $paymentMethod)->processOrder();
        }else{
            return $this->completeOrder();
        }
    }

    /**
     * Whether the shop asks for a captcha at checkout and this submit carries no valid answer.
     * An order already placed for this checkout is not asked again: its answer was used up.
     *
     * @param Request $request
     * @return bool
     *
     * @aidlc-unit storefront
     * @aidlc-story US-storefront-checkout-captcha
     */
    private function captchaStopsOrder(Request $request): bool
    {
        $captcha = gp247_captcha_method();
        if (!$captcha || !in_array('checkout', gp247_captcha_page())) {
            return false;
        }
        $token = $this->checkoutState()->token();
        if (empty($token) || ShopOrder::where('checkout_token', $token)->exists()) {
            return false;
        }
        // Answered on the address screen of a template that still uses the page-by-page checkout.
        if ($request->session()->pull(self::CAPTCHA_PASSED) === true) {
            return false;
        }

        return Validator::make(
            ['captcha_field' => $request->input($captcha->getField())],
            ['captcha_field' => ['required', 'string', new \GP247\Core\Rules\CaptchaRule]]
        )->fails();
    }

    /**
     * The captcha on a page of its own, just before the order is placed: for a template whose
     * confirm step does not show it, and after a missing or wrong answer.
     *
     * @return mixed
     *
     * @aidlc-unit storefront
     * @aidlc-story US-storefront-checkout-captcha
     */
    public function checkoutCaptcha(...$params)
    {
        if (GP247_SEO_LANG) {
            gp247_lang_switch($params[0] ?? '');
        }
        $viewCaptcha = gp247_captcha_processview('checkout', gp247_language_render('cart.checkout'));
        if ($viewCaptcha === '' || empty($this->checkoutState()->token()) || !count($this->checkoutState()->lines() ?? [])) {
            return redirect(gp247_route_front('checkout'));
        }
        $view = gp247_shop_process_view($this->GP247TemplatePath, 'screen.shop_checkout_captcha');
        gp247_check_view($view);

        return view($view, [
            'title'       => gp247_language_render('checkout.page_title'),
            'viewCaptcha' => $viewCaptcha,
            'failed'      => (bool) session('captcha_failed'),
            'layout_page' => ShopLayoutPage::CheckoutConfirm->value,
            'breadcrumbs' => [
                ['url' => '', 'title' => gp247_language_render('checkout.page_title')],
            ],
        ]);
    }

    /**
     * Redirect of a submit that placed no new order: the order already placed for this
     * checkout (replay — no second order, no second charge), or the page and message of
     * the refusal.
     *
     * @param PlaceOrderResult $result
     * @return \Illuminate\Http\RedirectResponse
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-checkout-idempotency
     */
    private function placeOrderRedirect(PlaceOrderResult $result)
    {
        return match ($result->status) {
            // WHY nothing flashed: a flashed orderID is gone after one page, and the order may still be
            // waiting for the gateway of another tab. placeOrder() already put it in the session.
            PlaceOrderResult::REPLAYED            => redirect(gp247_route_front('order.success')),
            PlaceOrderResult::CART_EMPTY          => redirect(gp247_route_front('front.home'))->with(['error' => gp247_language_render('cart.item_empty', ['item' => 'dataCheckout'])]),
            PlaceOrderResult::LOGIN_REQUIRED      => redirect(gp247_route_front('customer.login')),
            PlaceOrderResult::TOKEN_MISSING       => redirect(gp247_route_front('cart'))->with(['error' => gp247_language_render('cart.item_notfound', ['item' => 'checkout'])]),
            PlaceOrderResult::INPUT_EMPTY         => redirect(gp247_route_front('cart'))->with(['error' => gp247_language_render('cart.item_empty', ['item' => 'data'])]),
            PlaceOrderResult::INVALID_QUANTITY    => redirect(gp247_route_front('cart'))->with(['error' => gp247_language_render('cart.have_error')]),
            PlaceOrderResult::SHIPPING_UNQUOTABLE => redirect(gp247_route_front('checkout'))->with(['error' => gp247_language_render('cart.shipping_rate_none')]),
            PlaceOrderResult::METHOD_UNAVAILABLE  => redirect(gp247_route_front('checkout'))->with(['error' => gp247_language_quickly('cart.checkout_method_unavailable', 'Choose the delivery and payment methods again: the previous choice is not available.')]),
            PlaceOrderResult::PRICE_CHANGED       => redirect(gp247_route_front('checkout.confirm'))->with(['warning' => gp247_language_render('cart.price_changed_review')]),
            default                               => redirect(gp247_route_front('cart'))->with(['error' => $result->message]),
        };
    }

    /**
     * Add to cart by method post, always use in the product page detail
     *
     * @return [redirect]
     */
    public function addToCart()
    {
        // WHY: qty was previously completely unvalidated here (relied on
        // CartItem::setQuantity()'s is_numeric check downstream) — now also
        // enforces product_qty_decimal (modification 20260705T093328, ADR-016)
        // with a friendly redirect instead of an uncaught exception.
        request()->validate(['qty' => 'required|' . gp247_qty_rule() . '|max:' . CartItem::MAX_QUANTITY]);

        $data      = request()->all();
        $data      = gp247_text_plain($data);

        $productId = $data['product_id'];
        $qty       = $data['qty'] ?? 0;

        $formAttr = $data['form_attr'] ?? [];

        // WHY the partner helper: the marketplace plugin comes in two editions and
        // either one splits the cart per vendor (ADR multi-vendor_free-pro-split).
        // The helper already knows the keys of both.
        if (gp247_store_check_multi_partner_installed() && (config('app.storeId') == GP247_STORE_ID_ROOT)) {

            $product = (new ShopProduct)->getDetail($productId);
            if (!$product) {
                return redirect()->back()
                    ->with(
                        ['error' => gp247_language_render('front.data_notfound')]
                    );
            }
            // WHY: 1-1 ownership — the product's owning store is its scalar store_id.
            $storeId = $product->store_id;
        } else {
            $storeId = config('app.storeId');
            $product = (new ShopProduct)->getDetail($productId, null, $storeId);
            if (!$product) {
                return redirect()->back()
                    ->with(
                        ['error' => gp247_language_render('front.data_notfound')]
                    );
            }
        }


        if ($product->allowSale()) {

            if ($product->attributes->count() && !$formAttr) {
                // Product have attributes but not select attribute
                return redirect()->back()
                    ->with(
                        ['error' => gp247_language_render('product.please_select_attribute')]
                    );
            }

            // WHY: never trust the add_price the client puts in form_attr — rebuild each
            // option's surcharge from shop_product_attribute so the cart/checkout/order
            // pipeline is server-authoritative (RISK-TECH-attribute-price-tampering,
            // ADR storefront_attribute-price-integrity). A false result means the client
            // sent an attribute that does not belong to this product → reject the add.
            // Every option group must be chosen: a missing one would drop its surcharge.
            $options = gp247_cart_options_complete($productId, $formAttr);
            if ($options === false) {
                return redirect()->back()
                    ->with(
                        ['error' => gp247_language_render('product.please_select_attribute')]
                    );
            }

            if ($shortage = (new Cart)->stockShortage($product, $qty)) {
                return redirect()->back()->with(['error' => $shortage]);
            }

            $dataCart = array(
                'id'      => $productId,
                'name'    => $product->name,
                'qty'     => $qty,
                'storeId' => $storeId,
            );
            $dataCart['options'] = $options;
            (new Cart)->add($dataCart);
            // WHY nextPage: this response redirects, so the event is shown on the cart page.
            \GP247\Shop\Events\CommerceEventOccurred::emit('add_to_cart', static fn () => \GP247\Shop\Tracking\CommercePayload::forProduct($product, $qty, $options), true);
            return redirect(gp247_route_front('cart'))
                ->with(
                    ['success' => gp247_language_render('cart.add_to_cart_success', ['instance' => 'cart'])]
                );
        } else {
            return redirect(gp247_route_front('cart'))
                ->with(
                    ['error' => gp247_language_render('product.dont_allow_sale', ['sku' => $product->sku])]
                );
        }
    }


    /**
     * Update product to cart
     * @param  Request $request [description]
     * @return [json]
     */
    public function updateToCart(Request $request)
    {
        if (!$request->ajax()) {
            return redirect(gp247_route_front('cart'));
        }
        $data    = request()->all();
        $id      = $data['id'] ?? '';
        $rowId   = $data['rowId'] ?? '';
        $new_qty = $data['new_qty'] ?? 0;
        $storeId = $data['storeId'] ?? config('app.storeId');
        $product = (new ShopProduct)->getDetail($id, null, $storeId);
        
        if (!$product) {
            return response()->json(
                [
                    'error' => 1,
                    'msg' => gp247_language_render('front.data_notfound'),
                ]
            );
        }
        
        if ($shortage = (new Cart)->stockShortage($product, $new_qty, $rowId)) {
            return response()->json(
                [
                    'error' => 1,
                    'msg' => $shortage,
                ]
            );
        } else {
            try {
                (new Cart)->update($rowId, ($new_qty) ? $new_qty : 0);
            } catch (\InvalidArgumentException $e) {
                // WHY: CartService::update() now enforces the whole-number qty
                // rule (ADR-016) via CartItem::setQuantity() — surface it as a
                // friendly JSON error instead of a 500.
                return response()->json([
                    'error' => 1,
                    'msg' => gp247_language_render($this->quantityErrorKey((float) $new_qty)),
                ]);
            }
            return response()->json(
                [
                    'error' => 0,
                ]
            );
        }
    }

    /**
     * @param float $qty A quantity the cart refused.
     * @return string Language key saying why.
     */
    private function quantityErrorKey(float $qty): string
    {
        return $qty > CartItem::MAX_QUANTITY || gp247_qty_decimal_enabled() ? 'cart.have_error' : 'cart.qty_must_be_whole_number';
    }

    /**
     * Process front wishlist
     *
     * @param [type] ...$params
     * @return void
     */
    public function wishlistProcessFront(...$params)
    {
        if (GP247_SEO_LANG) {
            $lang = $params[0] ?? '';
            gp247_lang_switch($lang);
        }
        return $this->_wishlist();
    }

    /**
     * Get product in wishlist
     * @return [view]
     */
    private function _wishlist()
    {
        $wishlist = (new Cart)->instance('wishlist')->content();
        $subPath = 'screen.shop_wishlist';
        $view = gp247_shop_process_view($this->GP247TemplatePath,$subPath);
        gp247_check_view($view);
        return view(
            $view,
            array(
                'title'       => gp247_language_render('cart.page_wishlist_title'),
                'description' => '',
                'keyword'     => '',
                'wishlist'    => $wishlist,
                'layout_page' => ShopLayoutPage::Wishlist->value,
                'breadcrumbs' => [
                    ['url'    => '', 'title' => gp247_language_render('cart.page_wishlist_title')],
                ],
            )
        );
    }

    /**
     * Process front compare
     *
     * @param [type] ...$params
     * @return void
     */
    public function compareProcessFront(...$params)
    {
        if (GP247_SEO_LANG) {
            $lang = $params[0] ?? '';
            gp247_lang_switch($lang);
        }
        return $this->_compare();
    }

    /**
     * Get product in compare
     * @return [view]
     */
    private function _compare()
    {
        $compare = (new Cart)->instance('compare')->content();

        $subPath = 'screen.shop_compare';
        $view = gp247_shop_process_view($this->GP247TemplatePath,$subPath);
        gp247_check_view($view);
        return view(
            $view,
            array(
                'title'       => gp247_language_render('cart.page_compare_title'),
                'description' => '',
                'keyword'     => '',
                'compare'     => $compare,
                'layout_page' => ShopLayoutPage::Compare->value,
                'breadcrumbs' => [
                    ['url'    => '', 'title' => gp247_language_render('cart.page_compare_title')],
                ],
            )
        );
    }


    /**
     * Process front compare
     *
     * @param [type] ...$params
     * @return void
     */
    public function clearCartProcessFront(...$params)
    {
        if (GP247_SEO_LANG) {
            $lang = $params[0] ?? '';
            $instance = $params[1] ?? 'cart';
            gp247_lang_switch($lang);
        } else {
            $instance = $params[0] ?? 'cart';
        }
        return $this->_clearCart($instance);
    }


    /**
     * Clear all cart
     * @return [redirect]
     */
    private function _clearCart($instance = 'cart')
    {
        if (SameSiteRequest::mayChange(request())) {
            (new Cart)->instance($instance)->destroy();
        }
        return redirect($this->listPageUrl($instance));
    }

    /**
     * URL of the page that lists a cart instance — where remove/clear send the shopper back.
     *
     * WHY a map and not gp247_route_front($instance): only the cart page is named after its
     * instance; wishlist/compare are cart.wishlist / cart.compare. An unknown name made the
     * helper fall back to the current URL — the remove/clear link itself — so the browser
     * looped until "too many redirects".
     *
     * @param string $instance 'cart'|'default'|'wishlist'|'compare'
     * @return string
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-004
     */
    private function listPageUrl($instance): string
    {
        $pages = ['wishlist' => 'cart.wishlist', 'compare' => 'cart.compare'];

        return gp247_route_front($pages[$instance] ?? 'cart');
    }

    /**
     * Process front remove item cart
     *
     * @param [type] ...$params
     * @return void
     */
    public function removeItemProcessFront(...$params)
    {
        if (GP247_SEO_LANG) {
            $lang = $params[0] ?? '';
            $instance = $params[1] ?? 'cart';
            $id = $params[2] ?? '';
            gp247_lang_switch($lang);
        } else {
            $instance = $params[0] ?? 'cart';
            $id = $params[1] ?? '';
        }
        return $this->_removeItem($instance, $id);
    }


    /**
     * Remove item from cart
     * @return [redirect]
     */
    private function _removeItem($instance = 'cart', $id = null)
    {
        if ($id === null || !SameSiteRequest::mayChange(request())) {
            return redirect($this->listPageUrl($instance));
        }
        if (array_key_exists($id, (new Cart)->instance($instance)->content()->toArray())) {
            (new Cart)->instance($instance)->remove($id);
        }
        return redirect($this->listPageUrl($instance));
    }

    
    /**
     * Complete order
     *
     * Step 07
     *
     * @return [redirect]
     */
    public function completeOrder()
    {
        $orderID = $this->checkoutService()->complete();
        if ($orderID === null) {
            return redirect(gp247_route_front('front.home', ['error' => 'Error Order ID!']));
        }

        OrderResult::remember($orderID, true);

        // WHY orderCompleted: only this path (and the payment plugins that call it) finishes
        // an order; a replayed confirm also lands on the thank-you page and must not count
        // as a purchase (US-LW-commerce-tracking-events).
        return redirect(gp247_route_front('order.success'))->with(['orderID' => $orderID, 'orderCompleted' => (string) $orderID]);
    }

    /**
     * Cancel the in-flight order after the customer aborts at the gateway.
     *
     * WHY changeStatus() and not a raw update: the raw `status = 4` write this
     * used to do skipped restock, history, events and hooks entirely — the
     * goods of a gateway-cancelled order never came back to stock
     * (RISK-BIZ-cancel-path-bypass-restock). Entering Canceled is never
     * refused, so this path needs no failure branch.
     *
     * @return \Illuminate\Http\RedirectResponse
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-order-cancel-restock
     * @aidlc-adr shop-admin_order-cancel-vs-delete
     */
    public function cancelOrder()
    {
        // Paying an existing order again: the gateway did not open, the order stays payable.
        if (request()->attributes->get(OrderResult::PAY_AGAIN)) {
            return redirect(gp247_route_front('order.success'))
                ->with('error', gp247_language_quickly('checkout.pay_again_failed', 'The payment page could not be opened. Your order is kept; please try again.'));
        }
        $this->checkoutService()->cancel();
        return redirect(gp247_route_front('front.home'))->with('error', 'Payment cancelled');
    }


    /**
     * Take the shopper to the gateway of the order they already placed and did not pay.
     *
     * @return mixed Whatever the gateway plugin answers (a redirect), or the result page.
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-order-result-page
     * @aidlc-adr storefront_order-result-and-pay-again
     */
    public function payOrder()
    {
        $result = OrderResult::current($this->checkoutState()->orderId());
        if ($result === null || !$result->canPay) {
            return redirect(gp247_route_front('order.success'));
        }
        $order = $result->order;
        $state = $this->checkoutState();
        if ((string) $state->orderId() !== (string) $order->id) {
            // Another checkout was started since: its lines and coupons are not those of this order.
            $this->clearSession();
        }
        // What the plugin and the completion of the order read.
        $state->setOrderId($order->id);
        $state->setPaymentMethod((string) $order->payment_method);
        $state->setStoreId((string) $order->store_id);
        request()->attributes->set(OrderResult::PAY_AGAIN, true);

        $gateway = OrderResult::gatewayController($order);

        return (new $gateway)->processOrder();
    }

    /**
     * Whether the order of this checkout is still to be paid at its gateway.
     *
     * @return bool
     *
     * @aidlc-story US-LW-order-result-page
     */
    private function orderWaitsForPayment(): bool
    {
        $orderId = $this->checkoutState()->orderId();

        return $orderId && OrderResult::current($orderId)?->state === OrderResult::UNPAID;
    }

    /**
     * Process front page order success
     *
     * Step 08.1
     *
     * @param [type] ...$params
     * @return void
     */
    public function orderSuccessProcessFront(...$params)
    {
        if (GP247_SEO_LANG) {
            $lang = $params[0] ?? '';
            gp247_lang_switch($lang);
        }
        return $this->_orderSuccess();
    }

    /**
     * Page order success
     *
     * Step 08.2
     *
     * @return  [view]
     */
    private function _orderSuccess()
    {
        $result = OrderResult::current($this->checkoutState()->orderId());
        if ($result === null) {
            return redirect(gp247_route_front('front.home'));
        }
        if (!$this->checkoutState()->orderId()) {
            // A reload: templates read the number from session('orderID'), for this page only.
            session()->now('orderID', $result->order->id);
        }
        $orderInfo = $result->order->loadMissing('details')->toArray();
        // WHY only right after completeOrder(): its flash marker is gone on a reload, and a
        // replayed confirm (Back from a gateway) reaches this page without completing the
        // order (purchase once per order — ADR tracking-consent_commerce-event-contract §5).
        $justCompleted = (string) session('orderCompleted') === (string) ($orderInfo['id'] ?? '');
        if ($justCompleted || (string) session(self::SESSION_PURCHASE_WAITING) === (string) $orderInfo['id']) {
            // WHY wait: a gateway may send the shopper back before (or without) taking the money,
            // and an order nobody paid is no revenue. The mark lets a later visit report it.
            $order = ShopOrder::find($orderInfo['id']);
            if ($order !== null && $order->paysOnline() && !$order->isPaidInFull()) {
                session([self::SESSION_PURCHASE_WAITING => (string) $order->id]);
            } else {
                session()->forget(self::SESSION_PURCHASE_WAITING);
                \GP247\Shop\Events\CommerceEventOccurred::emit('purchase', static fn () => \GP247\Shop\Tracking\CommercePayload::forOrder($orderInfo));
            }
        }
        $subPath = 'screen.shop_order_success';
        $view = gp247_shop_process_view($this->GP247TemplatePath,$subPath);
        gp247_check_view($view);
        $title = match ($result->state) {
            OrderResult::UNPAID   => gp247_language_quickly('checkout.unpaid_title', 'Order not paid yet'),
            OrderResult::CANCELED => gp247_language_quickly('checkout.canceled_title', 'Order cancelled'),
            default               => gp247_language_render('checkout.success_title'),
        };
        return view(
            $view,
            [
                'title'       => $title,
                'orderInfo'   => $orderInfo,
                'orderResult' => $result,
                'layout_page' => ShopLayoutPage::OrderSuccess->value,
                'breadcrumbs' => [
                    ['url'    => '', 'title' => $title],
                ],
            ]
        );
    }

    /**
     * Checkout state of this request (the session on the web).
     *
     * @return \GP247\Shop\Services\Checkout\CheckoutState
     */
    private function checkoutState(): \GP247\Shop\Services\Checkout\CheckoutState
    {
        return app(\GP247\Shop\Services\Checkout\CheckoutState::class);
    }

    /**
     * Checkout rules working on this request's checkout state.
     *
     * @return CheckoutService
     */
    private function checkoutService(): CheckoutService
    {
        return app(CheckoutService::class);
    }

    /**
     * Clear session
     */
    private function clearSession()
    {
        // Methods, totals, lines, store, order data, the idempotency token (rotated — a new
        // checkout gets a fresh one) and the shipping rate snapshot + quotes; the address,
        // step and address_process stay.
        $this->checkoutService()->clear();
    }
}
