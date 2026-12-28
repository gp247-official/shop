<?php

namespace GP247\Shop\Admin\Livewire;

use GP247\Core\AdminShell\Infrastructure\GP247AdminComponent;
use GP247\Core\Models\AdminConfig;
use GP247\Shop\Models\ShopTax;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;

/**
 * Shop configuration screen (shop-admin Unit) — modern Livewire/TailAdmin port of
 * the legacy AdminShopConfigController (config_shop_default): a single page with
 * tabbed sections (product, customer, order, sendmail, limit-per-page, layout,
 * captcha). Replaces the legacy per-field jQuery x-editable/iCheck flow with a
 * single Save that writes each key back through the AdminConfig model exactly the
 * way the core config controllers do — global keys at GP247_STORE_ID_GLOBAL,
 * store keys at the active admin store. Domain/keys unchanged (MC-008). Gated by
 * `admin_shop_config`.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-005
 * @aidlc-adr ADR-001, ADR-006, ADR-007
 */
class ShopConfigForm extends GP247AdminComponent
{
    protected ?string $permission = 'admin_shop_config';

    /**
     * Canonical admin path this screen authorizes against (ADR-001 Layer-2).
     *
     * Set explicitly so that when this component is embedded as a tab inside the
     * core Configuration hub (store_config, US-SADM-shop-config-into-hub), both the
     * view check and save() still gate on `gp247_admin/shop_config` — never the
     * host's `store_config` path (which would conflate the two permissions;
     * RISK-SEC-config-rbac-uri-collapse).
     *
     * @var string|null
     */
    protected ?string $screenUri = 'gp247_admin/shop_config';

    /** @var array<string, mixed> Config key => current value (bound via wire:model). */
    public array $values = [];

    /** @var array<string, mixed> Values as they were loaded; only those that differ are saved. */
    #[Locked]
    public array $original = [];

    /** @var string Active admin store id (store-scoped configs target this); never taken from the browser. */
    #[Locked]
    public string $storeId = '';

    /**
     * When set (embedded from MultiStore/config/{store}), per-store groups target
     * this store's override instead of the viewer's own store — lets root edit a
     * specific store's customer/order config. #[Locked] so the client cannot forge it.
     *
     * @var string|null
     */
    #[Locked]
    public ?string $scopeStoreIdOverride = null;

    /**
     * Seed the active store and current config values.
     *
     * @return void
     */
    public function mount(): void
    {
        // Pin the canonical screen path (honouring a custom admin prefix) BEFORE
        // parent::mount() authorizes, so the view check gates on shop_config even
        // when this component is embedded in the store_config hub.
        $prefix = defined('GP247_ADMIN_PREFIX') ? GP247_ADMIN_PREFIX : 'gp247_admin';
        $this->screenUri = $prefix . '/shop_config';

        parent::mount();

        $this->storeId = (string) session('adminStoreId', defined('GP247_STORE_ID_ROOT') ? GP247_STORE_ID_ROOT : 1);

        $this->loadValues();
    }

    /**
     * Read the values in effect, and remember them: save() writes only what was changed.
     *
     * @return void
     */
    private function loadValues(): void
    {
        foreach ($this->buildTabs() as $tab) {
            foreach ($tab['fields'] as $field) {
                if ($field['type'] === 'checkbox') {
                    $this->values[$field['key']] = (int) $field['value'];
                } elseif ($field['type'] === 'checklist') {
                    // WHY: legacy stores checklist as JSON array (see gp247_captcha_page).
                    $decoded = json_decode((string) $field['value'], true);
                    $this->values[$field['key']] = is_array($decoded) ? $decoded : [];
                } else {
                    $this->values[$field['key']] = (string) $field['value'];
                }
            }
        }
        $this->original = $this->values;
    }

