<?php

namespace GP247\Shop;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\DB;
use GP247\Shop\Commands\ShopInstall;
use GP247\Shop\Commands\ShopUninstall;
use GP247\Shop\Commands\ShopUpdate;
use GP247\Shop\Commands\ShopSample;
use GP247\Shop\Commands\ShopClearCart;
use GP247\Shop\Commands\ShopSearchIndex;
use GP247\Shop\Middleware\CurrencyMiddleware;
use GP247\Shop\Middleware\EmailIsVerifiedMiddleware;
use GP247\Shop\Middleware\CustomerAuth;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Support\Facades\Validator;
use GP247\Shop\Admin\Models\AdminProduct;
class ShopServiceProvider extends ServiceProvider
{

    protected function initial()
    {
        //Create directory
        try {
            if (!is_dir($directory = app_path('GP247/Shop/Api'))) {
                mkdir($directory, 0777, true);
            }
            if (!is_dir($directory = app_path('GP247/Shop/Controllers'))) {
                mkdir($directory, 0777, true);
            }
            if (!is_dir($directory = app_path('GP247/Shop/Admin/Controllers'))) {
                mkdir($directory, 0777, true);
            }
        } catch (\Throwable $e) {
            $msg = '#GP247-SHOP:: '.$e->getMessage().' - Line: '.$e->getLine().' - File: '.$e->getFile();
            echo $msg;
            exit;
        }

                
        //Load publish
        try {
            $this->registerPublishing();
        } catch (\Throwable $e) {
            $msg = '#GP247-SHOP:: '.$e->getMessage().' - Line: '.$e->getLine().' - File: '.$e->getFile();
            echo $msg;
            exit;
        }

        try {
            $this->commands([
                ShopInstall::class,
                ShopUninstall::class,
                ShopUpdate::class,
                ShopSample::class,
                ShopClearCart::class,
                ShopSearchIndex::class,
            ]);
        } catch (\Throwable $e) {
            $msg = '#GP247-SHOP:: '.$e->getMessage().' - Line: '.$e->getLine().' - File: '.$e->getFile();
            gp247_report($msg);
            echo $msg;
            exit;
        }
    }

