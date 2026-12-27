<?php

namespace GP247\Shop\Front\Livewire;

use GP247\Core\Models\AdminCountry;
use GP247\Front\Livewire\BaseFrontComponent;
use GP247\Shop\Front\Contracts\CheckoutTotalMethod;
use GP247\Shop\Models\ShopAttributeGroup;
use GP247\Shop\Services\CartItem;
use GP247\Shop\Services\Checkout\CheckoutService;
use GP247\Shop\Services\Checkout\CheckoutState;
use GP247\Shop\Shipping\Data\RateRequest;
use GP247\Shop\Shipping\Data\RateSnapshot;
use GP247\Shop\Shipping\RateRequestFactory;
use GP247\Shop\Shipping\RateService;
use GP247\Shop\Shipping\ShippingCheckout;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

/**
 * Livewire wizard component for the checkout flow (US-LW-006).
 *
 * Manages a 4-step wizard (address → shipping → payment → confirm).
 * On reaching the confirm step, the component commits wizard state to session
 * so the existing addOrder() controller can read from it unchanged (ADR-010).
 *
 * Steps shown conditionally:
 *   - "shipping" only when gp247_config('use_shipping') is truthy.
 *   - "payment"  only when gp247_config('use_payment') is truthy.
 *
 * Extends BaseFrontComponent (ADR-011): the view is resolved through the
 * active template first, falling back to this package's default view, so a
 * Template Developer can override the HTML without touching this class.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-LW-006
 * @aidlc-adr ADR-010, ADR-011
 */
class CheckoutWizard extends BaseFrontComponent
{
    /** Session key of the unfinished checkout (one of SessionCheckoutState::WIZARD_KEYS). */
    private const DRAFT_KEY = 'checkoutDraft';

    /** Typed fields kept in the draft and read back from a committed checkout. */
    private const DRAFT_FIELDS = [
        'first_name', 'last_name', 'first_name_kana', 'last_name_kana', 'email', 'phone', 'city', 'district', 'ward',
        'address1', 'address2', 'address3', 'postcode', 'country', 'company', 'comment',
    ];

    /** @var string Current wizard step: address|shipping|payment|confirm */
    public string $step = 'address';

    // Address fields — snake_case to match gp247_order_mapping_validate() keys directly.
    public string $first_name      = '';
    public string $last_name       = '';
    public string $first_name_kana = '';
    public string $last_name_kana  = '';
    public string $email           = '';
    public string $phone           = '';
    // City/district precede address1 (canonical order); both default OFF via config.
    public string $city            = '';
    public string $district        = '';
    // Ward (phuong/xa) — default OFF via config customer_ward (US-CMP-address-ward).
    public string $ward            = '';
    public string $address1        = '';
    public string $address2        = '';
    public string $address3        = '';
    public string $postcode        = '';
    public string $country         = '';
    public string $company         = '';
    public string $comment         = '';

    /**
     * Codes of the address fields chosen from an address plugin's lists, keyed by
     * field name (city, ward…). Sent by the browser, so never trusted: the server
     * checks them when the address step is left (US-shop-address-server-normalize).
     *
     * @var array<string, string>
     */
    public array $addressCodes = [];

    /**
     * Codes the address plugin confirmed for the address in the form — what the order
     * will store as `address_meta`. Server state only.
     *
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $addressMeta = null;

    /** @var string Saved-address ID being applied, 'new', or '' (manual entry). */
    public string $address_process = '';

    /**
     * Selected shipping rate id: the plugin key, or "<pluginKey>:<service>" when the
     * carrier offers several services. session('shippingMethod') always holds the
     * plugin key (US-shop-shipping-rate-snapshot).
     *
     * @var string
     */
    public string $shippingMethod = '';

    /**
     * Rates quoted for the current address, keyed by rate id (RateSnapshot::toArray()).
     *
     * WHY locked: prices are server state — a client must never write them
     * (shipping price integrity, review 2026-10-17).
     *
     * @var array<string, array<string, mixed>>
     */
    #[Locked]
    public array $shippingRates = [];

    /** @var array<string, mixed> RateRequest::toArray() the rates were quoted for. */
    #[Locked]
    public array $shippingRateRequest = [];

    /** @var bool Rates were quoted for the current address. */
    #[Locked]
    public bool $shippingQuoted = false;

    /** @var string Message shown when no carrier can serve the address. */
    public string $shippingRateError = '';