    /**
     * Whether the admin changed a value since the form was loaded. WHY: writing every field gave a
     * store its own copy of the whole configuration, so changes of the shared one no longer reached
     * it — and put back values somebody else had changed meanwhile.
     *
     * @param string $key
     * @param string $type Field type.
     * @return bool
     *
     * @aidlc-story US-SADM-shop-config-changed-only
     */
    private function changed(string $key, string $type): bool
    {
        if (!array_key_exists($key, $this->original)) {
            return true;
        }
        $plain = static function ($value) use ($type): string {
            if ($type === 'checkbox') {
                return empty($value) ? '0' : '1';
            }
            if ($type === 'checklist') {
                $list = array_map('strval', array_filter((array) $value, static fn ($v): bool => $v !== '' && $v !== null));
                sort($list);

                return (string) json_encode($list);
            }

            return (string) $value;
        };

        return $plain($this->values[$key]) !== $plain($this->original[$key]);
    }

    /**
     * The GLOBAL store id (base tier for per-store config: store rows override it).
     *
     * @return string
     */
    private function globalStoreId(): string
    {
        return (string) (defined('GP247_STORE_ID_GLOBAL') ? GP247_STORE_ID_GLOBAL : '0');
    }

    /**
     * Whether the current viewer is a store-admin bound to a non-root store.
     *
     * WHY session, not a plugin class: adminStoreId is fixed per session by the
     * resolver (root → ROOT; store-admin → their store), so a non-root value means a
     * bound store-admin — no dependency on the MultiStore plugin.
     *
     * @return bool
     */
    private function isBoundStoreAdmin(): bool
    {
        $root = (string) (defined('GP247_STORE_ID_ROOT') ? GP247_STORE_ID_ROOT : '1');
        $sid  = (string) session('adminStoreId', $root);

        return $sid !== '' && $sid !== $root;
    }

    /**
     * Whether the form is editing a specific store's scope (a bound store-admin, or a
     * root embed with scopeStoreIdOverride) rather than the global base. In that mode
     * the global-only product tab is hidden (RISK-SEC-store-admin-edits-global-product).
     *
     * @return bool
     */
    private function inStoreScope(): bool
    {
        return ($this->scopeStoreIdOverride !== null && $this->scopeStoreIdOverride !== '')
            || $this->isBoundStoreAdmin();
    }

    /**
     * Target store id for the per-store groups (customer/order), base = GLOBAL:
     * override wins, else the bound store-admin's own store, else the GLOBAL base.
     *
     * @return string
     */
    private function storeScopeId(): string
    {
        if ($this->scopeStoreIdOverride !== null && $this->scopeStoreIdOverride !== '') {
            return (string) $this->scopeStoreIdOverride;
        }
        if ($this->isBoundStoreAdmin()) {
            return (string) session('adminStoreId');
        }

        return $this->globalStoreId();
    }

    /**
     * Persist one config value to a target store, creating a lazy per-store override
     * row (cloned from the GLOBAL base) when the target row does not yet exist.
     *
     * @param string $key    Config key.
     * @param string $value  New value (already sanitised).
     * @param string $target Target store id.
     * @param string $scope  Field scope: global|store|store_scoped.
     * @return void
     */
    private function persistConfig(string $key, string $value, string $target, string $scope): void
    {
        $global = $this->globalStoreId();

        if (AdminConfig::where('key', $key)->where('store_id', $target)->exists()) {
            AdminConfig::where('key', $key)->where('store_id', $target)->update(['value' => $value]);
            return;
        }

        // No row at the target yet. For a per-store override, clone the group/code/
        // detail metadata from the GLOBAL base row so the new row reads back correctly.
        if ($target !== $global && $scope !== 'global') {
            $base = AdminConfig::where('key', $key)->where('store_id', $global)->first();
            if ($base !== null) {
                AdminConfig::create([
                    'group' => $base->group,
                    'code' => $base->code,
                    'key' => $key,
                    'value' => $value,
                    'store_id' => $target,
                    'sort' => $base->sort,
                    'detail' => $base->detail,
                ]);
            }
        }
    }

