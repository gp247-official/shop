{{--
    Create new order — TailAdmin styled (rule ui-tailadmin P1/P2).
    Controller: AdminOrderController::create() / postCreate().
    Alpine.js handles: customer auto-fill, currency rate lookup, dynamic product rows, totals calc.

    @aidlc-unit shop-admin
    @aidlc-story US-SADM-003
--}}
@extends('gp247-admin::layouts.plain')

@section('main')
@php
    $inputCls = 'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100';
    $labelCls = 'block text-sm font-medium text-gray-700 dark:text-gray-200 mb-1';
@endphp

<div x-data="orderCreate()" class="space-y-5">

    {{-- Header --}}
    <div class="flex items-center justify-between">
        <h2 class="text-lg font-semibold text-gray-800 dark:text-gray-100">
            {{ gp247_language_render('admin.order.add_new_title') }}
        </h2>
        <a href="{{ gp247_route_admin('admin_order.index') }}"
           class="inline-flex items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-600 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700">
            <i class="fas fa-arrow-left text-xs"></i> {{ gp247_language_render('admin.back') }}
        </a>
    </div>

    {{-- Validation errors --}}
    @if ($errors->any())
        <div class="rounded-lg border border-red-200 bg-red-50 p-4 dark:border-red-800 dark:bg-red-900/20">
            <ul class="list-disc space-y-1 pl-5 text-sm text-red-700 dark:text-red-300">
                @foreach ($errors->all() as $err)<li>{{ $err }}</li>@endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ gp247_route_admin('admin_order.post_create') }}">
        @csrf

        {{-- Store first (full width, above the customer): an order belongs to one store,
             which also scopes the product picker below — so it is picked up front. Shown
             only for the ROOT admin; a store-scoped admin is locked to their own store
             (forced server-side), so this chrome is hidden for them
             (US-admin-shell-store-scope-ui-root-only). --}}
        @if ($showStorePicker ?? false)
            <div class="mb-5 rounded-xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <p class="mb-2 flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                    <i class="fas fa-store text-blue-500"></i>{{ gp247_language_render('admin.store') }} *
                </p>
                <select name="store_id" data-testid="order-create-store-select" required class="{{ $inputCls }}">
                    @if (count($storeList) !== 1)
                        <option value="">— {{ gp247_language_render('admin.store') }} —</option>
                    @endif
                    @foreach ($storeList as $storeId => $storeName)
                        <option value="{{ $storeId }}"
                            {{ (old('store_id') == $storeId || count($storeList) === 1) ? 'selected' : '' }}>
                            {{ $storeName }}
                        </option>
                    @endforeach
                </select>
                @error('store_id')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
            </div>
        @endif

        <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">

            {{-- ── Left column ──────────────────────────────────────────── --}}
            <div class="space-y-5">

                {{-- Customer --}}
                <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                    <h3 class="mb-4 text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                        {{ gp247_language_render('admin.customer.list') }}
                    </h3>

                    {{-- Select existing customer — searchable combobox (type to filter by
                         email/name) reusing the shared core component (P2/P3 ui-tailadmin).
                         The screen is Blade+Alpine (no Livewire), so auto-fill is re-wired
                         through the component's bubbling `gp247-ss:change` event: on change
                         we mirror the id into `customerId` and run loadCustomer() to fetch +
                         fill the address fields — the same behaviour the old <select>@change
                         had. Clearing the pick (× button) sets customerId empty (guest order)
                         and leaves already-filled fields untouched (parity).
                         See ADR-005 Amendment 2026-09-07 (US-SADM-order-create-customer-searchable). --}}
                    @php
                        $customerOptions = [];
                        foreach ($users as $user) {
                            $customerOptions[] = [
                                'id'    => $user->id,
                                'label' => trim($user->email . ' — ' . $user->first_name . ' ' . $user->last_name),
                            ];
                        }
                    @endphp
                    <div class="mb-4" x-on:gp247-ss:change="customerId = $event.detail.value; loadCustomer()">
                        <x-gp247::searchable-select
                            name="customer_id"
                            :options="$customerOptions"
                            :value="old('customer_id')"
                            :label="gp247_language_render('admin.order.select_customer')"
                            :placeholder="gp247_language_render('admin.order.no_customer')"
                            data-testid="shop-admin-order-create-customer-select" />
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        {{-- first_name — always shown, always required --}}
                        <div>
                            <label class="{{ $labelCls }}">{{ gp247_language_render('cart.first_name') }} *</label>
                            <input type="text" name="first_name" x-model="fields.first_name" required class="{{ $inputCls }}">
                            @error('first_name')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                        </div>

                        {{-- last_name — config-driven --}}
                        @if (gp247_config_admin('customer_lastname'))
                        <div>
                            <label class="{{ $labelCls }}">{{ gp247_language_render('cart.last_name') }}{{ gp247_config_admin('customer_lastname_required') ? ' *' : '' }}</label>
                            <input type="text" name="last_name" x-model="fields.last_name"
                                {{ gp247_config_admin('customer_lastname_required') ? 'required' : '' }}
                                class="{{ $inputCls }}">
                            @error('last_name')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                        </div>
                        @endif

                        {{-- email — config-driven --}}
                        @if (gp247_config_admin('customer_email'))
                        <div class="col-span-2">
                            <label class="{{ $labelCls }}">{{ gp247_language_render('cart.email') }}{{ gp247_config_admin('customer_email_required') ? ' *' : '' }}</label>
                            <input type="email" name="email" x-model="fields.email" {{ gp247_config_admin('customer_email_required') ? 'required' : '' }} class="{{ $inputCls }}">
                            @error('email')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                        </div>
                        @endif

                        {{-- phone — config-driven --}}
                        @if (gp247_config_admin('customer_phone'))
                        <div>
                            <label class="{{ $labelCls }}">{{ gp247_language_render('cart.phone') }}{{ gp247_config_admin('customer_phone_required') ? ' *' : '' }}</label>
                            <input type="text" name="phone" x-model="fields.phone"
                                {{ gp247_config_admin('customer_phone_required') ? 'required' : '' }}
                                class="{{ $inputCls }}">
                            @error('phone')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                        </div>
                        @endif

                        {{-- country — config-driven --}}
                        {{-- Address fields: the shared block bound to this page's Alpine state (fields.*), so picking a
                             customer still fills them; dependent selects when an address plugin serves the country. --}}
                        @include('gp247-shop-front::common.shop_address_fields', [
                            'addressBlock' => \GP247\Shop\Address\View\AddressBlock::for(
                                old('country') ?: null,
                                \GP247\Shop\Address\AddressForm::CONTEXT_ADMIN_ORDER,
                                mode: \GP247\Shop\Address\View\AddressBlock::MODE_ALPINE,
                                wire: ['model' => 'fields'],
                                storeId: session('adminStoreId') === null ? null : (string) session('adminStoreId'),
                            ),
                            'testidPrefix' => 'shop-admin-order-create',
                            'wrapperClass' => 'col-span-2 grid grid-cols-2 gap-3',
                            'wideFields' => ['address1', 'address2', 'address3'],
                            'fieldWideClass' => 'col-span-2',
                            'countries' => $countries,
                            'inputClass' => $inputCls,
                            'inputErrorClass' => 'border-red-400 dark:border-red-500',
                            'labelClass' => $labelCls,
                            'errorClass' => 'mt-1 text-xs text-red-600',
                            'hintClass' => 'mt-1 text-xs text-gray-500 dark:text-gray-400',
                            'buttonClass' => 'rounded-lg border border-blue-600 bg-white px-3 py-2 text-sm text-blue-700 hover:bg-blue-50 dark:bg-gray-800 dark:text-blue-300',
                        ])

                        {{-- company — config-driven --}}
                        @if (gp247_config_admin('customer_company'))
                        <div>
                            <label class="{{ $labelCls }}">{{ gp247_language_render('cart.company') }}{{ gp247_config_admin('customer_company_required') ? ' *' : '' }}</label>
                            <input type="text" name="company" x-model="fields.company"
                                {{ gp247_config_admin('customer_company_required') ? 'required' : '' }}
                                class="{{ $inputCls }}">
                            @error('company')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                        </div>
                        @endif

                        <div class="col-span-2">
                            <label class="{{ $labelCls }}">{{ gp247_language_render('order.note') }}</label>
                            <textarea name="comment" rows="2" class="{{ $inputCls }}">{{ old('comment') }}</textarea>
                        </div>
                    </div>
                </div>

                {{-- Products --}}
                <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                    <div class="mb-4 flex items-center justify-between">
                        <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            {{ gp247_language_render('order.product') }}
                        </h3>
                        <button type="button" @click="addProduct"
                            class="inline-flex items-center gap-1 rounded-md bg-green-600 px-2.5 py-1.5 text-xs font-medium text-white hover:bg-green-700">
                            <i class="fas fa-plus text-[10px]"></i> {{ gp247_language_render('action.add') }}
                        </button>
                    </div>

                    <div class="space-y-3">
                        <template x-for="(item, idx) in products" :key="idx">
                            <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                                <div class="mb-2 flex items-center justify-between">
                                    <span class="text-xs font-medium text-gray-500 dark:text-gray-400"
                                          x-text="'#' + (idx + 1)"></span>
                                    <button type="button" @click="removeProduct(idx)"
                                        class="rounded p-0.5 text-red-500 hover:bg-red-50 dark:hover:bg-red-900/30">
                                        <i class="fas fa-times text-xs"></i>
                                    </button>
                                </div>
                                <div class="grid grid-cols-2 gap-2">
                                    <div class="col-span-2">
                                        <label class="mb-1 block text-xs text-gray-500 dark:text-gray-400">
                                            {{ gp247_language_render('order.product') }}
                                        </label>
                                        {{-- Searchable product picker (sku / alias / name) — parity with the
                                             edit-order screen; results fetched server-side on demand instead of
                                             dumping the whole catalog into a <select>. --}}
                                        <div class="relative">
                                            <input type="text" x-model="item.search"
                                                   @input.debounce.300ms="searchProduct(idx)"
                                                   @focus="item.results.length && (item.open = true)"
                                                   autocomplete="off"
                                                   placeholder="{{ gp247_language_render('product.sku') }} / {{ gp247_language_render('admin.search') }}"
                                                   class="w-full rounded-md border border-gray-300 px-2 py-1.5 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100">
                                            <input type="hidden" :name="'products[' + idx + '][product_id]'" :value="item.product_id">
                                            <input type="hidden" :name="'products[' + idx + '][name]'" :value="item.name">
                                            <div x-show="item.open && item.results.length" @click.outside="item.open = false"
                                                 class="absolute z-20 mt-1 max-h-60 w-full overflow-auto rounded-md border border-gray-200 bg-white shadow-lg dark:border-gray-700 dark:bg-gray-800">
                                                <template x-for="(r, ridx) in item.results" :key="ridx">
                                                    <button type="button" @click="pickProduct(idx, r)"
                                                            class="block w-full px-3 py-2 text-left text-sm hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-700">
                                                        <span class="font-medium" x-text="r.sku"></span> — <span x-text="r.name"></span>
                                                        <span class="ml-1 inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium"
                                                              :class="r.stock_raw > 0
                                                                  ? 'bg-green-100 text-green-700 dark:bg-green-900 dark:text-green-200'
                                                                  : 'bg-red-100 text-red-700 dark:bg-red-900 dark:text-red-200'"
                                                              x-text="(r.stock_raw > 0 ? @js(gp247_language_render('product.in_stock')) : @js(gp247_language_render('product.out_stock'))) + ': ' + r.stock"></span>
                                                    </button>
                                                </template>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-span-2">
                                        <label class="mb-1 block text-xs text-gray-500 dark:text-gray-400">SKU</label>
                                        <div class="rounded-md border border-gray-200 bg-gray-50 px-2 py-1.5 text-sm text-gray-600 dark:border-gray-600 dark:bg-gray-700/50 dark:text-gray-300"
                                             x-text="item.sku || '—'"></div>
                                    </div>
                                    <div>
                                        <label class="mb-1 block text-xs text-gray-500 dark:text-gray-400">
                                            {{ gp247_language_render('product.quantity') }}
                                        </label>
                                        <input type="number" :name="'products[' + idx + '][qty]'"
                                               x-model.number="item.qty" min="{{ gp247_qty_decimal_enabled() ? '0.01' : '1' }}" step="{{ gp247_qty_decimal_enabled() ? '0.01' : '1' }}"
                                               @input="recalc"
                                               class="w-full rounded-md border border-gray-300 px-2 py-1.5 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100">
                                    </div>
                                    <div>
                                        <label class="mb-1 block text-xs text-gray-500 dark:text-gray-400">
                                            {{ gp247_language_render('product.price') }} <span class="text-gray-400" x-text="'(' + currency + ')'"></span>
                                        </label>
                                        <input type="number" :name="'products[' + idx + '][price]'"
                                               x-model.number="item.price" min="0" step="0.01"
                                               @input="recalc"
                                               class="w-full rounded-md border border-gray-300 px-2 py-1.5 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100">
                                    </div>
                                    <div>
                                        <label class="mb-1 block text-xs text-gray-500 dark:text-gray-400">
                                            {{ gp247_language_render('product.tax') }} (%)
                                        </label>
                                        <input type="number" :name="'products[' + idx + '][tax]'"
                                               x-model.number="item.tax" min="0" step="any"
                                               @input="recalc"
                                               class="w-full rounded-md border border-gray-300 px-2 py-1.5 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100">
                                    </div>
                                    <div>
                                        <label class="mb-1 block text-xs text-gray-500 dark:text-gray-400">
                                            {{ gp247_language_render('order.totals.sub_total') }}
                                        </label>
                                        <div class="rounded-md border border-gray-200 bg-gray-50 px-2 py-1.5 text-sm font-medium text-gray-700 dark:border-gray-600 dark:bg-gray-700/50 dark:text-gray-200"
                                             x-text="fmt(item.qty * item.price)"></div>
                                    </div>
                                </div>

                                {{-- Client-side over-stock pre-warning (QĐ-2/PA-Yes,
                                     US-SADM-order-create-stock-feedback). Surfaces the same
                                     cart.item_over_qty message the server would throw, before
                                     submit — a UX layer only; the server hard-block in
                                     postCreate remains the authority. --}}
                                <div x-show="lineBlocked(item)" x-cloak
                                     :data-testid="'shop-admin-order-create-stock-warning-' + idx"
                                     class="mt-2 flex items-center gap-2 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs font-medium text-red-600 dark:border-red-800 dark:bg-red-900/30 dark:text-red-400">
                                    <i class="fas fa-exclamation-triangle"></i>
                                    <span x-text="overQtyMsg(item)"></span>
                                </div>

                                {{-- Attribute selection (one <select> per group) — mandatory when
                                     the product has attributes; add_price rebuilt server-side on
                                     save. US-SADM-order-item-attribute-select. --}}
                                <div x-show="item.attributeGroups && item.attributeGroups.length"
                                     class="mt-2 grid grid-cols-2 gap-3 md:grid-cols-4">
                                    <template x-for="g in item.attributeGroups" :key="g.group_id">
                                        <div>
                                            <label class="mb-1 block text-xs text-gray-500 dark:text-gray-400" x-text="g.group_name"></label>
                                            <select x-model="item.attributes[g.group_id]" @change="changeAttr(idx)"
                                                    :name="'products[' + idx + '][attributes][' + g.group_id + ']'"
                                                    :data-testid="'shop-admin-order-create-attr-' + g.group_id"
                                                    class="w-full rounded-md border border-gray-300 px-2 py-1.5 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100">
                                                <template x-for="(o, oidx) in g.options" :key="oidx">
                                                    <option :value="o.name" x-text="o.add_price > 0 ? (o.name + ' (+' + fmt(o.add_price) + ')') : o.name"></option>
                                                </template>
                                            </select>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </template>

                        <div x-show="products.length === 0"
                             class="rounded-lg border-2 border-dashed border-gray-200 py-8 text-center text-sm text-gray-400 dark:border-gray-700">
                            {{ gp247_language_render('admin.no_records') }}
                        </div>
                    </div>
                </div>
            </div>

            {{-- ── Right column ─────────────────────────────────────────── --}}
            <div class="space-y-5">

                {{-- Order settings --}}
                <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                    <h3 class="mb-4 text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                        {{ gp247_language_render('admin.order.setting') }}
                    </h3>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="{{ $labelCls }}">{{ gp247_language_render('order.status') }} *</label>
                            <select name="status" required class="{{ $inputCls }}">
                                @foreach ($orderStatus as $id => $name)
                                    <option value="{{ $id }}" {{ old('status') == $id ? 'selected' : '' }}>{{ $name }}</option>
                                @endforeach
                            </select>
                            @error('status')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                        </div>

                        <div>
                            <label class="{{ $labelCls }}">{{ gp247_language_render('order.currency') }}</label>
                            @if ($currencies->count() === 1)
                                @php $onlyCur = $currencies->first(); @endphp
                                <div class="rounded-md border border-gray-200 bg-gray-50 px-3 py-1.5 text-sm font-medium text-gray-700 dark:border-gray-600 dark:bg-gray-700/50 dark:text-gray-200">
                                    {{ $onlyCur->code }}
                                </div>
                                <input type="hidden" name="currency" value="{{ $onlyCur->code }}">
                            @else
                                <select name="currency" x-model="currency" @change="updateRate" required class="{{ $inputCls }}">
                                    @foreach ($currencies as $cur)
                                        <option value="{{ $cur->code }}">{{ $cur->code }}</option>
                                    @endforeach
                                </select>
                            @endif
                        </div>

                        <div class="col-span-2">
                            <label class="{{ $labelCls }}">{{ gp247_language_render('order.exchange_rate') }} *</label>
                            <input type="number" name="exchange_rate" x-model="exchangeRate" step="0.000001" min="0.000001" required class="{{ $inputCls }}">
                            @error('exchange_rate')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                        </div>

                        @if (!empty($paymentMethod))
                        <div>
                            <label class="{{ $labelCls }}">{{ gp247_language_render('order.payment_method') }}</label>
                            <select name="payment_method" class="{{ $inputCls }}">
                                <option value="">—</option>
                                @foreach ($paymentMethod as $key => $name)
                                    <option value="{{ $key }}" {{ old('payment_method') == $key ? 'selected' : '' }}>{{ $name }}</option>
                                @endforeach
                            </select>
                            @error('payment_method')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                        </div>
                        @endif

                        @if (!empty($shippingMethod))
                        <div>
                            <label class="{{ $labelCls }}">{{ gp247_language_render('order.shipping_method') }}</label>
                            <select name="shipping_method" class="{{ $inputCls }}">
                                <option value="">—</option>
                                @foreach ($shippingMethod as $key => $name)
                                    <option value="{{ $key }}" {{ old('shipping_method') == $key ? 'selected' : '' }}>{{ $name }}</option>
                                @endforeach
                            </select>
                            @error('shipping_method')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                        </div>
                        @endif
                    </div>
                </div>

                {{-- Totals --}}
                <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                    <h3 class="mb-4 text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                        {{ gp247_language_render('order.totals.total') }}
                    </h3>
                    <div class="space-y-3">
                        <div class="flex items-center justify-between text-sm">
                            <span class="text-gray-500 dark:text-gray-400">{{ gp247_language_render('order.totals.sub_total') }}</span>
                            <span class="font-medium text-gray-800 dark:text-gray-100" x-text="fmt(subtotal)"></span>
                        </div>
                        <div class="flex items-center justify-between text-sm">
                            <span class="text-gray-500 dark:text-gray-400">{{ gp247_language_render('order.totals.tax') }}</span>
                            <span class="font-medium text-gray-800 dark:text-gray-100" x-text="fmt(taxTotal)"></span>
                        </div>
                        <div class="flex items-center gap-3 border-t border-gray-100 pt-3 dark:border-gray-700">
                            <span class="w-28 shrink-0 text-sm text-gray-500 dark:text-gray-400">
                                {{ gp247_language_render('order.totals.shipping') }} <span class="text-gray-400" x-text="'(' + currency + ')'"></span>
                            </span>
                            <input type="number" name="shipping" x-model.number="shipping" min="0" step="0.01"
                                   @input="recalc"
                                   class="flex-1 rounded-md border border-gray-300 px-2 py-1 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100">
                        </div>
                        <div class="flex items-center gap-3">
                            <span class="w-28 shrink-0 text-sm text-gray-500 dark:text-gray-400">
                                {{ gp247_language_render('order.totals.discount') }} <span class="text-gray-400" x-text="'(' + currency + ')'"></span>
                            </span>
                            <input type="number" name="discount" x-model.number="discount" min="0" step="0.01"
                                   @input="recalc"
                                   class="flex-1 rounded-md border border-gray-300 px-2 py-1 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100">
                        </div>
                        @error('discount')<p class="text-sm text-red-600" data-testid="order-create-discount-error">{{ $message }}</p>@enderror
                        <div class="flex items-center justify-between border-t border-gray-200 pt-3 text-sm dark:border-gray-600">
                            <span class="font-semibold text-gray-700 dark:text-gray-200">{{ gp247_language_render('order.totals.total') }}</span>
                            <span class="font-bold text-blue-600 dark:text-blue-400" x-text="fmt(total)"></span>
                        </div>
                        <div class="flex items-center gap-3">
                            <span class="w-28 shrink-0 text-sm text-gray-500 dark:text-gray-400">
                                {{ gp247_language_render('order.totals.received') }} <span class="text-gray-400" x-text="'(' + currency + ')'"></span>
                            </span>
                            <input type="number" name="received" x-model.number="received" min="0" step="0.01"
                                   @input="recalc"
                                   class="flex-1 rounded-md border border-gray-300 px-2 py-1 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100">
                        </div>
                        <div class="flex items-center justify-between text-sm">
                            <span class="text-gray-500 dark:text-gray-400">{{ gp247_language_render('order.totals.balance') }}</span>
                            <span class="font-medium" :class="balance < 0 ? 'text-red-600' : (balance == 0 ? 'text-green-600' : 'text-gray-800 dark:text-gray-100')"
                                  x-text="fmt(balance)"></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Submit bar --}}
        <div class="flex items-center justify-end gap-3 rounded-xl border border-gray-200 bg-white px-5 py-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
            <a href="{{ gp247_route_admin('admin_order.index') }}"
               class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-600 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-300 dark:hover:bg-gray-700">
                {{ gp247_language_render('admin.cancel') }}
            </a>
            <button type="submit"
                data-testid="shop-admin-order-create-submit"
                :disabled="hasBlockedLine()"
                :class="hasBlockedLine() ? 'cursor-not-allowed opacity-50' : 'hover:bg-blue-700'"
                class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-5 py-2 text-sm font-medium text-white focus:outline-none focus:ring-2 focus:ring-blue-500">
                <i class="fas fa-save text-xs"></i>
                {{ gp247_language_render('admin.submit') }}
            </button>
        </div>
    </form>