    /** @var string Selected payment plugin key. */
    public string $paymentMethod = '';

    /**
     * Per-plugin input for total-method plugins (coupon/point), keyed by plugin key
     * (e.g. ['ShopDiscount' => ['code' => 'SUMMER']]). Bound by the plugin's checkout
     * fragment via wire:model. See ADR-storefront-checkout-total-method-contract.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $totalPayload = [];

    /**
     * Per-plugin apply/remove result, keyed by plugin key
     * (['error' => 0|1, 'msg' => string]). The fragment renders this as feedback.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $totalMessages = [];

    /**
     * Mount: pre-fill address from the authenticated customer's default address.
     * Guests start with empty fields.
     */
    public function mount(): void
    {
        // A shopper sent back here mid-checkout already answered every step, and
        // those answers are in session: resume on confirm instead of dropping them
        // at an empty address form. Happens when the confirm route has no screen
        // for this template (ShopCartController::_getCheckoutConfirm) — e.g. after
        // addOrder() bounces them to re-confirm a price that moved.
        if ($this->resumeCommittedCheckout() || $this->resumeDraft()) {
            return;
        }

        $customer = customer()->user();
        if (!$customer) {
            return;
        }

        $address = $this->checkoutService()->defaultAddress($customer);
        foreach (['first_name', 'last_name', 'first_name_kana', 'last_name_kana', 'email', 'phone', 'city', 'district',
            'ward', 'address1', 'address2', 'address3', 'postcode', 'country', 'company'] as $field) {
            $this->{$field} = (string) ($address[$field] ?? '');
        }
    }

    /**
     * Populate address fields from a saved customer address.
     * Guests are silently ignored; unknown IDs are ignored.
     *
     * @param string $id Saved-address PK, 'new', or ''.
     */
    public function selectAddress(string $id): void
    {
        $cleanId               = (string) gp247_text_plain(data: $id, stripTags: true);
        $this->address_process = $cleanId;

        if ($cleanId === '' || $cleanId === 'new') {
            return;
        }

        $customer = customer()->user();
        if (!$customer) {
            return;
        }

        $address = $customer->addresses()->find($cleanId);
        if (!$address) {
            return;
        }

        $this->first_name      = (string) ($address->first_name      ?? '');
        $this->last_name       = (string) ($address->last_name       ?? '');
        $this->first_name_kana = (string) ($address->first_name_kana ?? '');
        $this->last_name_kana  = (string) ($address->last_name_kana  ?? '');
        $this->phone           = (string) ($address->phone           ?? '');
        $this->city            = (string) ($address->city            ?? '');
        $this->district        = (string) ($address->district        ?? '');
        $this->ward            = (string) ($address->ward            ?? '');
        $this->address1        = (string) ($address->address1        ?? '');
        $this->address2        = (string) ($address->address2        ?? '');
        $this->address3        = (string) ($address->address3        ?? '');
        $this->postcode        = (string) ($address->postcode        ?? '');
        $this->country         = (string) ($address->country         ?? '');
        // WHY: codes picked for the previous address must not be sent with this one; the
        // saved names are matched again when the step is left.
        $this->addressCodes    = [];
        $this->addressMeta     = null;
    }

    /**
     * Select a shipping rate and immediately persist it to session so
     * ShopOrderTotal::processDataTotal() bills exactly the quoted price on the
     * confirm step: the rate snapshot goes to session('shippingRate'), the plugin
     * key to session('shippingMethod') (US-shop-shipping-rate-snapshot).
     *
     * @param string $key Rate id ('<pluginKey>' or '<pluginKey>:<service>').
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-006
     * @aidlc-story US-shop-shipping-rate-snapshot
     */
    public function selectShipping(string $key): void
    {
        $this->shippingMethod = (string) gp247_text_plain(data: $key, stripTags: true);
        // Only a rate quoted for this address can be chosen; placeOrder() checks again.
        if ($this->shippingQuoted && !array_key_exists($this->shippingMethod, $this->shippingRates)) {
            $this->shippingMethod = '';
            ShippingCheckout::forget();
            $this->checkoutState()->setShippingMethod('');

            return;
        }

        // The snapshot is re-derived on the server for the address and cart as they are
        // NOW (session-cached quote: no extra carrier call) — never taken from component
        // state the browser round-trips.
        if ($this->shippingQuoted) {
            $request = $this->currentRateRequest();
            $snapshot = RateService::instance()->find($request, $this->shippingMethod);
            if ($snapshot !== null) {
                ShippingCheckout::remember($snapshot, $request);
            } else {
                ShippingCheckout::forget();
            }
        }
        // WHY: processDataTotal() reads session('shippingMethod') — must be set before confirm render.
        $this->checkoutState()->setShippingMethod($this->pluginKeyOf($this->shippingMethod));
        $this->saveDraft();
    }