    /**
     * Build the tabbed field metadata from the same config groups the legacy
     * screen loads. Read-only; used by mount(), render() and save().
     *
     * Scope levels (ADR shop-admin_shop-config-scope-levels): product = GLOBAL
     * (catalog schema, root-only, hidden in store scope); customer/order =
     * store_scoped (base GLOBAL + per-store override); sendmail/limit/layout/captcha
     * = store (unchanged).
     *
     * @return array<int, array{id:string, label:string, fields:array<int, array<string, mixed>>}>
     */
    private function buildTabs(): array
    {
        $global = defined('GP247_STORE_ID_GLOBAL') ? GP247_STORE_ID_GLOBAL : 0;
        $store = $this->storeId;

        // The same choices as the default the shop is installed with ("auto"), then the rates.
        $taxOptions = [
            'auto' => (string) gp247_language_render('admin.tax.auto'),
            'none' => (string) gp247_language_render('admin.tax.dont_use'),
        ] + ShopTax::pluck('name', 'id')->map(static fn ($v): string => (string) $v)->all();
        $captchaMethods = function_exists('gp247_captcha_get_plugin_installed')
            ? (array) gp247_captcha_get_plugin_installed()
            : [];

        $load = static fn (string $code, $sid) => AdminConfig::getListConfigByCode([
            'code' => $code,
            'storeId' => $sid,
            'keyBy' => 'key',
        ]);

        // Effective loader for the per-store groups (customer/order): the GLOBAL base
        // provides the field list + labels + default values; a store override (when
        // editing a specific store) overlays only the values it has set.
        $editStore = $this->storeScopeId();
        $loadEff = function (string $code) use ($load, $global, $editStore) {
            $base = $load($code, $global);
            if ((string) $editStore === (string) $global) {
                return $base;
            }
            $override = $load($code, $editStore);
            foreach ($base as $key => $row) {
                if (isset($override[$key])) {
                    $row->value = $override[$key]->value;
                }
            }
            return $base;
        };

        $tabs = [];

        // --- Product (GLOBAL: catalog schema, root-only) ---
        // Hidden entirely in store scope so a store-admin / per-store embed cannot edit
        // the platform-wide product config (RISK-SEC-store-admin-edits-global-product).
        if (!$this->inStoreScope()) {
            $fields = [];
            foreach ($load('product_config', $global) as $c) {
                $fields[] = $c->key === 'product_tax'
                    ? $this->field($c, 'select', 'global', $taxOptions, false, '', 'basic')
                    : $this->field($c, 'checkbox', 'global', [], false, '', 'basic');
            }
            foreach ($load('product_config_attribute', $global) as $c) {
                $fields[] = $this->field($c, 'checkbox', 'global', [], false, '', 'attribute');
            }
            foreach ($load('product_config_attribute_required', $global) as $c) {
                $fields[] = $this->field($c, 'checkbox', 'global', [], false, '', 'attribute_required');
            }
            $tabs[] = ['id' => 'product', 'label' => 'admin.shop.config_product', 'fields' => $fields];
        }

        // --- Customer (store_scoped: base GLOBAL + per-store override) ---
        $fields = [];
        // customer_config flags (e.g. "Need verify email") used to be a separate left
        // "basic" column; they are now the FIRST rows of the single right-hand config
        // table (value-only, no "required" counterpart) — mod 20260906T010000.
        $topFields = [];
        foreach ($loadEff('customer_config') as $c) {
            $topFields[] = $this->field($c, 'checkbox', 'store_scoped', [], false, '', 'attribute', '', $this->customerLangFallback($c->key));
        }

        // First name has no config key — it is always used and always required
        // (hardcoded in the register/checkout forms), so it never appeared here.
        // Surface it as a read-only informational row so admins see every field.
        $attrFields = [$this->customerFirstNameField('attribute')];
        foreach ($loadEff('customer_config_attribute') as $c) {
            // customer_address1 is always-on in the legacy screen (disabled).
            $attrFields[] = $this->field($c, 'checkbox', 'store_scoped', [], $c->key === 'customer_address1', '', 'attribute', '', $this->customerLangFallback($c->key));
        }
        // customer_config rows first, then the address/profile fields in canonical order.
        foreach (array_merge($topFields, $this->orderCustomerAttrFields($attrFields)) as $f) {
            $fields[] = $f;
        }

        $fields[] = $this->customerFirstNameField('attribute_required');
        foreach ($loadEff('customer_config_attribute_required') as $c) {
            $fields[] = $this->field($c, 'checkbox', 'store_scoped', [], false, '', 'attribute_required');
        }
        $tabs[] = ['id' => 'customer', 'label' => 'admin.shop.config_customer', 'fields' => $fields];

        // --- Order (store_scoped: base GLOBAL + per-store override) ---
        $fields = [];
        foreach ($loadEff('order_config') as $c) {
            if ($c->key === 'use_shipping') {
                continue; // shown on the Shipping tab (US-shop-shipping-origin-config)
            }
            // WHY: product_buy_out_of_stock only has an effect when product_stock
            // (stock management) is on — surface that relationship as a help note.
            $note = $c->key === 'product_buy_out_of_stock' ? 'admin.order.product_buy_out_of_stock_note' : '';
            $fields[] = $this->field($c, 'checkbox', 'store_scoped', [], false, '', '', $note);
        }
        $tabs[] = ['id' => 'order', 'label' => 'admin.shop.config_order', 'fields' => $fields];

        // --- Shipping (store_scoped): pick-up origin + defaults shared by every carrier
        // (US-shop-shipping-origin-config, mod 20261017T185906). Absent until the site ran
        // gp247:shop-update, so the tab only appears once its rows exist.
        $rows = [];
        foreach ($loadEff('order_config') as $c) {
            if ($c->key === 'use_shipping') {
                $rows[$c->key] = $c;
            }
        }
        foreach ($loadEff('shipping_config') as $c) {
            $rows[$c->key] = $c;
        }
        $fields = [];
        // WHY a fixed layout instead of the rows' `sort`: the core loader sorts DESC by
        // default and the fields read as blocks (status → warehouse → parcel → tracking).
        foreach (self::SHIPPING_LAYOUT as $key => [$group, $type]) {
            if (!isset($rows[$key])) {
                continue;
            }
            $field = $this->field($rows[$key], $type, 'store_scoped', [], false, '', '', 'admin.shipping.hint_' . $key);
            $field['group'] = $group;
            if ($key === 'use_shipping') {
                $field['label'] = 'admin.shipping.enable';
            }
            $fields[] = $field;
        }
        if (count($fields) > 1) {
            $tabs[] = ['id' => 'shipping', 'label' => 'admin.shop.config_shipping', 'fields' => $fields];
        }

        // --- Sendmail (store) ---
        $fields = [];
        foreach ($load('sendmail_config', $store) as $c) {
            $fields[] = $this->field($c, 'checkbox', 'store');
        }
        $tabs[] = ['id' => 'sendmail', 'label' => 'admin.shop.config_sendmail', 'fields' => $fields];

        // --- Limit per page / display (store, numeric) ---
        $fields = [];
        foreach ($load('display_config', $store) as $c) {
            $fields[] = $this->field($c, 'number', 'store');
        }
        $tabs[] = ['id' => 'limit', 'label' => 'admin.shop.config_limit_per_page', 'fields' => $fields];

        // --- Layout (store) ---
        $fields = [];
        foreach ($load('config_layout', $store) as $c) {
            $fields[] = $this->field($c, 'checkbox', 'store');
        }
        $tabs[] = ['id' => 'layout', 'label' => 'admin.shop.config_layout', 'fields' => $fields];

        // --- Captcha (store) ---
        $captchaPages = [
            'register' => gp247_language_render('admin.captcha.captcha_page_register'),
            'forgot'   => gp247_language_render('admin.captcha.captcha_page_forgot_password'),
            'checkout' => gp247_language_render('admin.captcha.captcha_page_checkout'),
            'contact'  => gp247_language_render('admin.captcha.captcha_page_contact'),
            'privacy'  => gp247_language_render('admin.captcha.captcha_page_privacy'),
            'review'   => gp247_language_render('admin.captcha.captcha_page_review'),
        ];
        $fields = [];
        foreach ($load('captcha_config', $store) as $c) {
            $type = match ($c->key) {
                'captcha_mode' => 'checkbox',
                'captcha_method' => 'select',
                'captcha_page' => 'checklist',
                default => 'text',
            };
            $options = match ($c->key) {
                'captcha_method' => $captchaMethods,
                'captcha_page' => $captchaPages,
                default => [],
            };
            $fields[] = $this->field($c, $type, 'store', $options);
        }
        $tabs[] = ['id' => 'captcha', 'label' => 'admin.shop.config_captcha', 'fields' => $fields];

        return $tabs;
    }

