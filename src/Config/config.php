<?php
return [        
    // Config for front
    'shop' => [
        // Callable fn(string $type): bool asked before an e-commerce event payload is built
        // (CommerceEventOccurred). gp247/front sets it to "is any tracking service set for
        // this store"; null = ask nobody (US-LW-commerce-tracking-events).
        'commerce_event_gate' => null,
        'middleware' => [
            1 => 'customer.auth',
        ],
        // Route for front
        'route' => [
            'GP247_PREFIX_MEMBER' => env('GP247_PREFIX_MEMBER', 'customer'), 
            'GP247_PREFIX_BRAND' => env('GP247_PREFIX_BRAND', 'brand'), 
            'GP247_PREFIX_CATEGORY' => env('GP247_PREFIX_CATEGORY', 'category'),
            'GP247_PREFIX_PRODUCT' => env('GP247_PREFIX_PRODUCT', 'product'),
            'GP247_PREFIX_CART_WISHLIST' => env('GP247_PREFIX_CART_WISHLIST', 'wishlist'),
            'GP247_PREFIX_CART_COMPARE' => env('GP247_PREFIX_CART_COMPARE', 'compare'),
            'GP247_PREFIX_CART_DEFAULT' => env('GP247_PREFIX_CART_DEFAULT', 'cart'),
            'GP247_PREFIX_CART_CHECKOUT' => env('GP247_PREFIX_CART_CHECKOUT', 'checkout'),
            'GP247_PREFIX_CART_CHECKOUT_CONFIRM' => env('GP247_PREFIX_CART_CHECKOUT_CONFIRM', 'checkout-confirm'),
            'GP247_PREFIX_ORDER_SUCCESS' => env('GP247_PREFIX_ORDER_SUCCESS', 'order-success'),
            'GP247_PREFIX_ORDER_DETAIL' => env('GP247_PREFIX_ORDER_DETAIL', 'order-detail'),
            'GP247_PREFIX_ORDER_LIST' => env('GP247_PREFIX_ORDER_LIST', 'order-list'),
            'GP247_PREFIX_ORDER_TRACKING' => env('GP247_PREFIX_ORDER_TRACKING', 'order-tracking'),
            'GP247_PREFIX_ORDER_TRACKING_DETAIL' => env('GP247_PREFIX_ORDER_TRACKING_DETAIL', 'order-tracking-detail'),
            'GP247_PREFIX_ORDER_TRACKING_LIST' => env('GP247_PREFIX_ORDER_TRACKING_LIST', 'order-tracking-list'),
            'GP247_PREFIX_ORDER_TRACKING_STATUS' => env('GP247_PREFIX_ORDER_TRACKING_STATUS', 'order-tracking-status'),
            'GP247_PREFIX_MEMBER_ORDER_LIST' => env('GP247_PREFIX_MEMBER_ORDER_LIST', 'order-list'),
            'GP247_PREFIX_MEMBER_ORDER_DETAIL' => env('GP247_PREFIX_MEMBER_ORDER_DETAIL', 'order-detail'),
            'GP247_PREFIX_MEMBER_ADDRESS_LIST' => env('GP247_PREFIX_MEMBER_ADDRESS_LIST', 'address-list'),
            'GP247_PREFIX_MEMBER_UPDATE_ADDRESS' => env('GP247_PREFIX_MEMBER_UPDATE_ADDRESS', 'update-address'),
            'GP247_PREFIX_MEMBER_DELETE_ADDRESS' => env('GP247_PREFIX_MEMBER_DELETE_ADDRESS', 'delete-address'),
            'GP247_PREFIX_MEMBER_CHANGE_PWD' => env('GP247_PREFIX_MEMBER_CHANGE_PWD', 'change-password'),
            'GP247_PREFIX_MEMBER_CHANGE_INFO' => env('GP247_PREFIX_MEMBER_CHANGE_INFO', 'change-infomation'),
        ],

        // Session keys a plugin fills with something about the signed-in customer: forgotten when they
        // sign out while somebody else (the admin area) stays signed in on the same browser.
        'customer_session_keys' => [],

        // Addresses one customer may keep (API and checkout). A customer above it can still edit and delete.
        'customer_address_max' => 50,

        // Product search drivers (ADR compat-foundation_product-search-driver-contract). A plugin adds an external
        // engine in its service provider:
        //   config(['gp247-config.shop.search_drivers' => array_merge(config('gp247-config.shop.search_drivers', []),
        //       [['key' => 'meili', 'label' => 'Meilisearch', 'class' => MeiliDriver::class]])]);
        // The class implements GP247\Shop\Search\ProductSearchDriver; the root admin picks it on Configuration › Search.
        'search_drivers' => [
            ['key' => 'database', 'label' => 'admin.shop_config.search.driver_database', 'class' => \GP247\Shop\Search\DatabaseDriver::class],
        ],
        // Most relevant products a storefront keyword search considers when the shopper picked no sort and no filter,
        // on a single-store site: ranking a common word over the whole catalog is what costs (ADR product-search-db-index #8).
        'search_relevance_window' => 1000,
        // Admin product list: when every word of the keyword has more index entries than this, the list shows its page
        // first and counts the total afterwards (an exact count of a very broad match is slow on a large catalog).
        // 0 always counts at once.
        'search_admin_exact_count_limit' => 50000,
        // Seconds an external search driver may take; slower answers are ignored and the database index answers.
        'search_driver_timeout' => 2.0,

        // Shipping provider registry (mod 20261017T185906, ADR shop-shipping_provider-capability-contract).
        // A shipping plugin adds itself in its Provider.php:
        //   config(['gp247-config.shop.shipping_providers.<PluginKey>' => ['driver' => Class, 'capabilities' => [...]]]);
        'shipping_providers' => [],
        // Address provider registry (ADR shop-address_provider-capability-contract).
        // A country address plugin adds itself in its Provider.php:
        //   config(['gp247-config.shop.address_providers.<PluginKey>' => [
        //       'driver' => Class, 'countries' => ['VN'], 'capabilities' => ['options', 'postcode']]]);
        'address_providers' => [],
        'address' => [
            // Seconds a provider should allow for a remote call before giving up.
            'timeout' => env('GP247_ADDRESS_TIMEOUT', 3),
            // Seconds a list of choices (provinces, wards…) stays cached.
            'cache_ttl' => env('GP247_ADDRESS_CACHE_TTL', 86400),
            // First URL segment of the read-only address endpoints ({prefix}/schema|options|lookup).
            'route_prefix' => env('GP247_ADDRESS_ROUTE_PREFIX', 'address'),
            // Requests per minute and per IP of the read-only address endpoints.
            'throttle_options' => env('GP247_ADDRESS_THROTTLE_OPTIONS', '60,1'),
            'throttle_lookup' => env('GP247_ADDRESS_THROTTLE_LOOKUP', '20,1'),
        ],
        // Payment plugins whose orders are paid in cash on delivery (COD amount of a shipment).
        'cod_payment_methods' => ['CashPayment'],
        'shipping' => [
            // Carrier webhook: {prefix}/shipping/webhook/{pluginKey} (outside the storefront group).
            'webhook_prefix' => env('GP247_SHIPPING_WEBHOOK_PREFIX', 'shipping/webhook'),
            'webhook_throttle' => env('GP247_SHIPPING_WEBHOOK_THROTTLE', '120,1'),
        ],
        'personal_data' => [
            // Order statuses (shop_order_status ids) after which nothing more happens to an order:
            // a customer can be erased only when every order of theirs is in one of these.
            // Default: Canceled 4, Done 5, Failed 6, Refunded 7. Add the id of a status you
            // created when it also means "finished".
            'closed_order_statuses' => [4, 5, 6, 7],
        ],

        // Product delivery-type valid values (formerly 'product_tag'). Renamed to
        // 'product_type' alongside the shop_product.tag -> product_type column rename
        // (compat-foundation_product-type-rename). Distinct from the new keyword-tag feature.
        'product_type' => env('GP247_PRODUCT_TYPE', env('GP247_PRODUCT_TAG', 'digital,physical,download')),

        //Product weight unit
        'product_weight_unit' => env('GP247_PRODUCT_WEIGHT_UNIT', 'g,kg,lb,oz'),

        //Product length unit
        'product_length_unit' => env('GP247_PRODUCT_LENGTH_UNIT', 'mm,cm,m,in,ft'),

        //Cart expire
        'cart_expire' => [
            'cart' => env('GP247_CART_EXPIRE_CART', 7), //days
            'wishlist' => env('GP247_CART_EXPIRE_WISHLIST', 30), //days
            'compare' => env('GP247_CART_EXPIRE_COMPARE', 30), //days
            'lastview' => env('GP247_CART_EXPIRE_PRODUCT_LASTVIEW', 30), //days
        ],
    ],

    // Payment requests: addresses the pay page may send a payer back to after paying or
    // cancelling at the gateway (an app's deep link or web page, kept on the request when it
    // was started from an app). Comma separated, matched on scheme + host (+ port) and path
    // prefix; empty (default) = the payer stays on the site's own pages.
    'payment' => [
        'return_urls' => env('GP247_PAYMENT_RETURN_URLS', ''),
        // Orders placed through the API and still unpaid at the gateway after this many minutes
        // are cancelled (stock back) when the next API order is placed — no cron. 0 = never.
        'api_unpaid_order_minutes' => env('GP247_API_UNPAID_ORDER_MINUTES', 1440),
    ],
];
