{{--
    Customer manager (shop-admin Unit) — two-panel: add/edit form (left) + list
    (right), on the core ResourcePanel base + custom-fields trait (P1/P3). Mirrors
    the legacy customer screen: config-driven fields + custom fields. Validation /
    persistence reuse the brownfield helpers (see CustomerManager). The address
    sub-panel (1:N) renders on edit. UI text via gp247_language_render.

    @aidlc-unit shop-admin
    @aidlc-story US-SADM-004, US-customer-privacy-admin-delete-complete
    @aidlc-adr ADR-005, ADR-006, ADR-007

    Variables: $rows (customer paginator); $form, $customFields, $editingId, $sortField, $sortDir (state).
--}}
@php($inputCls = 'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100')
<div class="grid grid-cols-1 gap-6 lg:grid-cols-2">

    {{-- Left: add / edit form --}}
    <x-gp247::card :title="gp247_language_render($editingId ? 'action.edit' : 'admin.customer.add_new_title')">
        <x-slot:actions>
            <x-gp247::form-new-button :editing="$editingId" data-testid="admin-customer-form-new" />
        </x-slot:actions>
        {{-- WHY: the edit screen is split into an Info tab + a dedicated Addresses tab
             (product-manager tab pattern, ADR-005). The addresses tab only exists on
             edit ($editingId); on add-new only the single Info tab shows. --}}
        @php($tabsMap = array_filter([
            'info' => gp247_language_render('admin.product.tab_general'),
            'addresses' => $editingId ? gp247_language_render('customer.address_list') : null,
        ]))
        {{-- Route validation errors to their tab: addressForm.* belong to the
             Addresses tab, everything else (form.*, customFields.*) to Info. --}}
        @php($tabsWithErrors = array_values(array_filter([
            collect($errors->keys())->contains(fn ($k) => ! str_starts_with($k, 'addressForm.')) ? 'info' : null,
            $editingId && collect($errors->keys())->contains(fn ($k) => str_starts_with($k, 'addressForm.')) ? 'addresses' : null,
        ])))
        <x-gp247::tabs :tabs="$tabsMap" :errors="$tabsWithErrors" default="info">
            <div x-show="tab === 'info'" class="space-y-4">
                <form wire:submit="save" class="space-y-4">
            @include('gp247-admin::partials.store-scope-picker', ['testid' => 'customer-store-select'])
            @if (gp247_config_admin('customer_email'))
                <x-gp247::input type="email"
                    :label="gp247_language_render('customer.email') . (gp247_config_admin('customer_email_required') ? ' *' : '')"
                    name="email" wire:model="form.email" :error="$errors->first('form.email')"
                    :required="(bool) gp247_config_admin('customer_email_required')" />
            @endif

            <x-gp247::input :label="gp247_language_render('customer.first_name')" name="first_name"
                wire:model="form.first_name" :error="$errors->first('form.first_name')" required />

            @if (gp247_config_admin('customer_lastname'))
                <x-gp247::input :label="gp247_language_render('customer.last_name')" name="last_name"
                    wire:model="form.last_name" :error="$errors->first('form.last_name')" />
            @endif

            @if (gp247_config_admin('customer_name_kana'))
                @php($kanaMark = gp247_config_admin('customer_name_kana_required') ? ' *' : '')
                <x-gp247::input :label="gp247_language_render('customer.first_name_kana') . $kanaMark" name="first_name_kana"
                    wire:model="form.first_name_kana" :error="$errors->first('form.first_name_kana')" />
                <x-gp247::input :label="gp247_language_render('customer.last_name_kana') . $kanaMark" name="last_name_kana"
                    wire:model="form.last_name_kana" :error="$errors->first('form.last_name_kana')" />
            @endif

            <x-gp247::input type="password" :label="gp247_language_render('customer.password') . ($editingId ? ' (' . gp247_language_render('admin.leave_blank_keep') . ')' : '')"
                name="password" wire:model="form.password" :error="$errors->first('form.password')" />
            <x-gp247::input type="password" :label="gp247_language_render('customer.confirm_password')"
                name="password_confirmation" wire:model="form.password_confirmation" />

            @if (gp247_config_admin('customer_phone'))
                <x-gp247::input :label="gp247_language_render('customer.phone') . (gp247_config_admin('customer_phone_required') ? ' *' : '')" name="phone"
                    wire:model="form.phone" :error="$errors->first('form.phone')" />
            @endif

            {{-- Address fields: the shared block in Livewire mode (form.*, codes in addressCodes). --}}
            @include('gp247-shop-front::common.shop_address_fields', [
                'addressBlock' => \GP247\Shop\Address\View\AddressBlock::for(
                    ($form['country'] ?? '') !== '' ? $form['country'] : null,
                    \GP247\Shop\Address\AddressForm::CONTEXT_ADMIN_CUSTOMER,
                    mode: \GP247\Shop\Address\View\AddressBlock::MODE_LIVEWIRE,
                    wire: collect(\GP247\Shop\Address\AddressForm::FIELD_ORDER)->mapWithKeys(fn ($f) => [$f => 'form.' . $f])->all(),
                    codesPath: 'addressCodes',
                    storeId: session('adminStoreId') === null ? null : (string) session('adminStoreId'),
                ),
                'testidPrefix' => 'shop-admin-customer',
                'wrapperClass' => 'space-y-4',
                'errorPrefix' => 'form.',
                'countries' => $this->countryOptions(),
                'inputClass' => $inputCls,
                'inputErrorClass' => 'border-red-400 dark:border-red-500',
                'labelClass' => 'mb-2 block text-sm font-medium text-gray-700 dark:text-gray-200',
                'errorClass' => 'mt-1 text-sm text-red-600',
                'hintClass' => 'mt-1 text-xs text-gray-500 dark:text-gray-400',
                'buttonClass' => 'rounded-lg border border-blue-600 bg-white px-3 py-2 text-sm text-blue-700 hover:bg-blue-50 dark:bg-gray-800 dark:text-blue-300',
            ])

            @if (gp247_config_admin('customer_company'))
                <x-gp247::input :label="gp247_language_render('customer.company')" name="company"
                    wire:model="form.company" :error="$errors->first('form.company')" />
            @endif

            @if (gp247_config_admin('customer_birthday'))
                <x-gp247::input type="date" :label="gp247_language_render('customer.birthday')" name="birthday"
                    wire:model="form.birthday" :error="$errors->first('form.birthday')" />
            @endif

            @if (gp247_config_admin('customer_sex'))
                <div class="space-y-1">
                    <label for="customer-sex" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ gp247_language_render('customer.sex') }}{{ gp247_config_admin('customer_sex_required') ? ' *' : '' }}</label>
                    <select id="customer-sex" wire:model="form.sex" class="{{ $inputCls }}" data-testid="admin-customer-sex">
                        <option value=""></option>
                        <option value="1">{{ gp247_language_render('customer.sex_men') }}</option>
                        <option value="0">{{ gp247_language_render('customer.sex_women') }}</option>
                    </select>
                    @error('form.sex')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                </div>
            @endif

            @if (gp247_config_admin('customer_group'))
                {{-- A plain number: the shop keeps no list of group names --}}
                <x-gp247::input type="number" min="1" max="10" :label="gp247_language_render('customer.group') . (gp247_config_admin('customer_group_required') ? ' *' : '')" name="group"
                    wire:model="form.group" :error="$errors->first('form.group')" data-testid="admin-customer-group" />
            @endif

            {{-- Custom fields (admin-defined) --}}
            @php($customDefs = $this->customFieldList())
            @if (is_countable($customDefs) && count($customDefs))
                <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                    <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ gp247_language_render('admin.custom_field.title') }}</p>
                    <div class="space-y-3">
                        @foreach ($customDefs as $field)
                            @php($opts = json_decode($field->default ?? '', true) ?: [])
                            <div>
                                <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ gp247_language_render($field->name) }}@if ($field->required) <span class="text-red-500">*</span>@endif</label>
                                @switch($field->option)
                                    @case('textarea')
                                        <textarea wire:model="customFields.{{ $field->code }}" rows="2" class="{{ $inputCls }}"></textarea>
                                        @break
                                    @case('select')
                                        <select wire:model="customFields.{{ $field->code }}" class="{{ $inputCls }}">
                                            <option value="">--</option>
                                            @foreach ($opts as $optVal => $optLabel)<option value="{{ $optVal }}">{{ $optLabel }}</option>@endforeach
                                        </select>
                                        @break
                                    @case('checkbox')
                                        <div class="flex flex-wrap gap-3">
                                            @foreach ($opts as $optVal => $optLabel)
                                                <x-gp247::checkbox :label="$optLabel" wire:model="customFields.{{ $field->code }}" value="{{ $optVal }}" />
                                            @endforeach
                                        </div>
                                        @break
                                    @case('radio')
                                        <div class="flex flex-wrap gap-3">
                                            @foreach ($opts as $optVal => $optLabel)
                                                <label class="flex cursor-pointer select-none items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-400">
                                                    {{-- WHY: core admin Tailwind bundle ships no accent-* utility (not in
                                                         scan/safelist), so the brand accent is set inline to render blue
                                                         without a rebuild; layout stays on already-built classes. --}}
                                                    <input type="radio" wire:model="customFields.{{ $field->code }}"
                                                        value="{{ $optVal }}" style="accent-color:#2563eb" class="cursor-pointer">
                                                    <span>{{ $optLabel }}</span>
                                                </label>
                                            @endforeach
                                        </div>
                                        @break
                                    @default
                                        {{-- Typed inputs (number/date/month/week/time/email/password/url/color) use
                                             the option name as the native input type; unknown/empty falls back to text. --}}
                                        <input type="{{ $field->option ?: 'text' }}" wire:model="customFields.{{ $field->code }}" class="{{ $inputCls }}"
                                            @if ($field->option === 'password') autocomplete="new-password" @if (!empty($customFieldSaved[$field->code])) placeholder="••••••••" @endif @endif>
                                        @if (!empty($customFieldSaved[$field->code]))
                                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ gp247_language_quickly('admin.custom_field.secret_saved', 'A value is saved. Leave empty to keep it.') }}</p>
                                            @if (empty($field->required))
                                                <x-gp247::checkbox :label="gp247_language_quickly('admin.custom_field.secret_clear', 'Remove the saved value')" wire:model="customFields.{{ $field->code }}__clear" value="1" />
                                            @endif
                                        @endif
                                @endswitch
                                @error('customFields.' . $field->code)<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            <x-gp247::checkbox :label="gp247_language_render('admin.active')" wire:model="form.status" value="1" />

            <div class="flex items-center justify-end border-t border-gray-200 pt-4 dark:border-gray-700">
                <x-gp247::button type="submit" wire:loading.attr="disabled">
                    <i class="fas fa-save"></i> {{ gp247_language_render($editingId ? 'admin.update' : 'admin.submit') }}
                </x-gp247::button>
            </div>
                </form>
            </div>

            {{-- Address sub-panel (1:N) — its own tab, only on edit --}}
            @if ($editingId)
                <div x-show="tab === 'addresses'" x-cloak>
                    @include('gp247-shop-admin::partials.customer-addresses')
                </div>
            @endif
        </x-gp247::tabs>
    </x-gp247::card>

    {{-- Right: list --}}
    <x-gp247::card :title="gp247_language_render('admin.customer.list')">
        <div class="mb-3">
            <x-gp247::search-box :placeholder="$this->searchPlaceholder()" :hint="$this->searchHint()" />
        </div>

        <x-gp247::table :empty="$rows->isEmpty() ? $this->searchEmptyMessage() : null">
            <x-slot:head>
                <tr>
                    @if (gp247_config_admin('customer_email'))
                    <th class="cursor-pointer px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400" wire:click="setSort('email')">
                        {{ gp247_language_render('customer.email') }} @if ($sortField === 'email')<span class="text-[10px]">{{ $sortDir === 'asc' ? '▲' : '▼' }}</span>@endif
                    </th>
                    @endif
                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ gp247_language_render('customer.name') }}</th>
                    @if (gp247_config_admin('customer_address1'))
                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ gp247_language_render('customer.address1') }}</th>
                    @endif
                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ gp247_language_render('admin.status') }}</th>
                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ gp247_language_render('admin.action') }}</th>
                </tr>
            </x-slot:head>

            @foreach ($rows as $row)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-700/50 {{ (string) $row->id === (string) $editingId ? 'bg-blue-100 border-l-4 border-blue-500 dark:bg-blue-900 dark:border-blue-500' : '' }}" wire:key="customer-{{ $row->id }}">
                    @if (gp247_config_admin('customer_email'))
                    <td class="px-4 py-3 text-sm font-medium text-gray-800 dark:text-gray-100">{{ $row->email }}</td>
                    @endif
                    <td class="px-4 py-3 text-sm text-gray-600 dark:text-gray-300">
                        {{ trim($row->first_name . ' ' . $row->last_name) }}
                        @include('gp247-admin::partials.store-scope-line', ['storeId' => $row->store_id])
                    </td>
                    @if (gp247_config_admin('customer_address1'))
                    <td class="px-4 py-3 text-sm text-gray-600 dark:text-gray-300">{{ $row->address1 }}</td>
                    @endif
                    <td class="px-4 py-3"><x-gp247::badge :color="$row->status ? 'green' : 'gray'">{{ $row->status ? gp247_language_render('admin.active') : gp247_language_render('admin.inactive') }}</x-gp247::badge></td>
                    <td class="px-4 py-3">
                        <div class="flex items-center justify-end gap-1">
                            <x-gp247::button size="sm" variant="ghost" wire:click="editRow('{{ $row->id }}')" data-testid="admin-customer-list-edit"><i class="fas fa-edit"></i></x-gp247::button>
                            <x-gp247::button size="sm" variant="ghost" wire:click="delete('{{ $row->id }}')" data-testid="customer-privacy-list-delete"><i class="fas fa-trash-alt text-red-600"></i></x-gp247::button>
                        </div>
                    </td>
                </tr>
            @endforeach
        </x-gp247::table>

        <div class="mt-4">{{ $rows->links('gp247-admin::partials.pagination') }}</div>
    </x-gp247::card>

    {{-- Delete = erase the customer's personal data (US-customer-privacy-admin-delete-complete). --}}
    @include('gp247-shop-admin::partials.customer-erasure')
</div>