    /**
     * Plugin key of a rate id (the part before ':' when the carrier has several services).
     *
     * @param string $rateId Rate id.
     * @return string
     */
    private function pluginKeyOf(string $rateId): string
    {
        $known = $this->shippingRates[$rateId]['plugin_key'] ?? null;
        if (is_string($known) && $known !== '') {
            return $known;
        }

        return explode(':', $rateId, 2)[0];
    }

    /**
     * Quote every enabled carrier for the address being entered (not yet committed to
     * session) and the checkout cart. A previously chosen rate quoted for a different
     * request is dropped so the shopper chooses again (US-shop-shipping-checkout-rates).
     *
     * @return void
     *
     * @aidlc-unit storefront
     * @aidlc-story US-shop-shipping-checkout-rates
     */
    private function quoteShippingRates(): void
    {
        $request = $this->currentRateRequest();
        $answer = RateService::instance()->quote($request);

        $this->shippingRates = array_map(static fn (RateSnapshot $s): array => $s->toArray(), $answer['rates']);
        $this->shippingRateRequest = $request->toArray();
        $this->shippingQuoted = true;
        $this->shippingRateError = $answer['rates'] === [] ? (string) gp247_language_render('cart.shipping_rate_none') : '';

        $chosen = ShippingCheckout::snapshot();
        if ($chosen !== null && !$chosen->matches($request)) {
            ShippingCheckout::forget();
        }
        if ($this->shippingMethod !== '' && !array_key_exists($this->shippingMethod, $this->shippingRates)) {
            $this->shippingMethod = '';
        }
    }

    /**
     * @return RateRequest The parcel for the address being entered and the checkout cart.
     */
    private function currentRateRequest(): RateRequest
    {
        return RateRequestFactory::fromCheckout(
            $this->addressBlock(),
            // WHY collect(): in the request that opens the page the lines are a Collection, later an array;
            // a cast would turn the Collection into its inner properties.
            collect($this->checkoutState()->lines() ?? [])->all(),
            ShippingCheckout::storeId(),
            $this->paymentMethod,
        );
    }

    /**
     * The address being entered, in the shop's address-block shape.
     *
     * @return array<string, string>
     */
    private function addressBlock(): array
    {
        return [
            'first_name' => $this->first_name,
            'last_name'  => $this->last_name,
            'email'      => $this->email,
            'phone'      => $this->phone,
            'city'       => $this->city,
            'district'   => $this->district,
            'ward'       => $this->ward,
            'address1'   => $this->address1,
            'address2'   => $this->address2,
            'address3'   => $this->address3,
            'postcode'   => $this->postcode,
            'country'    => $this->country,
            'company'    => $this->company,
        ];
    }

    /**
     * Select a payment plugin.
     *
     * @param string $key Plugin key (e.g. 'payment_cod').
     */
    public function selectPayment(string $key): void
    {
        $this->paymentMethod = (string) gp247_text_plain(data: $key, stripTags: true);
        $this->saveDraft();
    }

    /**
     * Checkout state of this request (the session on the web).
     *
     * WHY a method, not a property: Livewire would try to serialise a public property
     * into the component snapshot.
     *
     * @return CheckoutState
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-006
     */
    private function checkoutState(): CheckoutState
    {
        return app(CheckoutState::class);
    }

    /**
     * Checkout rules working on this request's checkout state (method, not property: see checkoutState()).
     *
     * @return CheckoutService
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-006
     */
    private function checkoutService(): CheckoutService
    {
        return app(CheckoutService::class);
    }