    /**
     * Normalise one AdminConfig row into field metadata.
     *
     * @param object $c           AdminConfig row (key, value, detail).
     * @param string $type        Render type: checkbox|select|number|text.
     * @param string $scope       global|store (target store_id on save).
     * @param array<int|string, string> $options Select options (value => label).
     * @param bool   $disabled    Render disabled + skip on save.
     * @param string $labelSuffix Appended to the label (e.g. " (*)").
     * @return array<string, mixed>
     */
    private function field($c, string $type, string $scope, array $options = [], bool $disabled = false, string $labelSuffix = '', string $section = '', string $note = '', string $labelFallback = ''): array
    {
        return [
            'key' => $c->key,
            // When the config row has no `detail` label (a seeded field whose i18n
            // detail is empty renders as a blank row — e.g. customer_company on older
            // installs, mod 20260906T010000): prefer the caller's canonical lang code
            // ($labelFallback, resolved by gp247_language_render), otherwise humanize
            // the key as a last resort.
            'label' => ($c->detail === null || $c->detail === '')
                ? ($labelFallback !== ''
                    ? $labelFallback
                    : ucfirst(trim(str_replace('_', ' ', preg_replace('/^(customer|product|order)_/', '', (string) $c->key)))))
                : $c->detail,
            'labelSuffix' => $labelSuffix,
            'type' => $type,
            'scope' => $scope,
            'options' => $options,
            'disabled' => $disabled,
            'value' => $c->value,
            'section' => $section,
            // Optional help text (language code) rendered under the field.
            'note' => $note,
        ];
    }

