{{--
    CheckoutWizard Livewire component view — Tailwind port of
    vendor/gp247/shop/.../front/livewire/shop_checkout-wizard.blade.php for
    GP247Front (US-TPL-009). Steps 1-3 keep every wire:model/wire:click
    directive unchanged (address/shipping/payment). Step 4 ("confirm") stays a
    plain <form method="POST"> to gp247_route_front('order.add') with only
    @csrf — addOrder() reads all order data from session, not the request
    body, so the Livewire component never renders that step reactively
    (ADR-010 Hybrid Strangler).

    @aidlc-unit frontend-template-dev
    @aidlc-story US-TPL-009
    @aidlc-adr ADR-010, ADR-011, ADR-014
--}}
<div wire:loading.class="opacity-60" class="relative">

    {{-- Step indicator --}}
    <ol class="flex flex-wrap items-center gap-2 mb-8 text-sm">
        @foreach ([
            'address'  => gp247_language_render('cart.checkout'),
            'shipping' => gp247_language_render('cart.shipping_method'),
            'payment'  => gp247_language_render('cart.payment_method'),
            'confirm'  => gp247_language_render('checkout.page_title'),
        ] as $s => $label)
        @php $active = ($step === $s); @endphp
        <li class="flex items-center gap-2">
            <span class="{{ $active ? 'font-semibold text-brand-600' : 'text-ink-400' }} whitespace-nowrap">{{ $label }}</span>
            @if (!$loop->last)<span class="text-ink-300">&rsaquo;</span>@endif
        </li>
        @endforeach
    </ol>

    {{-- Loading overlay --}}
    <div wire:loading class="absolute inset-0 bg-white/50 z-10 rounded-xl"></div>

    {{-- ═══ STEP 1 — ADDRESS ═══ --}}
    @if ($step === 'address')
    <div class="card p-5 sm:p-6" id="cw-address">

        @if ($customer && count($customer->addresses ?? []))
        <div class="mb-5">
            <label class="block text-sm font-medium text-ink-700 mb-1">{{ gp247_language_render('cart.change_address') }}</label>
            <select class="input" wire:change="selectAddress($event.target.value)">
                <option value="">{{ gp247_language_render('cart.change_address') }}</option>
                @foreach ($customer->addresses as $addr)
                <option value="{{ $addr->id }}" @selected($address_process == $addr->id)>
                    {{ $addr->first_name.' '.$addr->last_name.', '.trim($addr->city.' '.$addr->district.' '.($addr->ward ?? '').' '.$addr->address1.' '.$addr->address2.' '.$addr->address3) }}
                </option>
                @endforeach
                <option value="new" @selected($address_process === 'new')>{{ gp247_language_render('cart.add_new_address') }}</option>
            </select>
        </div>
        @endif

        @if ($errors->any())
        <div class="rounded-lg border border-red-200 bg-red-50 text-red-700 text-sm px-4 py-3 mb-5">
            <ul class="list-disc pl-5 space-y-0.5">
                @foreach ($errors->all() as $err)<li>{{ $err }}</li>@endforeach
            </ul>
        </div>
        @endif

        <div class="grid sm:grid-cols-2 gap-4">
            <div>
                <label class="block text-sm font-medium text-ink-700 mb-1">{{ gp247_language_render('cart.first_name') }} <span class="text-red-500">*</span></label>
                <input type="text" wire:model="first_name" class="input @error('first_name') input-error @enderror">
                @error('first_name')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
            @if ($fieldConfig['last_name']['show'])
            <div>
                <label class="block text-sm font-medium text-ink-700 mb-1">{{ gp247_language_render('cart.last_name') }} @if ($fieldConfig['last_name']['required'])<span class="text-red-500">*</span>@endif</label>
                <input type="text" wire:model="last_name" class="input @error('last_name') input-error @enderror">
                @error('last_name')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
            @endif
            @if ($fieldConfig['name_kana']['show'])
            <div>
                <label class="block text-sm font-medium text-ink-700 mb-1">{{ gp247_language_render('cart.first_name_kana') }} @if ($fieldConfig['name_kana']['required'])<span class="text-red-500">*</span>@endif</label>
                <input type="text" wire:model="first_name_kana" class="input @error('first_name_kana') input-error @enderror">
                @error('first_name_kana')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="block text-sm font-medium text-ink-700 mb-1">{{ gp247_language_render('cart.last_name_kana') }} @if ($fieldConfig['name_kana']['required'])<span class="text-red-500">*</span>@endif</label>
                <input type="text" wire:model="last_name_kana" class="input @error('last_name_kana') input-error @enderror">
                @error('last_name_kana')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
            @endif
            <div>
                <label class="block text-sm font-medium text-ink-700 mb-1">{{ gp247_language_render('cart.email') }} <span class="text-red-500">*</span></label>
                <input type="email" wire:model="email" class="input @error('email') input-error @enderror">
                @error('email')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
            @if ($fieldConfig['phone']['show'])
            <div>
                <label class="block text-sm font-medium text-ink-700 mb-1">{{ gp247_language_render('cart.phone') }} @if ($fieldConfig['phone']['required'])<span class="text-red-500">*</span>@endif</label>
                <input type="text" wire:model="phone" class="input @error('phone') input-error @enderror">
                @error('phone')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
            @endif
            {{-- Address fields: the shared block, bound to this component (values through $wire, codes in addressCodes). --}}
            @include(gp247_shop_process_view($GP247TemplatePath, 'common.shop_address_fields'), [
                'addressBlock' => \GP247\Shop\Address\View\AddressBlock::for(
                    $country !== '' ? $country : null,
                    \GP247\Shop\Address\AddressForm::CONTEXT_CHECKOUT,
                    mode: \GP247\Shop\Address\View\AddressBlock::MODE_LIVEWIRE,
                    wire: array_combine(\GP247\Shop\Address\AddressForm::FIELD_ORDER, \GP247\Shop\Address\AddressForm::FIELD_ORDER),
                    codesPath: 'addressCodes',
                ),
                'testidPrefix' => 'checkout-address',
                'wrapperClass' => 'grid sm:grid-cols-2 gap-4 sm:col-span-2',
                'wideFields' => ['address1'],
                'labelClass' => 'block text-sm font-medium text-ink-700 mb-1',
                'countries' => $countries,
            ])
            @if ($fieldConfig['company']['show'])
            <div>
                <label class="block text-sm font-medium text-ink-700 mb-1">{{ gp247_language_render('cart.company') }} @if ($fieldConfig['company']['required'])<span class="text-red-500">*</span>@endif</label>
                <input type="text" wire:model="company" class="input @error('company') input-error @enderror">
                @error('company')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
            @endif
            <div class="sm:col-span-2">
                <label class="block text-sm font-medium text-ink-700 mb-1">{{ gp247_language_quickly('cart.comment', 'Comment') }}</label>
                <textarea wire:model="comment" class="input" rows="3" maxlength="300"></textarea>
                @error('comment') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
            </div>
        </div>

        <div class="flex justify-end mt-6">
            <button wire:click="nextStep" wire:loading.attr="disabled" class="btn-primary" type="button">
                {{ gp247_language_quickly('cart.next', 'Next') }} &rsaquo;
            </button>
        </div>
    </div>
    @endif

    {{-- ═══ STEP 2 — SHIPPING ═══ --}}
    @if ($step === 'shipping')
    <div class="card p-5 sm:p-6" id="cw-shipping">
        <h2 class="font-semibold mb-4">{{ gp247_language_render('cart.shipping_method') }}</h2>

        @if ($errors->has('shippingMethod'))
        <div class="rounded-lg border border-red-200 bg-red-50 text-red-700 text-sm px-4 py-3 mb-4">{{ $errors->first('shippingMethod') }}</div>
        @endif
        @if (!empty($shippingRateError))
        <div class="rounded-lg border border-red-200 bg-red-50 text-red-700 text-sm px-4 py-3 mb-4" data-testid="checkout-shipping-rate-error">{{ $shippingRateError }}</div>
        @endif

        <div class="space-y-3">
            @forelse ($shippingPlugins as $key => $info)
            <label for="sm_{{ $key }}" class="flex items-center gap-3 rounded-lg border border-ink-200 px-4 py-3 cursor-pointer has-[:checked]:border-brand-500 has-[:checked]:bg-brand-50">
                <input
                    type="radio"
                    name="shippingMethodChoice"
                    id="sm_{{ $key }}"
                    class="accent-brand-600"
                    wire:click="selectShipping('{{ e($key) }}')"
                    data-testid="checkout-shipping-rate-{{ $key }}"
                    @checked($shippingMethod === $key)
                >
                <span class="text-sm">
                    {{ $info['title'] ?? $key }}
                    @if (!empty($info['value']))<span class="text-ink-400"> &ndash; {{ $info['text'] ?? $info['value'] }}</span>@endif
                    @if (!empty($info['eta_max']))<span class="block text-xs text-ink-400">{{ gp247_language_render('cart.shipping_eta_days', ['min' => $info['eta_min'] ?? $info['eta_max'], 'max' => $info['eta_max']]) }}</span>@endif
                </span>
            </label>
            @empty
            <p class="text-sm text-ink-400">{{ gp247_language_quickly('cart.no_shipping_method', 'No shipping method available.') }}</p>
            @endforelse
        </div>

        <div class="flex justify-between mt-6">
            <button wire:click="prevStep" class="btn-ghost" type="button">&lsaquo; {{ gp247_language_quickly('action.back', 'Back') }}</button>
            <button wire:click="nextStep" wire:loading.attr="disabled" class="btn-primary" type="button">
                {{ gp247_language_quickly('cart.next', 'Next') }} &rsaquo;
            </button>
        </div>
    </div>
    @endif

    {{-- ═══ STEP 3 — PAYMENT ═══ --}}
    @if ($step === 'payment')
    <div class="card p-5 sm:p-6" id="cw-payment">
        <h2 class="font-semibold mb-4">{{ gp247_language_render('cart.payment_method') }}</h2>

        @if ($errors->has('paymentMethod'))
        <div class="rounded-lg border border-red-200 bg-red-50 text-red-700 text-sm px-4 py-3 mb-4">{{ $errors->first('paymentMethod') }}</div>
        @endif

        <div class="space-y-3">
            @forelse ($paymentPlugins as $key => $info)
            {{-- WHY the note sits outside the <label>: it is instructions to read, not part of the
                 click target. Only the selected method shows it; selectPayment() re-renders server-side
                 (mod 20261018T095824, ADR storefront_payment-method-note). Plain text, always escaped; a non-string note is ignored. --}}
            <div>
            <label for="pm_{{ $key }}" class="flex items-center gap-3 rounded-lg border border-ink-200 px-4 py-3 cursor-pointer has-[:checked]:border-brand-500 has-[:checked]:bg-brand-50">
                <input
                    type="radio"
                    name="paymentMethodChoice"
                    id="pm_{{ $key }}"
                    class="accent-brand-600"
                    wire:click="selectPayment('{{ e($key) }}')"
                    @checked($paymentMethod === $key)
                >
                <span class="text-sm">{{ $info['title'] ?? $key }}</span>
            </label>
            @if ($paymentMethod === $key && is_string($info['note'] ?? null) && trim($info['note']) !== '')
            <p class="mt-2 rounded-lg bg-ink-50 px-4 py-3 text-sm text-ink-700 leading-relaxed" data-testid="checkout-payment-note-{{ $key }}">{{ trim($info['note']) }}</p>
            @endif
            </div>
            @empty
            <p class="text-sm text-ink-400">{{ gp247_language_quickly('cart.no_payment_method', 'No payment method available.') }}</p>
            @endforelse
        </div>

        <div class="flex justify-between mt-6">
            <button wire:click="prevStep" class="btn-ghost" type="button">&lsaquo; {{ gp247_language_quickly('action.back', 'Back') }}</button>
            <button wire:click="nextStep" wire:loading.attr="disabled" class="btn-primary" type="button">
                {{ gp247_language_quickly('cart.next', 'Next') }} &rsaquo;
            </button>
        </div>
    </div>
    @endif

    {{-- ═══ STEP 4 — CONFIRM (non-Livewire form POST — ADR-010) ═══ --}}
    @if ($step === 'confirm')
    <div class="space-y-5" id="cw-confirm">
        <h2 class="font-semibold text-lg">{{ gp247_language_render('checkout.page_title') }}</h2>

        <div class="card p-5">
            <h3 class="text-sm font-semibold text-ink-500 mb-2">{{ gp247_language_render('cart.checkout') }}</h3>
            <p class="text-sm text-ink-700 leading-relaxed">
                {{ $first_name }} {{ $last_name }}<br>
                {{ $city ? $city.', ' : '' }}{{ $district ? $district.', ' : '' }}{{ ($ward ?? '') ? $ward.', ' : '' }}{{ $address1 }}{{ $address2 ? ', '.$address2 : '' }}{{ $address3 ? ', '.$address3 : '' }}<br>
                {{ $country }} {{ $postcode }}<br>
                {{ $email }} / {{ $phone }}
            </p>
        </div>

        @if ($paymentMethod !== '' && isset($paymentPlugins[$paymentMethod]))
        <div class="card p-5" data-testid="checkout-confirm-payment">
            <h3 class="text-sm font-semibold text-ink-500 mb-2">{{ gp247_language_render('cart.payment_method') }}</h3>
            <p class="text-sm font-medium text-ink-700">{{ $paymentPlugins[$paymentMethod]['title'] ?? $paymentMethod }}</p>
            @if (is_string($paymentPlugins[$paymentMethod]['note'] ?? null) && trim($paymentPlugins[$paymentMethod]['note']) !== '')
            <p class="mt-2 text-sm text-ink-700 leading-relaxed" data-testid="checkout-confirm-payment-note">{{ trim($paymentPlugins[$paymentMethod]['note']) }}</p>
            @endif
        </div>
        @endif

        @if ($processedItems && count($processedItems))
        {{-- WHY: render per-line price + attributes from gp247_cart_process_data()
             (provided as $processedItems), the single source shared with the
             cart-manager view. CartItem has no price property and keeps options
             as raw "name__add_price" strings, so the old per-line expression
             produced 0 and the attribute leaked "Xanh__100.00". Process data
             gives the effective price (incl. option surcharge) and a rendered
             attribute value, keeping Σ(line) == subtotal
             (mod 20260825T104547, RISK-TECH-checkout-confirm-price-display-zero). --}}
        <div class="card p-5">
            <h3 class="text-sm font-semibold text-ink-500 mb-3">{{ gp247_language_render('cart.cart_title') }}</h3>
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-ink-400 border-b border-ink-100">
                        <th class="py-2 font-normal">{{ gp247_language_quickly('cart.product', 'Product') }}</th>
                        <th class="py-2 font-normal text-right">{{ gp247_language_quickly('cart.qty', 'Qty') }}</th>
                        <th class="py-2 font-normal text-right">{{ gp247_language_quickly('cart.price', 'Price') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-ink-100">
                    @foreach ($processedItems as $row)
                    <tr>
                        <td class="py-2">
                            {{ $row['process_product_name'] }}
                            @if ($row['process_attributes'])
                            @foreach ($row['process_attributes'] as $opt)
                            <br><span class="text-xs text-ink-400">{{ $opt['name'] }}: {!! $opt['value'] !!}@if (!empty($opt['slug'])) <span class="text-ink-300" data-testid="storefront-confirm-attribute-slug">({{ $opt['slug'] }})</span>@endif</span>
                            @endforeach
                            @endif
                        </td>
                        <td class="py-2 text-right">{{ gp247_qty_format($row['process_qty']) }}</td>
                        <td class="py-2 text-right price">{{ gp247_currency_render($row['process_product_price_subtotal']) }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif

        {{-- Total-method zone (coupon/point) + order totals — checkout total contract
             (ADR-storefront-checkout-total-method-contract). A template overriding this
             view only needs these two @include points to support every total plugin. --}}
        @include('gp247-shop-front::partials.checkout_total_methods')
        @include('gp247-shop-front::partials.order_totals')

        {{-- Place order form (non-Livewire POST — addOrder() reads from session, not request body). --}}
        <form method="POST" action="{{ gp247_route_front('order.add') }}">
            @csrf
            {{-- WHY: addOrder() checks request()->all() is truthy before reading session data.
                 A bare @csrf is sufficient — the _token key makes $data non-empty. --}}
            @if (($viewCaptcha ?? '') !== '')
            <div class="mb-4" wire:ignore data-testid="checkout-confirm-captcha">{!! $viewCaptcha ?? '' !!}</div>
            @endif
            <div class="flex justify-between">
                <button wire:click="prevStep" class="btn-ghost" type="button">&lsaquo; {{ gp247_language_quickly('action.back', 'Back') }}</button>
                <button type="submit" class="btn-primary">
                    {!! gp247_language_quickly('checkout.place_order', 'Place order') !!}
                </button>
            </div>
        </form>
    </div>
    @endif

</div>