    /**
     * Restore a checkout already committed to session and land on the confirm step.
     *
     * WHY the fields are copied back: the confirm step prints the address from THIS
     * component's properties, not from session, so setting $step alone would show a
     * confirmed order with a blank address. Mirror of commitToSession().
     *
     * Guarded on the same step marker the plain controller flow uses, so a shopper
     * who merely revisits /checkout still starts at step 1.
     *
     * @return bool True when the session held a committed checkout.
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-006
     */
    private function resumeCommittedCheckout(): bool
    {
        $address = $this->checkoutState()->shippingAddress();

        if ($this->checkoutState()->step() !== 'checkout.confirm' || !is_array($address) || $address === []) {
            return false;
        }

        foreach (self::DRAFT_FIELDS as $field) {
            $this->{$field} = (string) ($address[$field] ?? '');
        }

        $this->shippingMethod  = (string) ($this->checkoutState()->shippingMethod() ?? '');
        $chosen = ShippingCheckout::snapshot();
        if ($chosen !== null && $chosen->pluginKey === $this->shippingMethod) {
            $this->shippingMethod = $chosen->rateId;
            $this->shippingRates = [$chosen->rateId => $chosen->toArray()];
        }
        $this->paymentMethod   = (string) ($this->checkoutState()->paymentMethod() ?? '');
        $this->address_process = (string) ($this->checkoutState()->addressProcess() ?? '');
        $this->step = 'confirm';
        // The marker has done its job: from here the draft says which step the shopper is on.
        session()->forget('step');
        $this->saveDraft();

        return true;
    }

    /**
     * Keep what the shopper entered so far, so a reload comes back to the same step. Written once
     * the address step has been left; dropped with the checkout (SessionCheckoutState::WIZARD_KEYS).
     *
     * @return void
     *
     * @aidlc-story US-LW-checkout-resume
     */
    private function saveDraft(): void
    {
        if ($this->step === 'address' && !session()->has(self::DRAFT_KEY)) {
            return;
        }
        $draft = ['step' => $this->step, 'shippingMethod' => $this->shippingMethod, 'paymentMethod' => $this->paymentMethod,
            'address_process' => $this->address_process, 'addressCodes' => $this->addressCodes];
        foreach (self::DRAFT_FIELDS as $field) {
            $draft['fields'][$field] = $this->{$field};
        }
        session([self::DRAFT_KEY => $draft]);
    }

    /**
     * Put a reloaded page back where the shopper was. Every choice is checked again: rates are
     * quoted anew (from the session cache when nothing changed) and a choice the shop no longer
     * offers sends the shopper to the step that asks for it.
     *
     * @return bool True when there was something to resume.
     *
     * @aidlc-story US-LW-checkout-resume
     */
    private function resumeDraft(): bool
    {
        $draft = session(self::DRAFT_KEY);
        if (!is_array($draft) || !is_array($draft['fields'] ?? null)) {
            return false;
        }
        foreach (self::DRAFT_FIELDS as $field) {
            $this->{$field} = (string) ($draft['fields'][$field] ?? '');
        }
        $this->address_process = (string) ($draft['address_process'] ?? '');
        $this->addressCodes = (array) ($draft['addressCodes'] ?? []);
        $this->paymentMethod = (string) ($draft['paymentMethod'] ?? '');
        $this->shippingMethod = (string) ($draft['shippingMethod'] ?? '');

        $this->step = $step = (string) ($draft['step'] ?? '');
        if (!in_array($step, ['shipping', 'payment', 'confirm'], true) || !$this->normalizeAddress()) {
            $this->step = 'address';

            return true;
        }
        if ($this->needsShipping()) {
            $this->quoteShippingRates();
            if ($this->shippingMethod !== '') {
                $this->selectShipping($this->shippingMethod);
            }
            if ($this->shippingMethod === '') {
                $this->step = 'shipping';

                return true;
            }
        } elseif ($step === 'shipping') {
            $step = gp247_config('use_payment') ? 'payment' : 'confirm';
        }
        if ($step === 'confirm' && gp247_config('use_payment')
            && !array_key_exists($this->paymentMethod, gp247_extension_get_via_code(code: 'payment'))) {
            $step = 'payment';
        }
        if ($step === 'payment' && !gp247_config('use_payment')) {
            $step = 'confirm';
        }
        $this->step = $step;
        if ($step === 'confirm') {
            $this->commitToSession();
        }
        $this->saveDraft();

        return true;
    }

    /**
     * Validate the current step and advance to the next one.
     * Commits all wizard state to session when reaching the confirm step.
     */
    public function nextStep(): void
    {
        match ($this->step) {
            'address'  => $this->advanceFromAddress(),
            'shipping' => $this->advanceFromShipping(),
            'payment'  => $this->advanceFromPayment(),
            default    => null,
        };
        $this->saveDraft();
    }