    /**
     * Canonical i18n code for a customer config attribute whose DB `detail` is blank.
     *
     * Older installs seeded some customer rows (e.g. `customer_company`) with an empty
     * `detail`, so the label rendered blank. Map the key to its documented lang code
     * `admin.customer.config_manager.<name>` (name = key without the `customer_`
     * prefix) so gp247_language_render resolves the real translated label
     * ("Sử dụng Công Ty" / "Use COMPANY"), matching the seeded language rows.
     *
     * @param string $key Config key (e.g. `customer_company`).
     * @return string Lang code (e.g. `admin.customer.config_manager.company`).
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-005
     */
    private function customerLangFallback(string $key): string
    {
        return 'admin.customer.config_manager.' . preg_replace('/^customer_/', '', $key);
    }

    /**
     * Build the synthetic, read-only "first name" row for the customer tab.
     *
     * First name has no AdminConfig key: it is always used and always required
     * (hardcoded in the register/checkout forms). This informational row lets the
     * admin see it alongside the configurable fields. Pre-checked (value=1) and
     * disabled, so save() skips it — nothing is written to AdminConfig.
     *
     * @param string $section 'attribute' (Value column) or 'attribute_required'.
     * @return array<string, mixed> Field metadata, shaped like field().
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-005
     */
    private function customerFirstNameField(string $section): array
    {
        $key = $section === 'attribute_required' ? 'customer_firstname_required' : 'customer_firstname';
        $row = (object) [
            'key' => $key,
            'detail' => 'admin.customer.config_manager.first_name',
            'value' => '1',
        ];

        return $this->field($row, 'checkbox', 'global', [], true, '', $section);
    }

    /**
     * Order the customer attribute (Value-column) fields for display.
     *
     * The legacy screen orders by config `sort` DESC, which is fragile. Impose an
     * explicit order — first name, last name, then address 1..3 — and keep every
     * other field in its original (incoming) order after them. Relies on PHP 8.0+
     * stable usort so unlisted fields are not reshuffled.
     *
     * @param array<int, array<string, mixed>> $fields Attribute-section fields.
     * @return array<int, array<string, mixed>> Fields in display order.
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-005
     */
    private function orderCustomerAttrFields(array $fields): array
    {
        // WHY: administrative fields (city/district) precede the street address
        // lines so the tab mirrors the canonical address order (QĐ-3).
        $priority = [
            'customer_firstname' => 1,
            'customer_lastname'  => 2,
            'customer_city'      => 3,
            'customer_district'  => 4,
            'customer_address1'  => 5,
            'customer_address2'  => 6,
            'customer_address3'  => 7,
        ];
        usort(
            $fields,
            static fn ($a, $b): int => ($priority[$a['key']] ?? PHP_INT_MAX) <=> ($priority[$b['key']] ?? PHP_INT_MAX),
        );

        return $fields;
    }