    /**
     * Bootstrap services.
     *
     * @return void
     */
    public function boot()
    {

        $this->initial();

        if (function_exists('gp247_check_core_actived') && gp247_check_core_actived()) {

            //Load helper
            try {
                foreach (glob(__DIR__.'/Library/Helpers/*.php') as $filename) {
                    require_once $filename;
                }
            } catch (\Throwable $e) {
                $msg = '#GP247-SHOP:: '.$e->getMessage().' - Line: '.$e->getLine().' - File: '.$e->getFile();
                gp247_report($msg);
                echo $msg;
                exit;
            }

            //Boot process GP247
            try {
                $this->bootDefault();
            } catch (\Throwable $e) {
                $msg = '#GP247-SHOP:: '.$e->getMessage().' - Line: '.$e->getLine().' - File: '.$e->getFile();
                gp247_report($msg);
                echo $msg;
                exit;
            }


            try {
                $this->registerRouteMiddleware();
            } catch (\Throwable $e) {
                $msg = '#GP247-SHOP:: '.$e->getMessage().' - Line: '.$e->getLine().' - File: '.$e->getFile();
                gp247_report($msg);
                echo $msg;
                exit;
            }

            $this->loadViewsFrom(__DIR__.'/Views/admin', 'gp247-shop-admin');
            $this->loadViewsFrom(__DIR__.'/Views/templates/GP247Front', 'gp247-shop-front');

            // Shop's half of the default template (screen/shop_*, account/, auth/,
            // email/, livewire/, partials/) is served straight from this package:
            // append it as the last hint path of the template namespace that
            // gp247/front opened, so an unpublished site still renders every shop
            // screen (US-TPL-template-vendor-resident, modification 20260913T200309).
            // WHY appended, not prepended: app/GP247/Templates (a site's published
            // override) must keep winning, and front's own views come first for the
            // same reason they do at publish time — the two trees never overlap.
            $this->loadViewsFrom(__DIR__.'/Views/templates', 'GP247TemplatePath');

            // Storefront Livewire (storefront Unit, ADR-006): register the interactive
            // cart/filter/checkout components for the front end. Additive: legacy ajax
            // routes remain; these components are opt-in from blade templates (strangler).
            try {
                $this->registerStorefrontLivewire();
            } catch (\Throwable $e) {
                $msg = '#GP247-SHOP::storefront-livewire:: '.$e->getMessage().' - Line: '.$e->getLine().' - File: '.$e->getFile();
                gp247_report($msg);
            }

            // Modern admin (shop-admin Unit, ADR-006/007): register the TailAdmin
            // Livewire screens against the core admin shell via the shared core
            // registrar. Additive + reversible (strangler) — legacy AdminLTE shop
            // admin views untouched. shop inherits from core, not from front.
            $this->registerAdminShell();

            // Carrier webhooks of the standard shipping layer: outside the storefront
            // middleware group on purpose (ADR shop-shipping_webhook-routing).
            $this->loadRoutesFrom(__DIR__.'/Routes/Webhook/shipping.php');

            $this->registerApiCommerceRateLimiters();
            $this->registerApiCommerceSwitch();
            $this->registerBackupDataGroups();
            $this->registerCustomerPasswordPolicy();
            // Sync event types of orders, stock, products and customers (US-api-admin-write-shop-events).
            \GP247\Shop\Services\ShopEvents::register();
            // Where shop keeps customers' personal data and when they cannot be erased yet
            // (US-customer-privacy-declare-shop-data).
            \GP247\Shop\Privacy\ShopPersonalData::register();
            // How long shop data is kept, and the sign-in that keeps an unused account (US-personal-data-retention-inactive-accounts).
            \GP247\Shop\Privacy\ShopRetention::register();
            \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, [\GP247\Shop\Privacy\CustomerActivity::class, 'onLogin']);
            \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, [\GP247\Shop\Services\MergeCartOnSignIn::class, 'handle']);
            // The erasure box polls its progress every second: not an operation worth a log row each.
            $logExcept = (string) config('gp247-config.admin.admin_log_livewire_except', \GP247\Core\AdminShell\Support\LivewireOperationLog::DEFAULT_EXCEPT);
            if (!in_array('tickErasure', array_map('trim', explode(',', $logExcept)), true)) {
                $logExcept = trim($logExcept . ',tickErasure', ',');
                config(['gp247-config.admin.admin_log_livewire_except' => $logExcept]);
            }
            // The search index rebuild polls one slice per second (US-SADM-product-search-settings).
            // The product list counts a broad search's total once its page shows (US-SADM-product-list-find): a read.
            foreach (['tickSearchIndex', 'countSearchTotal'] as $action) {
                if (!in_array($action, array_map('trim', explode(',', $logExcept)), true)) {
                    $logExcept = trim($logExcept . ',' . $action, ',');
                }
            }
            config(['gp247-config.admin.admin_log_livewire_except' => $logExcept]);
            // "Product search index not built" in System alerts and gp247:doctor (US-SADM-product-search-settings).
            if (class_exists(\GP247\Core\AdminShell\Support\AdminAlertRegistry::class) && function_exists('gp247_shop_installed') && gp247_shop_installed()) {
                \GP247\Core\AdminShell\Support\AdminAlertRegistry::register(\GP247\Shop\Search\ProductSearchHealthCheck::class);
            }

            // REST API (v1 + v2) through the core seam, only once shop tables exist
            // (US-CMP-api-package-route-registration).
            foreach (array_merge(glob(__DIR__.'/Routes/Api/*.php'), glob(__DIR__.'/Routes/Api/v2/*.php')) as $apiRouteFile) {
                \GP247\Core\Api\Support\ApiRouteRegistrar::register($apiRouteFile, '00_00_00_create_tables_shop');
            }

            //Add module to homepage admin
            gp247_add_module('homepage', 'gp247-shop-admin::component.order_month');
            gp247_add_module('homepage', 'gp247-shop-admin::component.order_year');
            gp247_add_module('homepage', 'gp247-shop-admin::component.new_order');
            gp247_add_module('homepage', 'gp247-shop-admin::component.new_customer');
            gp247_add_module('homepage', 'gp247-shop-admin::component.top_info');
            // Who may see these home blocks: whoever may open the screen with the same data.
            // (top_info filters its own figures.)
            config(['gp247-config.admin.home_block_screens' => [
                'gp247-shop-admin::component.order_month'  => 'admin_order.index',
                'gp247-shop-admin::component.order_year'   => 'admin_order.index',
                'gp247-shop-admin::component.new_order'    => 'admin_order.index',
                'gp247-shop-admin::component.new_customer' => 'admin_customer.index',
            ] + (array) config('gp247-config.admin.home_block_screens', [])]);

            try {
                $this->validationExtend();
            } catch (\Throwable $e) {
                $msg = '#GP247-SHOP:: '.$e->getMessage().' - Line: '.$e->getLine().' - File: '.$e->getFile();
                gp247_report($msg);
                echo $msg;
                exit;
            }