    /**
     * Return to the previous step.
     */
    public function prevStep(): void
    {
        $this->step = match ($this->step) {
            'confirm'  => gp247_config('use_payment')  ? 'payment'  : ($this->needsShipping() ? 'shipping' : 'address'),
            'payment'  => $this->needsShipping() ? 'shipping' : 'address',
            'shipping' => 'address',
            default    => 'address',
        };
        $this->saveDraft();
    }

    // -------------------------------------------------------------------------
    // Private: step advancement helpers
    // -------------------------------------------------------------------------

    /**
     * Validate address fields and move to the next step.
     * When the next step is confirm (both plugins disabled), also commits to session.
     */
    private function advanceFromAddress(): void
    {
        $dataMap = gp247_order_mapping_validate($this->country !== '' ? $this->country : null);
        $rules   = array_filter(
            $dataMap['validate'],
            fn(string $k): bool => !in_array($k, ['shippingMethod', 'paymentMethod'], true),
            ARRAY_FILTER_USE_KEY
        );
        $this->validate($rules, $dataMap['messages']);
        if (!$this->normalizeAddress()) {
            return;
        }

        $next = $this->nextStepId();
        if ($next === 'shipping') {
            $this->quoteShippingRates();
        }
        if ($next === 'confirm' && !$this->commitToSession()) {
            return;
        }
        $this->step = $next;
    }

    /**
     * Checks the address against the address plugin of its country: the plugin's names
     * replace what the browser sent and the confirmed codes are kept for the order. A
     * value outside the plugin's list is reported on its field. Without a plugin (or
     * when it fails) the address is kept as typed.
     *
     * @return bool False when a field was refused.
     *
     * @aidlc-unit storefront
     * @aidlc-story US-shop-address-server-normalize
     */
    private function normalizeAddress(): bool
    {
        $input = [];
        foreach (\GP247\Shop\Address\AddressForm::FIELD_ORDER as $field) {
            $input[$field] = (string) $this->{$field};
            $code = $this->addressCodes[$field] ?? '';
            $input[$field . '_code'] = is_scalar($code) ? (string) $code : '';
        }
        $resolution = \GP247\Shop\Address\AddressService::make()->normalize(
            null,
            $this->country !== '' ? $this->country : null,
            $input,
            \GP247\Shop\Address\AddressForm::CONTEXT_CHECKOUT
        );
        if (!$resolution->passes()) {
            foreach ($resolution->errors as $field => $message) {
                $this->addError($field, $message);
            }

            return false;
        }
        foreach ($resolution->values as $field => $value) {
            $this->{$field} = $value;
        }
        $this->addressMeta = $resolution->meta;

        return true;
    }

    /**
     * Validate shipping selection and move to the next step.
     */
    private function advanceFromShipping(): void
    {
        if ($this->needsShipping()) {
            $this->validate(['shippingMethod' => ['required', Rule::in(array_keys($this->shippingRates))]]);
        }

        $next = $this->nextStepId();
        if ($next === 'confirm') {
            if (!$this->commitToSession()) {
                return;
            }
        } else {
            // Persist early so processDataTotal() can read it on confirm.
            $this->checkoutState()->setShippingMethod($this->pluginKeyOf($this->shippingMethod));
        }
        $this->step = $next;
    }

    /**
     * Validate payment selection, commit all state to session, and go to confirm.
     */
    private function advanceFromPayment(): void
    {
        if (gp247_config('use_payment')) {
            $this->validate(['paymentMethod' => ['required', Rule::in(array_keys(gp247_extension_get_via_code(code: 'payment')))]]);
        }
        if (!$this->commitToSession()) {
            return;
        }
        $this->step = 'confirm';
    }

    /**
     * Whether the cart being checked out has anything to deliver.
     *
     * @return bool
     *
     * @aidlc-story US-LW-checkout-nothing-to-ship
     */
    private function needsShipping(): bool
    {
        return \GP247\Shop\Shipping\ShippingCheckout::required($this->checkoutState()->lines() ?? []);
    }

    /**
     * Determine the next step based on enabled plugins.
     */
    private function nextStepId(): string
    {
        return match ($this->step) {
            'address'  => $this->needsShipping() ? 'shipping' : (gp247_config('use_payment') ? 'payment' : 'confirm'),
            'shipping' => gp247_config('use_payment') ? 'payment' : 'confirm',
            'payment'  => 'confirm',
            default    => 'confirm',
        };
    }