    /**
     * Persist every editable field back to AdminConfig using the same scope rules
     * as the core config controllers (global vs active store).
     *
     * @return void
     * @throws \GP247\Core\AdminShell\Domain\AuthorizationException When denied.
     */
    public function save(): void
    {
        $this->authorizeAction('update');
        $this->validateShippingValues();
        $this->validateListSizes();

        foreach ($this->buildTabs() as $tab) {
            foreach ($tab['fields'] as $field) {
                if ($field['disabled']) {
                    continue;
                }
                $key = $field['key'];
                if (!array_key_exists($key, $this->values) || !$this->changed($key, $field['type'])) {
                    continue;
                }

                if ($field['type'] === 'checkbox') {
                    $value = empty($this->values[$key]) ? 0 : 1;
                } elseif ($field['type'] === 'checklist') {
                    // WHY: legacy reads checklist via json_decode (gp247_captcha_page).
                    $selected = array_values(array_filter(
                        (array) ($this->values[$key] ?? []),
                        static fn ($v): bool => $v !== '' && $v !== null,
                    ));
                    $value = json_encode($selected);
                } else {
                    // WHY: escape at the boundary like the core config update (XSS).
                    $value = gp247_text_plain((string) $this->values[$key]);
                }

                $targetStore = $this->targetStoreForScope($field['scope']);
                $this->persistConfig($key, (string) $value, $targetStore, $field['scope']);
            }
        }

        AdminConfig::forgetMemo();
        $this->loadValues();
        $this->notify('success', gp247_language_render('admin.msg_change_success'));
    }

    /**
     * Resolve the target store id a field of the given scope writes to.
     *
     * @param string $scope global|store|store_scoped.
     * @return string Target store id.
     */
    private function targetStoreForScope(string $scope): string
    {
        if ($scope === 'global') {
            return $this->globalStoreId();
        }
        if ($scope === 'store_scoped') {
            // Base = GLOBAL; a bound store-admin / override targets its store row.
            return $this->storeScopeId();
        }

        // 'store' (sendmail/limit/layout/captcha): the viewer's own store, but an
        // override embed retargets to that store so root can edit store X's copy.
        if ($this->scopeStoreIdOverride !== null && $this->scopeStoreIdOverride !== '') {
            return (string) $this->scopeStoreIdOverride;
        }

        return $this->storeId;
    }

    /**
     * Shipping tab layout: key => [block, field type], in display order.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const SHIPPING_LAYOUT = [
        'use_shipping' => ['status', 'checkbox'],
        'shipping_origin_name' => ['origin', 'text'],
        'shipping_origin_phone' => ['origin', 'text'],
        'shipping_origin_country' => ['origin', 'text'],
        'shipping_origin_province' => ['origin', 'text'],
        'shipping_origin_ward' => ['origin', 'text'],
        'shipping_origin_district' => ['origin', 'text'],
        'shipping_origin_address' => ['origin', 'text'],
        'shipping_default_weight' => ['parcel', 'number'],
        'shipping_sync_interval' => ['tracking', 'number'],
        'shipping_cod_auto_record' => ['tracking', 'checkbox'],
    ];

    /**
     * Reject shipping values a carrier cannot use, before anything is saved.
     *
     * @return void
     * @throws \Illuminate\Validation\ValidationException
     *
     * @aidlc-unit shop-shipping
     * @aidlc-story US-shop-shipping-origin-config
     */
    private function validateShippingValues(): void
    {
        $rules = [];
        $attributes = [];
        foreach ([
            'shipping_default_weight' => 'nullable|integer|min:1|max:100000',
            'shipping_sync_interval' => 'nullable|integer|min:5|max:1440',
            'shipping_origin_country' => 'nullable|alpha|size:2',
            'shipping_origin_phone' => 'nullable|string|max:30',
        ] as $key => $rule) {
            if (array_key_exists($key, $this->values)) {
                $rules['values.' . $key] = $rule;
                $attributes['values.' . $key] = (string) gp247_language_render('admin.shipping.' . substr($key, strlen('shipping_')));
            }
        }
        if ($rules !== []) {
            $this->validate($rules, [], $attributes);
        }
    }