</div>

<script>
function orderCreate() {
    const rates = {!! $currenciesRate !!};
    const userInfoUrl = '{{ gp247_route_admin("admin_order.user_info") }}';
    const productSearchUrl = '{{ gp247_route_admin("admin_order.product_search") }}';

    // WHY: mirror ShopProduct::hasStockForOrder's config gate so the client can warn
    // BEFORE submit. The server remains the hard-block authority (over-stock lines are
    // thrown + rolled back in postCreate); this is a UX pre-warning only, never a
    // substitute for the server predicate (US-SADM-order-create-stock-feedback).
    const stockGuard = {!! json_encode(!empty(gp247_config('product_stock')) && empty(gp247_config('product_buy_out_of_stock'))) !!};
    // WHY: reuse the same message key the server uses; pass literal :sku/:qty so the
    // placeholders survive for client-side substitution per line.
    const overQtyTpl = {!! json_encode(gp247_language_render('cart.item_over_qty', ['sku' => ':sku', 'qty' => ':qty'])) !!};

    return {
        stockGuard,
        customerId: {!! json_encode(old('customer_id', '')) !!},
        currency: {!! json_encode(old('currency', $currencies->first()?->code ?? 'USD')) !!},
        exchangeRate: {!! json_encode(old('exchange_rate')) !!},
        fields: {!! json_encode([
            'first_name' => old('first_name', ''),
            'last_name'  => old('last_name',  ''),
            'email'      => old('email',      ''),
            'phone'      => old('phone',      ''),
            'country'    => old('country',    ''),
            'city'       => old('city',       ''),
            'district'   => old('district',   ''),
            'ward'   => old('ward',   ''),
            'address1'   => old('address1',   ''),
            'address2'   => old('address2',   ''),
            'address3'   => old('address3',   ''),
            'postcode'   => old('postcode',   ''),
            'company'    => old('company',    ''),
        ]) !!},
        products: @js($oldLines ?? []),
        shipping: {!! json_encode((float) old('shipping', 0)) !!},
        discount: {!! json_encode((float) old('discount', 0)) !!},
        received: {!! json_encode((float) old('received', 0)) !!},
        subtotal: 0, taxTotal: 0, total: 0, balance: 0,

        init() {
            if (this.exchangeRate === null) { this.updateRate(); }
            this.products.forEach((p, idx) => { p._lastAddPrice = this.sumAddPrice(idx); });
            this.recalc();
        },

        updateRate() {
            this.exchangeRate = rates[this.currency] ?? 1;
        },

        async loadCustomer() {
            if (!this.customerId) return;
            const res = await fetch(userInfoUrl + '?id=' + this.customerId);
            const u = await res.json();
            if (!u) return;
            this.fields.first_name = u.first_name ?? '';
            this.fields.last_name  = u.last_name  ?? '';
            this.fields.email      = u.email      ?? '';
            this.fields.phone      = u.phone      ?? '';
            this.fields.country    = u.country    ?? '';
            this.fields.city       = u.city       ?? '';
            this.fields.district   = u.district   ?? '';
            this.fields.ward   = u.ward   ?? '';
            this.fields.address1   = u.address1   ?? '';
            this.fields.address2   = u.address2   ?? '';
            this.fields.address3   = u.address3   ?? '';
            this.fields.postcode   = u.postcode   ?? '';
            this.fields.company    = u.company    ?? '';
        },

        addProduct() {
            this.products.push({ product_id: '', name: '', sku: '', qty: 1, price: 0, tax: 0, stock: null, search: '', results: [], open: false, attributeGroups: [], attributes: {} });
        },

        removeProduct(idx) {
            this.products.splice(idx, 1);
            this.recalc();
        },

        async searchProduct(idx) {
            const term = (this.products[idx].search || '').trim();
            if (term.length < 2) {
                this.products[idx].results = [];
                this.products[idx].open = false;
                return;
            }
            // Scope the picker to the store chosen on the form so an order's lines come
            // from its own store's catalog (store-scoped admins have a single locked store).
            const storeSel = document.querySelector('[name="store_id"]');
            const storeParam = storeSel && storeSel.value ? '&store_id=' + encodeURIComponent(storeSel.value) : '';
            const res = await fetch(productSearchUrl + '?term=' + encodeURIComponent(term) + storeParam);
            const data = await res.json();
            this.products[idx].results = Array.isArray(data) ? data : [];
            this.products[idx].open = this.products[idx].results.length > 0;
        },

        pickProduct(idx, r) {
            this.products[idx].product_id = r.id;
            this.products[idx].name  = r.name;
            this.products[idx].sku   = r.sku;
            this.products[idx].search = r.sku + ' — ' + r.name;
            this.products[idx].results = [];
            this.products[idx].open = false;
            // WHY: raw numeric stock (not the formatted `r.stock` shown in the picker)
            // so lineBlocked() can compare qty > stock. null = unknown → never blocks.
            this.products[idx].stock = (r.stock_raw === undefined || r.stock_raw === null) ? null : parseFloat(r.stock_raw);

            // WHY: preselect the first option of every attribute group (parity with
            // the legacy radio default) and suggest an effective price = base price
            // + selected surcharges. The admin can still override the price.
            const groups = Array.isArray(r.attributes) ? r.attributes : [];
            this.products[idx].attributeGroups = groups;
            const selection = {};
            groups.forEach(g => { if (g.options && g.options.length) selection[g.group_id] = g.options[0].name; });
            this.products[idx].attributes = selection;
            const add = this.sumAddPrice(idx);
            this.products[idx]._lastAddPrice = add;
            this.products[idx].price = parseFloat(r.price ?? 0) + add;
            this.products[idx].limited = r.limited;
            this.products[idx].tax = parseFloat(r.tax ?? 0);
            this.recalc();
        },

        // Sum add_price of the currently selected option in each group (authoritative
        // source = attributeGroups from the server, never free-typed input).
        sumAddPrice(idx) {
            const p = this.products[idx];
            let sum = 0;
            (p.attributeGroups || []).forEach(g => {
                const chosen = p.attributes[g.group_id];
                const opt = (g.options || []).find(o => o.name === chosen);
                if (opt) sum += parseFloat(opt.add_price || 0);
            });
            return sum;
        },

        // Re-select an option: adjust the suggested price by the delta so the
        // effective price stays correct without compounding.
        changeAttr(idx) {
            const p = this.products[idx];
            const base = parseFloat(p.price || 0) - (p._lastAddPrice ?? 0);
            const add = this.sumAddPrice(idx);
            p._lastAddPrice = add;
            p.price = base + add;
            this.recalc();
        },

        recalc() {
            // WHY: same steps as the server (gp247_allocate_discount + ShopOrder::lineTaxFor):
            // the discount is shared between the lines, then each line is taxed on what is left
            // and rounded — so the total shown is the total saved.
            // toPrecision: 30.085 * 100 is 3008.4999… in floating point; PHP's round() reads it as 3008.5.
            const round = v => Math.round(Number((v * 100).toPrecision(12))) / 100;
            const lines = this.products.map(p => (p.qty || 0) * (p.price || 0));
            const sub = lines.reduce((sum, amount) => sum + amount, 0);
            const discount = Math.min(Math.max(this.discount || 0, 0), sub);
            let given = 0, tax = 0;
            lines.forEach((amount, i) => {
                const share = discount === 0 ? 0 : (i === lines.length - 1 ? round(discount - given) : round(discount * amount / sub));
                given += share;
                tax += round((amount - share) * (this.products[i].tax || 0) / 100);
            });
            this.subtotal  = sub;
            this.taxTotal  = tax;
            this.total     = sub + tax + (this.shipping || 0) - discount;
            this.balance   = this.total - (this.received || 0);
        },

        fmt(v) { return parseFloat(v || 0).toFixed(2); },

        // WHY: client mirror of ShopProduct::hasStockForOrder — only when the store
        // both tracks stock AND forbids overselling (stockGuard), a picked product has
        // a known numeric stock, and the requested qty exceeds it. A line with unknown
        // stock (never picked yet, or server sent null) is never blocked here; the
        // server postCreate hard-block stays the sole authority (QĐ-2/PA-Yes, UX only).
        lineBlocked(item) {
            if (!(item.limited ?? this.stockGuard)) return false;
            if (item.stock === null || item.stock === undefined) return false;
            return (item.qty || 0) > item.stock;
        },

        // WHY: gate the submit button — any over-stock line means the server would
        // reject the whole order, so warn and block the round-trip up front.
        hasBlockedLine() {
            return this.products.some(p => this.lineBlocked(p));
        },

        // WHY: reuse the exact server message (cart.item_over_qty). :qty is the placed
        // quantity (server semantics), :sku the product SKU.
        overQtyMsg(item) {
            return overQtyTpl
                .replace(':sku', item.sku || '')
                .replace(':qty', item.qty ?? 0);
        },

    };
}
</script>
@endsection