    /**
     * Write all wizard state to session so the addOrder() controller can read it
     * via session() calls without any modification (ADR-010 Hybrid Strangler).
     *
     * The address is checked against the address plugin once more here: the address
     * fields are public, so they may have changed after the address step was left, and
     * the codes written to the session must be those of exactly this address.
     *
     * @return bool False when the address was refused — the wizard is back on the address step.
     */
    private function commitToSession(): bool
    {
        if (!$this->normalizeAddress()) {
            $this->step = 'address';

            return false;
        }
        $c = fn(string $v): string => (string) gp247_text_plain(data: $v, stripTags: true);

        $state = $this->checkoutState();
        $state->setShippingMethod($this->needsShipping() ? $c($this->pluginKeyOf($this->shippingMethod)) : '');
        $state->setPaymentMethod($c($this->paymentMethod));
        $state->setAddressProcess($c($this->address_process));
        $state->setShippingAddress([
            'first_name'      => $c($this->first_name),
            'last_name'       => $c($this->last_name),
            'first_name_kana' => $c($this->first_name_kana),
            'last_name_kana'  => $c($this->last_name_kana),
            'email'           => $c($this->email),
            'phone'           => $c($this->phone),
            'city'            => $c($this->city),
            'district'        => $c($this->district),
            'ward'            => $c($this->ward),
            'address1'        => $c($this->address1),
            'address2'        => $c($this->address2),
            'address3'        => $c($this->address3),
            'postcode'        => $c($this->postcode),
            'country'         => $c($this->country),
            'company'         => $c($this->company),
            'comment'         => $c($this->comment),
            // Codes confirmed by the address plugin for exactly this address (null without one).
            'address_meta'    => $this->addressMeta,
        ]);

        // WHY: processDataTotal() depends on session('shippingMethod') being set.
        $this->recomputeTotals();

        return true;
    }

    // -------------------------------------------------------------------------
    // Total-method plugins (coupon/point) — L1/L2 of the checkout total contract.
    // See ADR-storefront-checkout-total-method-contract.
    // -------------------------------------------------------------------------

    /**
     * Recompute session('dataTotal') from the current session('totalMethod') /
     * shipping / payment state. Shared by commitToSession() and apply/removeTotal().
     *
     * @return void
     */
    private function recomputeTotals(): void
    {
        // Also stamps the idempotency token of this checkout session (same call as the plain
        // controller confirm step); prepareCheckout()/clearSession() rotate it
        // (US-LW-checkout-idempotency, ADR storefront_checkout-idempotency).
        $this->checkoutService()->recomputeTotals();
    }

    /**
     * Apply a total-method plugin from its checkout fragment (e.g. a coupon code).
     * Guarded: the key must be an active total plugin implementing the contract;
     * the payload is sanitised before delegation. Totals recompute reactively.
     *
     * @param string $key Plugin key (e.g. 'ShopDiscount').
     * @return void
     */
    public function applyTotal(string $key): void
    {
        $plugin = $this->resolveTotalPlugin($key);
        if ($plugin === null) {
            return;
        }

        $payload = (array) ($this->totalPayload[$key] ?? []);
        $payload = (array) gp247_text_plain(data: $payload);

        $this->totalMessages[$key] = $plugin->checkoutApply($payload);
        $this->recomputeTotals();
    }

    /**
     * Remove a previously applied total-method plugin from the order.
     *
     * @param string $key Plugin key (e.g. 'ShopDiscount').
     * @return void
     */
    public function removeTotal(string $key): void
    {
        $plugin = $this->resolveTotalPlugin($key);
        if ($plugin === null) {
            return;
        }

        $plugin->checkoutRemove();
        unset($this->totalMessages[$key], $this->totalPayload[$key]);
        $this->recomputeTotals();
    }

    /**
     * Active total-method plugins, keyed by plugin key.
     *
     * WHY dual-read: the total-method group's configCode was renamed "Total" -> "Promotion"
     * (modification 20260904T225634). We read the new code first and union the legacy "Total"
     * so third-party plugins still declaring "Total" (and installs not yet migrated) keep
     * working; a one-time deprecation warning nudges the migration. NOTE: this is the plugin
     * configCode, unrelated to the order-total line code 'total' in shop_order_total.
     *
     * @return array<string, array<string,mixed>> Merged plugin rows (Promotion wins on collision).
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-006
     * @aidlc-adr storefront_checkout-total-method-contract
     */
    private function activeTotalMethodPlugins(): array
    {
        // Single source of truth for total-method discovery (dual-read Promotion ∪ legacy
        // Total + deprecation warning) shared with ShopCartController's checkout data-prep.
        return gp247_shop_total_method_modules();
    }