            $this->eventRegister();

        }
    }

    /**
     * Register services.
     *
     * @return void
     */
    public function register()
    {
        $this->mergeConfigFrom(__DIR__.'/Config/config.php', 'gp247-config');
        // Cart storage of CartService; bindIf so a site or plugin can bind its own store first.
        $this->app->bindIf(\GP247\Shop\Services\Cart\CartStore::class, \GP247\Shop\Services\Cart\SessionCartStore::class);
        // Checkout state of the web (session keys read by plugins); bindIf so it can be replaced.
        $this->app->bindIf(\GP247\Shop\Services\Checkout\CheckoutState::class, \GP247\Shop\Services\Checkout\SessionCheckoutState::class);
        // Emails of personal data requests (the core decides when, the shop writes them). WHY a
        // plain bind: it replaces the core's silent default, whichever provider registered first.
        if (interface_exists(\GP247\Core\PersonalData\Domain\Requests\PrivacyMailer::class)) {
            $this->app->bind(\GP247\Core\PersonalData\Domain\Requests\PrivacyMailer::class, \GP247\Shop\Privacy\ShopPrivacyMailer::class);
        }
        // Address providers of country plugins: one registry / resolver / service per request,
        // so a provider is instantiated and asked for its schema once. scoped(), not singleton():
        // they memoise which plugins are enabled, so a long-lived worker must not keep them
        // (ADR shop-address_provider-capability-contract).
        $this->app->scoped(\GP247\Shop\Address\AddressProviderRegistry::class);
        $this->app->scoped(\GP247\Shop\Address\AddressForm::class);
        $this->app->scoped(\GP247\Shop\Address\AddressService::class);
        if (file_exists(__DIR__.'/Library/Const.php')) {
            require_once(__DIR__.'/Library/Const.php');
        }
        //Add middleware to front
        $configFrontMiddleware = config('gp247-config.front.middleware');
        $configFrontMiddleware[] = 'check.currency';
        $configFrontMiddleware[] = 'check.email_verified';
        // A customer locked after signing in is signed out on any storefront page (US-LW-customer-locked-login-block)
        $configFrontMiddleware[] = 'customer.locked_logout';
        config(['gp247-config.front.middleware' => $configFrontMiddleware]);

        //Exclude route language
        $arrShopRouteExcludeLanguage = [
            'customer.index',
            'customer.order_list',
            'customer.order_detail',
            'customer.address_list',
            'customer.update_address',
            'customer.change_password',
            'customer.change_infomation',
            'customer.address_detail',
            'customer.verify',
            'customer.verify_process'
        ];
        $configFrontRoute = config('gp247-config.front.route.GP247_ROUTE_EXCLUDE_LANGUAGE','');
        $configFrontRoute .= ','.implode(',', $arrShopRouteExcludeLanguage);
        config(['gp247-config.front.route.GP247_ROUTE_EXCLUDE_LANGUAGE' => $configFrontRoute]);

        //Config for file manager
        $formatConfig = [
            'folder_name' => 'format_folder_name',
            'startup_view' => 'grid',
            'max_size' => 30000, // size in KB
            'valid_mime' => [
                'image/jpeg',
                'image/pjpeg',
                'image/png',
                'image/gif',
                'image/webp',
            ],
        ];
        foreach (['product', 'category', 'brand', 'supplier', 'customer'] as $item) {
            $formatConfig['folder_name'] = $item;
            config(['lfm.folder_categories.'.$item => $formatConfig]);
        }

        //Config for customer auth
        $this->mergeConfigFrom(__DIR__.'/Config/customer_auth_guards.php', 'auth.guards');
        $this->mergeConfigFrom(__DIR__.'/Config/customer_auth_passwords.php', 'auth.passwords');
        $this->mergeConfigFrom(__DIR__.'/Config/customer_auth_providers.php', 'auth.providers');

        // Register shop page-types into the LayoutBlock "Page" scope registry
        // (front.layout_page) from the ShopLayoutPage enum — single source of
        // truth (token + label + registration in one place; ADR
        // front-admin_layout-page-enum-catalog, modification 20260729T054157).
        // Values are i18n label codes (seeded in DataShopInitializeSeeder, group
        // admin.layout_block_page); same runtime-append idiom as the News plugin.
        config([
            'gp247-config.front.layout_page' => array_merge(
                (array) config('gp247-config.front.layout_page', []),
                \GP247\Shop\Support\ShopLayoutPage::registry()
            ),
        ]);

        $this->registerSeoIndexingSignals();

        $this->registerPaymentRequestPurposes();

    }

    /**
     * Tell gp247/front which shop pages must stay out of search results: the
     * visitor's own pages (cart, wishlist/compare, checkout, order, account,
     * payment link) and the product filter's query parameters (the
     * `#[Url]` properties of ProductFilter). Front owns the decision and the
     * tag; the shop only lists its own routes (ADR-seo-indexing-signals).
     *
     * A new `#[Url]` filter property must be added to the parameter list here.
     *
     * @return void
     *
     * @aidlc-unit seo
     * @aidlc-story US-SEO-robots-meta, US-SEO-002, US-SEO-content-type-registry
     */
    private function registerSeoIndexingSignals(): void
    {
        $append = fn (string $key, array $values) => config([$key => array_values(array_unique(array_merge(
            (array) config($key, []),
            $values
        )))]);

        $append('gp247-config.front.seo_noindex_routes', [
            'cart', 'cart.*', 'checkout*', 'order.*', 'customer.*', 'payment_request.*',
        ]);
        $append('gp247-config.front.seo_noindex_query_params', [
            'filter_sort', 'price', 'brand', 'keyword',
        ]);
        // Tables whose form shows custom fields: offered first on the Custom field screen.
        config(['gp247-config.admin.custom_field_types' => array_merge((array) config('gp247-config.admin.custom_field_types', []), [
            // WHY not (new Model)->getTable(): a model booted here loses the events it registers (its new ids).
            GP247_DB_PREFIX . 'shop_product',
            GP247_DB_PREFIX . 'shop_customer',
        ])]);
        // Who is told about a new order or a payment to check, and what the notice opens.
        config(['gp247-config.admin.notice_types' => array_merge((array) config('gp247-config.admin.notice_types', []), \GP247\Shop\Support\ShopNotices::types())]);
        // A payment under way can be finished while the store is in maintenance.
        config(['gp247-config.front.maintenance_open_routes' => array_merge(
            (array) config('gp247-config.front.maintenance_open_routes', []),
            [[\GP247\Shop\Support\PaymentDuringMaintenance::class, 'allows']]
        )]);
        // Content with its own SEO values (US-SEO-content-type-registry, ADR-seo-content-meta-table).
        config(['gp247-config.front.seo_content_types' => array_merge(
            (array) config('gp247-config.front.seo_content_types', []),
            [
                // `source`: where the content lives, for the SEO check and listing tools
                // (US-SEO-content-type-registry, modification 20261120T212919).
                'product' => ['label' => 'admin.seo.type_product', 'route' => 'product.detail', 'source' => [
                    'table' => 'shop_product', 'class' => \GP247\Shop\Models\ShopProduct::class,
                    'desc' => 'shop_product_description', 'fk' => 'product_id', 'name' => 'name',
                    'text' => ['content'], 'edit_route' => 'admin_product.edit',
                ]],
                'category' => ['label' => 'admin.seo.type_category', 'route' => 'category.detail', 'source' => [
                    'table' => 'shop_category', 'class' => \GP247\Shop\Models\ShopCategory::class,
                    'desc' => 'shop_category_description', 'fk' => 'category_id', 'name' => 'name',
                    'edit_route' => 'admin_category.edit',
                ]],
                'brand' => ['label' => 'admin.seo.type_brand', 'route' => 'brand.detail', 'source' => [
                    'table' => 'shop_brand', 'class' => \GP247\Shop\Models\ShopBrand::class,
                    'name' => 'name', 'edit_route' => 'admin_brand.edit',
                ]],
            ]
        )]);
    }

    /**
     * Payment requests (money in/out outside checkout) belong to the shop: register their
     * defaults — the free-form purpose, the "recorded by hand" gateway — the two order
     * purposes (collect an order's balance, refund an order), the shop's currency list
     * (code => decimals) and the encrypted link-token column. Payment plugins add their
     * gateways and purposes to the same `gp247-config.payment` arrays.
     *
     * WHY whole-array writes: purpose keys contain dots ("order.balance"), which
     * dot-notation config() would split into nested keys.
     *
     * @return void
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-order-payment-request-balance
     * @aidlc-story US-SADM-order-payment-request-refund
     */
    private function registerPaymentRequestPurposes(): void
    {
        $payment = (array) config('gp247-config.payment', []);
        // Defaults first, so whatever a payment plugin registered (gateways, purposes)
        // is kept whichever provider ran first.
        $payment['purposes'] = array_merge([
            'free' => [
                'label' => 'admin.payment_request.purpose_free',
                'directions' => ['in', 'out'],
                'resolver' => null,
            ],
        ], (array) ($payment['purposes'] ?? []), [
            \GP247\Shop\Payment\OrderBalancePurpose::KEY => [
                'label' => 'admin.order.payment_request_purpose_balance',
                'directions' => ['in'],
                'resolver' => \GP247\Shop\Payment\OrderBalancePurpose::class,
                'available' => [\GP247\Shop\Payment\OrderPurpose::class, 'available'],
                'subject' => [
                    'types' => [\GP247\Shop\Payment\OrderPurpose::SUBJECT_TYPE => 'admin.order.payment_request_subject_order'],
                    'label' => 'admin.order.payment_request_subject_order',
                    'help' => 'admin.order.payment_request_subject_help',
                ],
            ],
            // The payment of an order placed through the API: like order.balance, plus the order
            // status follows the gateway. Made by the API only, so admins do not pick it.
            \GP247\Shop\Payment\OrderCheckoutPurpose::KEY => [
                'label' => 'admin.order.payment_request_purpose_balance',
                'directions' => ['in'],
                'resolver' => \GP247\Shop\Payment\OrderCheckoutPurpose::class,
                'available' => [\GP247\Shop\Payment\OrderPurpose::class, 'available'],
                'pickable' => false,
                'subject' => [
                    'types' => [\GP247\Shop\Payment\OrderPurpose::SUBJECT_TYPE => 'admin.order.payment_request_subject_order'],
                    'label' => 'admin.order.payment_request_subject_order',
                    'help' => 'admin.order.payment_request_subject_help',
                ],
            ],
            \GP247\Shop\Payment\OrderRefundPurpose::KEY => [
                'label' => 'admin.order.payment_request_purpose_refund',
                'directions' => ['out'],
                'resolver' => \GP247\Shop\Payment\OrderRefundPurpose::class,
                'available' => [\GP247\Shop\Payment\OrderPurpose::class, 'available'],
                'subject' => [
                    'types' => [\GP247\Shop\Payment\OrderPurpose::SUBJECT_TYPE => 'admin.order.payment_request_subject_order'],
                    'label' => 'admin.order.payment_request_subject_order',
                    'help' => 'admin.order.payment_request_subject_help',
                ],
            ],
        ]);
        // WHY a [class, method] callable and not a closure: config:cache must be able to
        // serialise the config.
        $payment['currencies'] ??= [\GP247\Shop\Payment\OrderPurpose::class, 'currencyCatalog'];
        $payment['currency_labels'] ??= [\GP247\Shop\Payment\OrderPurpose::class, 'currencyLabels'];
        $payment['gateways'] = array_merge([
            'manual' => [
                'label' => 'admin.payment_request.gateway_manual',
                'capabilities' => ['collect', 'refund', 'payout'],
                'driver' => \GP247\Shop\Payment\Gateways\ManualGateway::class,
            ],
        ], (array) ($payment['gateways'] ?? []));
        config(['gp247-config.payment' => $payment]);

        // The payment link token is encrypted at rest: let gp247:doctor and the key
        // rotation cover it (they skip the column while the table is not there yet).
        $security = (array) config('gp247-config.security', []);
        $columns = (array) ($security['encrypted_columns'] ?? []);
        $columns['payment_request'] = array_values(array_unique(array_merge((array) ($columns['payment_request'] ?? []), ['public_token_enc'])));
        $security['encrypted_columns'] = $columns;
        config(['gp247-config.security' => $security]);
    }

    /**
     * Register the modern (Livewire/TailAdmin) shop-admin shell: the component
     * view namespace and the full-page routes inside the core admin group, via
     * the shared core registrar (AdminShellResourceRegistrar). shop declares only
     * its resources; the mechanism lives once in core (rule ui-tailadmin P3).
     * Components reference Livewire classes by ::class and are routed only when
     * the class exists, so screens light up as they ship (strangler).
     *
     * @return void
     */
    protected function registerAdminShell()
    {
        // No separate loadViewsFrom here: the modern Livewire screens' views live
        // in the same Views/admin tree as the legacy views and resolve under the
        // single `gp247-shop-admin::` namespace already registered above — avoids
        // registering two Blade namespaces for one physical root.
        // After the cutover (PA-1), all shop-admin screens are routed via
        // Routes/Admin/*.php (loaded by core routes.php) under clean `admin_<res>.*`
        // names at `/<res>/...`, and every manager's `baseRoute()` targets those.
        // The shared registrar therefore no longer registers any routes here — doing
        // so only duplicated the same components under an orphaned `/shop-admin/<res>`
        // URL space.
        //
        // What remains essential is the Livewire component namespace: components
        // resolve as `gp247-shop-admin::<name>` (e.g. gp247-shop-admin::product-manager)
        // and that name travels in every `livewire/update` round-trip, so the
        // namespace must stay registered or interactivity breaks. Register it
        // directly — same pattern as registerStorefrontLivewire().
        if (!class_exists(\Livewire\Livewire::class)) {
            return;
        }

        \Livewire\Livewire::addNamespace(
            'gp247-shop-admin',
            classNamespace: 'GP247\\Shop\\Admin\\Livewire',
        );

        $this->registerConfigHubTab();
    }

    /**
     * Contribute the shop configuration screen as a tab on the core Configuration
     * hub (SettingsHub), so every config lives on one screen
     * (US-SADM-shop-config-into-hub). Core exposes the registry seam; shop plugs in
     * here without core referencing shop (ADR admin-shell_config-hub-tab-registry).
     *
     * Guarded by gp247_shop_installed() — the DB-level install truth, not "package
     * present" (gp247.md §0): a half-installed shop must not push a tab that would
     * then fail to render. The tab declares its own authUri so the hub gates it by
     * `admin_shop_config`, unchanged.
     *
     * @return void
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-shop-config-into-hub
     * @aidlc-adr admin-shell_config-hub-tab-registry
     */
    protected function registerConfigHubTab(): void
    {
        if (!class_exists(\GP247\Core\AdminShell\Support\SettingsHubTabRegistry::class)) {
            return;
        }
        if (!function_exists('gp247_shop_installed') || !gp247_shop_installed()) {
            return;
        }

        $prefix = defined('GP247_ADMIN_PREFIX') ? GP247_ADMIN_PREFIX : 'gp247_admin';

        \GP247\Core\AdminShell\Support\SettingsHubTabRegistry::register(
            key: 'shop',
            label: 'admin.menu_titles.shop_config',
            component: 'gp247-shop-admin::shop-config-form',
            authUri: $prefix . '/shop_config',
            order: 10,
        );

        // Address settings: which shop address field each address plugin feeds (shop-address).
        // Same permission as the shop configuration.
        \GP247\Core\AdminShell\Support\SettingsHubTabRegistry::register(
            key: 'address',
            label: 'admin.address_mapping.tab',
            component: 'gp247-shop-admin::address-mapping-form',
            authUri: $prefix . '/shop_config',
            order: 11,
        );

        // Product search index and engine (US-SADM-product-search-settings). Same permission as the shop configuration.
        \GP247\Core\AdminShell\Support\SettingsHubTabRegistry::register(
            key: 'product_search',
            label: 'admin.shop_config.search.tab',
            component: 'gp247-shop-admin::product-search-settings',
            authUri: $prefix . '/shop_config',
            order: 12,
        );
    }

    /**
     * Register the storefront Livewire components (CartManager, etc.).
     *
     * Uses addNamespace so components resolve under 'gp247-shop-front' without
     * requiring Composer autoload at the host — consistent with the admin-shell
     * and plugin scaffold patterns. Guarded by class_exists so sites without
     * Livewire are unaffected (NFR-AVAIL-002, shared-host support).
     *
     * @return void
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-004
     */
    protected function registerStorefrontLivewire(): void
    {
        if (!class_exists(\Livewire\Livewire::class)) {
            return;
        }

        \Livewire\Livewire::addNamespace(
            'gp247-shop-front',
            classNamespace: 'GP247\\Shop\\Front\\Livewire',
        );

        // Livewire's own `livewire/update` endpoint only runs the `web`
        // middleware group (see HandleRequests::ensureListeningForUpdates),
        // never the app's `front` group — so `check.currency` never re-runs
        // there and ShopCurrency::$exchange_rate silently resets to its
        // class default (1) for the whole AJAX request. Every price
        // conversion done inside a Livewire action (ProductFilter::applyPrice,
        // price rendering on re-render) would then use rate=1 instead of the
        // shopper's actual session currency. Mirrors the persistent-middleware
        // fix already applied to admin RBAC (see
        // AdminShellServiceProvider::boot, ADR-001) for the same class of bug.
        \Livewire\Livewire::addPersistentMiddleware([
            CurrencyMiddleware::class,
            // A locked customer, or one whose password changed, is signed out here too.
            \GP247\Shop\Middleware\CustomerLockedLogout::class,
        ]);
    }

    public function bootDefault()
    {
        view()->share('modelProduct', (new \GP247\Shop\Models\ShopProduct));
        view()->share('modelOrder', (new \GP247\Shop\Models\ShopOrder));
        view()->share('modelCategory', (new \GP247\Shop\Models\ShopCategory));
        view()->share('modelBrand', (new \GP247\Shop\Models\ShopBrand));
    }

    /**
     * The application's route middleware.
     *
     * @var array
     */
    protected $routeMiddleware = [
        'check.currency'     => CurrencyMiddleware::class,
        'check.email_verified'     => EmailIsVerifiedMiddleware::class,
        //Customer auth
        'customer.auth' => CustomerAuth::class,
        'customer.locked_logout' => \GP247\Shop\Middleware\CustomerLockedLogout::class,
        // Customer API: refuse tokens of customers locked after issue (US-LW-customer-locked-login-block)
        'api.customer.active' => \GP247\Shop\Api\Middleware\CustomerActive::class,
        // Cart / checkout API: the owner's cart in a session that lives only for the request (api-commerce)
        'api.commerce.session' => \GP247\Shop\Api\Middleware\CheckoutSessionBridge::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array
     */
    protected function middlewareGroups()
    {
        return [
            'customer' => config('gp247-config.shop.middleware'),
        ];
    }

    /**
     * Rate limits of the cart / checkout API, on top of the shared `gp247-api` limit.
     * WHY keyed by credential: a shopper behind a shared IP (office, carrier NAT) must not
     * throttle the others; the credential is hashed so it never lands in the cache store.
     *
     * @return void
     *
     * @aidlc-unit api-commerce
     * @aidlc-story US-api-commerce-cart-items
     */
    protected function registerApiCommerceRateLimiters(): void
    {
        \Illuminate\Support\Facades\RateLimiter::for('gp247-api-cart', function (\Illuminate\Http\Request $request) {
            $perMinute = max(1, (int) config('gp247-config.api.throttle.cart', 60));
            $bearer = (string) $request->bearerToken();
            $cartToken = (string) $request->header(\GP247\Shop\Api\Middleware\CheckoutSessionBridge::CART_TOKEN_HEADER, '');
            $who = $bearer !== '' ? 'b:' . hash('sha256', $bearer)
                : ($cartToken !== '' ? 'c:' . hash('sha256', $cartToken) : 'ip:' . $request->ip());

            return \Illuminate\Cache\RateLimiting\Limit::perMinute($perMinute)->by('cart|' . $who);
        });
        // WHY per customer or IP: placing an order creates money and stock movements; a cart
        // token is free to obtain, so it is not a limit key here.
        \Illuminate\Support\Facades\RateLimiter::for('gp247-api-checkout-place', function (\Illuminate\Http\Request $request) {
            $perMinute = max(1, (int) config('gp247-config.api.throttle.checkout_place', 10));
            $bearer = (string) $request->bearerToken();

            return \Illuminate\Cache\RateLimiting\Limit::perMinute($perMinute)
                ->by('place|' . ($bearer !== '' ? 'b:' . hash('sha256', $bearer) : 'ip:' . $request->ip()));
        });
    }

    /**
     * Put the customer account group on the core Password policy screen, so every customer
     * password path follows the policy set there. Guarded by gp247_shop_installed() — the
     * DB-level install truth (gp247.md §0) — and by the core seam being present.
     *
     * @return void
     *
     * @aidlc-unit storefront
     * @aidlc-story US-admin-shell-password-policy-audiences
     * @aidlc-adr admin-shell_password-policy-registry
     */
    protected function registerCustomerPasswordPolicy(): void
    {
        if (!class_exists(\GP247\Core\Support\Password\PasswordPolicyRegistry::class)) {
            return;
        }
        if (!function_exists('gp247_shop_installed') || !gp247_shop_installed()) {
            return;
        }
        \GP247\Core\Support\Password\PasswordPolicyRegistry::register(\GP247\Shop\Support\CustomerPasswordPolicy::audience());
    }

    /**
     * Declare the shop tables in the backup data groups of the core; the shop's session and
     * password-reset tables are never backed up. Skipped on a core without the backup
     * registry (NFR-MAINT-001).
     *
     * @return void
     *
     * @aidlc-unit backup-engine
     * @aidlc-story US-backup-engine-data-groups
     * @aidlc-adr backup-engine_data-group-registry
     */
    protected function registerBackupDataGroups(): void
    {
        if (!class_exists(\GP247\Core\Backup\Application\DataGroupRegistry::class)) {
            return;
        }
        $registry = \GP247\Core\Backup\Application\DataGroupRegistry::class;
        // WHY positional arguments: a core without the description parameter ignores the extra one.
        $help = \GP247\Shop\Support\BackupGroupHelp::class;
        $registry::declare('catalog', [
            'shop_product', 'shop_product_attribute', 'shop_product_build', 'shop_product_category',
            'shop_product_description', 'shop_product_download', 'shop_product_group', 'shop_product_image',
            'shop_product_promotion', 'shop_product_tag', 'shop_product_tag_pivot', 'shop_category',
            'shop_category_description', 'shop_brand', 'shop_supplier', 'shop_attribute_group',
        ], [], $help::key('catalog'));
        $registry::declare('orders', [
            'shop_order', 'shop_order_detail', 'shop_order_history', 'shop_order_total', 'shop_order_transaction',
            'shop_shipment', 'shop_shipment_event', 'payment_request', 'payment_movement',
        ], [], $help::key('orders'));
        $registry::declare('customers', ['shop_customer', 'shop_customer_address', 'shop_shoppingcart'], [], $help::key('customers'));
        $registry::declare('config', [
            'shop_currency', 'shop_tax', 'shop_order_status', 'shop_payment_status', 'shop_shipping_status',
        ], ['shop_sessions', 'shop_password_resets'], $help::key('config'));

        // Rows that come back with a deleted order / product / customer / category when it is
        // restored from a backup (cores before the restore feature have no relate()).
        if (!method_exists($registry, 'relate')) {
            return;
        }
        $registry::relate('shop_order', [
            'shop_order_detail' => 'order_id', 'shop_order_history' => 'order_id', 'shop_order_total' => 'order_id',
            'shop_order_transaction' => 'order_id', 'shop_shipment' => 'order_id',
        ]);
        $registry::relate('shop_product', [
            'shop_product_description' => 'product_id', 'shop_product_image' => 'product_id', 'shop_product_category' => 'product_id',
            'shop_product_promotion' => 'product_id', 'shop_product_attribute' => 'product_id', 'shop_product_download' => 'product_id',
            'shop_product_tag_pivot' => 'product_id', 'shop_product_build' => 'build_id', 'shop_product_group' => 'group_id',
        ]);
        $registry::relate('shop_customer', ['shop_customer_address' => 'customer_id']);
        $registry::relate('shop_category', ['shop_category_description' => 'category_id']);
    }

    /**
     * Register the "ordering through the API" switch with the core API switches: off unless the
     * site owner opens it, inside the v2 front group, refusing with its own code.
     *
     * @return void
     *
     * @aidlc-unit api-commerce
     * @aidlc-story US-api-commerce-checkout-switch
     * @aidlc-adr api-commerce_switch-registry
     */
    protected function registerApiCommerceSwitch(): void
    {
        // WHY a whole-array write: dot-notation would split a key containing dots.
        $switches = (array) config('gp247-config.api.switches', []);
        $switches['api_v2_front_checkout'] = [
            'label'   => 'admin.api_connection.switch_checkout',
            'parent'  => 'api_v2_front',
            'prefix'  => trim(GP247_API_V2_FRONT_PREFIX, '/') . '/checkout/place',
            'default' => false,
            'status'  => 403,
            'code'    => 'api_checkout_disabled',
            'message' => 'Ordering through the API is not open on this site',
        ];
        config(['gp247-config.api.switches' => $switches]);
    }

    /**
     * Register the route middleware.
     *
     * @return void
     */
    protected function registerRouteMiddleware()
    {
        // register route middleware.
        foreach ($this->routeMiddleware as $key => $middleware) {
            app('router')->aliasMiddleware($key, $middleware);
        }

        // register middleware group.
        foreach ($this->middlewareGroups() as $key => $middleware) {
            app('router')->middlewareGroup($key, array_values($middleware));
        }
    }

    /**
     * Validattion extend
     *
     * @return  [type]  [return description]
     */
    protected function validationExtend()
    {
        // Parameters: <product id to ignore>[,<store>]. Without a store the admin session's
        // store is used (legacy); the shared write service names the store explicitly so a
        // CLI / background write checks uniqueness in the right store (US-SADM-catalog-write-service).
        Validator::extend('product_sku_unique', function ($attribute, $value, $parameters, $validator) {
            $productId = $parameters[0] ?? '';
            $storeId = ($parameters[1] ?? '') !== '' ? $parameters[1] : session('adminStoreId');
            return (new AdminProduct)
                ->checkProductValidationAdmin('sku', $value, $productId, $storeId);
        });

        Validator::extend('product_alias_unique', function ($attribute, $value, $parameters, $validator) {
            $productId = $parameters[0] ?? '';
            $storeId = ($parameters[1] ?? '') !== '' ? $parameters[1] : session('adminStoreId');
            return (new AdminProduct)
                ->checkProductValidationAdmin('alias', $value, $productId, $storeId);
        });
    }

    /**
     * Register the package's publishable resources.
     *
     * @return void
     */
    protected function registerPublishing()
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/Views/admin' => resource_path('views/vendor/gp247-shop-admin')], 'gp247:shop-view-admin');
            // WHY: 'Default' was removed entirely (modification 20260705T124936,
            // ADR-014 Amend #1) — GP247Front is now the sole/default template.
            // OPT-IN since modification 20260913T200309: gp247:shop-install no
            // longer runs this. These views are served from the package; a site
            // publishes them (or single files via gp247:template-publish) only to
            // override, and then stops receiving updates for what it published.
            $this->publishes([__DIR__.'/Views/templates/GP247Front' => app_path('GP247/Templates/GP247Front')], 'gp247:shop-view-front');
        }
    }

    //Event register
    protected function eventRegister()
    {
        //
    }
}
