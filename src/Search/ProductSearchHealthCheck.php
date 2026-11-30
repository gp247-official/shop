<?php

namespace GP247\Shop\Search;

use GP247\Core\AdminShell\Domain\AdminAlertCheck;
use GP247\Core\AdminShell\Infrastructure\AdminAlert;
use Illuminate\Support\Facades\Route;

/**
 * "System alerts" row (and `gp247:doctor` line) while the product search index is not built: searches still work
 * with the slower LIKE, and the row points to Configuration › Search where the owner rebuilds it.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-product-search-settings
 * @aidlc-adr compat-foundation_product-search-db-index
 */
class ProductSearchHealthCheck implements AdminAlertCheck
{
    public const KEY = 'product_search_index';

    /** @return string */
    public function key(): string
    {
        return self::KEY;
    }

    /** @return int */
    public function ttl(): int
    {
        return 300;
    }

    /**
     * @return AdminAlert
     */
    public function evaluate(): AdminAlert
    {
        $url = Route::has('admin_config.index') ? (string) gp247_route_admin('admin_config.index') : '';
        $label = (string) gp247_language_render('admin.shop_config.search.tab');
        if (!IndexState::available()) {
            return AdminAlert::warning(self::KEY, (string) gp247_language_render('admin.shop_config.search.alert_tables'), 'product search tables missing - run php artisan gp247:update');
        }
        $state = IndexState::state();
        if ($state !== IndexState::READY) {
            return AdminAlert::warning(
                self::KEY,
                (string) gp247_language_render($state === IndexState::BUILDING ? 'admin.shop_config.search.alert_building' : 'admin.shop_config.search.alert_empty'),
                'product search index ' . $state . ' - rebuild on Configuration > Search or run php artisan gp247:shop-search-index',
                $url,
                $label,
            );
        }

        return AdminAlert::ok(self::KEY, (string) gp247_language_render('admin.shop_config.search.alert_ok'), 'product search index ready');
    }
}