    /**
     * Resolve a total plugin's AppConfig instance for a mutating action, or null.
     * Whitelist: the key must be an active total-method plugin (configCode "Promotion",
     * legacy "Total") whose AppConfig implements CheckoutTotalMethod. This is the security
     * boundary for the client-supplied $key on applyTotal/removeTotal.
     *
     * @param string $key
     * @return CheckoutTotalMethod|null
     */
    private function resolveTotalPlugin(string $key): ?CheckoutTotalMethod
    {
        return $this->checkoutService()->totalPlugin($key);
    }

    /**
     * Load active total-method plugins for the confirm step's total-method zone.
     * Each entry: ['info' => getInfo(), 'view' => checkoutView()]. A total plugin
     * that does not implement the contract is hidden + logged (v1 not upgraded) —
     * RISK-MAINT-plugin-total-v1-hidden.
     *
     * @return array<string, array{info: array<string,mixed>, view: string|null}>
     */
    private function loadTotalPlugins(): array
    {
        $modules = $this->activeTotalMethodPlugins();
        $sources = gp247_extension_get_all_local(type: 'Plugins');
        $result  = [];

        foreach ($modules as $module) {
            $key = $module['key'];
            if (!array_key_exists($key, $sources)) {
                continue;
            }

            $class = $sources[$key] . '\AppConfig';
            if (!class_exists($class)) {
                continue;
            }

            if (!is_subclass_of($class, CheckoutTotalMethod::class)) {
                // WHY: legacy total plugin (v1) — its jQuery ::render/::script is dead
                // under the Livewire checkout; hide but log so it can be traced/upgraded.
                Log::warning('[GP247 checkout] total-method plugin "' . $key . '" does not implement ' . CheckoutTotalMethod::class . ' — hidden from checkout until upgraded.');
                continue;
            }

            $instance = new $class;
            $result[$key] = [
                'info' => method_exists($instance, 'getInfo') ? (array) $instance->getInfo() : [],
                'view' => $instance->checkoutView(),
            ];
        }

        return $result;
    }

    // -------------------------------------------------------------------------
    // Render
    // -------------------------------------------------------------------------

    /**
     * View key resolved through the active template (ADR-011).
     *
     * @return string
     */
    protected function templateViewKey(): string
    {
        return 'livewire.shop_checkout-wizard';
    }

    /**
     * Default package view namespace, used when the active template has no override.
     *
     * @return string
     */
    protected function defaultViewNamespace(): string
    {
        return 'gp247-shop-front';
    }

    /**
     * Data passed to the resolved checkout-wizard view.
     *
     * @return array<string, mixed>
     */
    protected function viewData(): array
    {
        return [
            'shippingPlugins' => $this->loadShippingPlugins(),
            'paymentPlugins'  => $this->loadPaymentPlugins(),
            'totalPlugins'    => $this->step === 'confirm' ? $this->loadTotalPlugins() : [],
            'dataTotal'       => $this->step === 'confirm' ? ($this->checkoutState()->totals() ?? []) : [],
            // WHY: session('dataCheckout') comes back as plain arrays instead of
            // CartItem instances when session.serialization = json; rehydrate so
            // the view can keep using $item->id/$item->options etc.
            'cartItems'       => $cartItems = collect($this->checkoutState()->lines() ?? [])->map(fn ($item) => CartItem::hydrate($item)),
            // WHY: CartItem has no `price` property and stores options as raw
            // "name__add_price" strings, so the confirm view cannot render a
            // per-line price or a formatted attribute from it directly (bug:
            // line price rendered as 0 and attribute leaked "Xanh__100.00").
            // gp247_cart_process_data() is the single source shared with the
            // cart-manager view / ShopCurrency::sumCartCheckout(): it resolves
            // the effective price (getFinalPrice() + option surcharge) × qty and
            // renders each attribute via gp247_render_option_price(). Reusing it
            // here keeps Σ(line price) == subtotal (mod 20260825T104547,
            // RISK-TECH-checkout-confirm-price-display-zero).
            'processedItems'  => $this->step === 'confirm' ? gp247_cart_process_data($cartItems) : [],
            // Printed inside the place-order form; empty unless the shop asks for a captcha at checkout.
            'viewCaptcha'     => $this->step === 'confirm' ? gp247_captcha_processview('checkout', gp247_language_quickly('checkout.place_order', 'Place order')) : '',
            'attributesGroup' => ShopAttributeGroup::pluck('name', 'id')->all(),
            'customer'        => customer()->user(),
            'countries'       => AdminCountry::getCodeAll(),
            'fieldConfig'     => $this->fieldConfig(),
        ];
    }