    /**
     * Rows per list: a number no page can show, or a huge one, makes every list of the shop fail
     * or crawl. Only a value changed now is checked, so an old one never blocks the rest.
     *
     * @return void
     * @throws \Illuminate\Validation\ValidationException
     *
     * @aidlc-story US-SADM-small-form-guards
     */
    private function validateListSizes(): void
    {
        $rules = [];
        $attributes = [];
        foreach ($this->buildTabs() as $tab) {
            if ($tab['id'] !== 'limit') {
                continue;
            }
            foreach ($tab['fields'] as $field) {
                if (array_key_exists($field['key'], $this->values) && $this->changed($field['key'], $field['type'])) {
                    $rules['values.' . $field['key']] = 'required|integer|min:1|max:1000';
                    $attributes['values.' . $field['key']] = (string) gp247_language_render($field['label']);
                }
            }
        }
        if ($rules === []) {
            return;
        }
        try {
            $this->validate($rules, [], $attributes);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // The field may be in a tab that is not open: say it where it is always seen too.
            $this->notify('error', $e->validator->errors()->first());

            throw $e;
        }
    }

    /**
     * Status, carriers and missing prerequisites shown at the top of the Shipping tab,
     * computed from the values on screen (so the warnings follow unsaved edits).
     *
     * @return array{on: bool, providers: array<int, array<string, mixed>>, warnings: array<int, string>, pluginsUrl: string} warnings are translated sentences.
     *
     * @aidlc-unit shop-shipping
     * @aidlc-story US-shop-shipping-origin-config
     * @aidlc-story US-shop-shipping-readiness-check
     */
    private function shippingOverview(): array
    {
        $registry = \GP247\Shop\Shipping\ShippingProviderRegistry::instance();
        $providers = [];
        foreach (array_keys($registry->enabled()) as $key) {
            $definition = (array) ($registry->definition($key) ?? []);
            $route = (string) ($definition['settings_route'] ?? '');
            $class = gp247_extension_get_namespace(type: 'Plugins', key: $key) . '\\AppConfig';
            $providers[] = [
                'key' => $key,
                'title' => class_exists($class) ? (string) ((new $class)->title ?: $key) : $key,
                'caps' => $registry->capabilities($key),
                'url' => ($route !== '' && \Illuminate\Support\Facades\Route::has($route)) ? gp247_route_admin($route) : '',
            ];
        }

        // WHY one source: plugin settings screens show the same conditions (US-shop-shipping-readiness-check).
        // The on/off switch has its own status strip here, so it is not repeated as a warning.
        $edited = array_intersect_key($this->values, array_flip(['use_shipping', 'customer_city', 'customer_ward', 'customer_district',
            'shipping_origin_province', 'shipping_origin_address', 'shipping_origin_phone']));
        $warnings = [];
        foreach (\GP247\Shop\Shipping\ShippingSettings::readiness($this->storeScopeId(), null, $edited) as $check) {
            if (!$check->passed() && $check->key !== 'shipping_enabled') {
                $warnings[] = $check->message;
            }
        }

        return [
            'on' => !empty($this->values['use_shipping']),
            'providers' => $providers,
            'warnings' => $warnings,
            'pluginsUrl' => function_exists('gp247_route_admin') ? gp247_route_admin('admin_plugin.index') : '#',
        ];
    }

    /**
     * @return View
     */
    public function render(): View
    {
        return view('gp247-shop-admin::config-form', [
            'tabs' => $this->buildTabs(),
            'shippingOverview' => $this->shippingOverview(),
            'sendmailStatus' => (bool) (function_exists('gp247_config_admin') ? gp247_config_admin('email_action_mode') : false),
            'adminConfigUrl' => function_exists('gp247_route_admin') ? gp247_route_admin('admin_config.index') : '#',
        ])->layout('gp247-admin::layouts.admin', [
            'title' => gp247_language_render('admin.menu_titles.shop_config'),
        ]);
    }
}