    /**
     * Per-field show/required flags for the address step, driven by the admin
     * `customer_config_attribute`/`customer_config_attribute_required` toggles
     * (same keys gp247_order_mapping_validate() reads for server-side validation
     * — see vendor/gp247/shop/src/Library/Helpers/order.php). Templates use this
     * instead of hardcoding which optional fields to render, so the view always
     * matches what the admin enabled and what the backend actually validates/saves.
     * first_name/email have no admin toggle (always shown, always required).
     *
     * @return array<string, array{show: bool, required: bool}>
     */
    private function fieldConfig(): array
    {
        $field = static fn (string $key): array => [
            'show'     => (bool) gp247_config($key),
            'required' => (bool) gp247_config($key.'_required'),
        ];

        return [
            'last_name' => $field('customer_lastname'),
            'name_kana' => $field('customer_name_kana'),
            'city'      => $field('customer_city'),
            'district'  => $field('customer_district'),
            'ward'      => $field('customer_ward'),
            'address1'  => $field('customer_address1'),
            'address2'  => $field('customer_address2'),
            'address3'  => $field('customer_address3'),
            'phone'     => $field('customer_phone'),
            'country'   => $field('customer_country'),
            'postcode'  => $field('customer_postcode'),
            'company'   => $field('customer_company'),
        ];
    }

    // -------------------------------------------------------------------------
    // Private: plugin loaders
    // -------------------------------------------------------------------------

    /**
     * Load enabled shipping plugins for the shipping step.
     *
     * @return array<string, mixed>
     */
    private function loadShippingPlugins(): array
    {
        if (!$this->needsShipping()) {
            return [];
        }

        // Quoted rates (contract providers + legacy plugins through the adapter), in the
        // shape templates already read: [rateId => title/value/image…] — so a template
        // override written for the old plugin list keeps working (ADR
        // shop-shipping_legacy-getinfo-adapter, RISK-TECH-shipping-template-override-compat).
        if ($this->shippingQuoted) {
            $result = [];
            foreach ($this->shippingRates as $rateId => $rate) {
                $result[$rateId] = [
                    'title'        => (string) ($rate['title'] ?? $rateId),
                    'key'          => (string) ($rate['plugin_key'] ?? $rateId),
                    'code'         => 'Shipping',
                    'value'        => (float) ($rate['display_amount'] ?? 0),
                    'text'         => gp247_currency_render_symbol((float) ($rate['display_amount'] ?? 0)),
                    'image'        => '',
                    'plugin_key'   => (string) ($rate['plugin_key'] ?? ''),
                    'service_code' => (string) ($rate['service_code'] ?? ''),
                    'eta_min'      => $rate['eta_min_days'] ?? null,
                    'eta_max'      => $rate['eta_max_days'] ?? null,
                ];
            }

            return $result;
        }

        $modules = gp247_extension_get_via_code(code: 'shipping');
        $sources = gp247_extension_get_all_local(type: 'Plugins');
        $result  = [];

        foreach ($modules as $module) {
            if (!array_key_exists($module['key'], $sources)) {
                continue;
            }
            $class = gp247_extension_get_namespace(type: 'Plugins', key: $module['key']) . '\AppConfig';
            if (class_exists($class) && method_exists($class, 'getInfo')) {
                $result[$module['key']] = (new $class)->getInfo();
            }
        }

        return $result;
    }

    /**
     * Load enabled payment plugins for the payment step.
     *
     * @return array<string, mixed>
     */
    private function loadPaymentPlugins(): array
    {
        if (!gp247_config('use_payment')) {
            return [];
        }

        $modules = gp247_extension_get_via_code(code: 'payment');
        $sources = gp247_extension_get_all_local(type: 'Plugins');
        $result  = [];

        foreach ($modules as $module) {
            if (!array_key_exists($module['key'], $sources)) {
                continue;
            }
            $class = $sources[$module['key']] . '\AppConfig';
            if (class_exists($class)) {
                $result[$module['key']] = (new $class)->getInfo();
            }
        }

        return $result;
    }
}
