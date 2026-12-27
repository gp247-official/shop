<?php

namespace GP247\Shop\Search;

use GP247\Core\AdminShell\Domain\AdminAlertCheck;
use GP247\Core\AdminShell\Infrastructure\AdminAlert;
use Illuminate\Support\Facades\Route;

/**
 * "System alerts" row (and `gp247:doctor` line) while the product search index is not built — searches still work
 * with the slower LIKE — or while the chosen external search engine has not received a full sync yet / has drifted
 * (searches use the database index, or an engine missing some changes). The row points to Configuration › Search
 * where the owner rebuilds it.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-product-search-settings
 * @aidlc-adr compat-foundation_product-search-db-index, compat-foundation_product-search-driver-contract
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

        $search = new ProductSearch();
        $driver = $search->chosenDriverKey();
        if ($driver !== 'database' && (IndexState::driverSynced() !== $driver || IndexState::driftAt() !== '')) {
            $pending = IndexState::driverSynced() !== $driver;
            $label = (string) (ProductSearch::drivers()[$driver]['label'] ?? $driver);

            return AdminAlert::warning(
                self::KEY,
                (string) ($pending
                    ? gp247_language_render('admin.shop_config.search.alert_driver_pending', ['driver' => gp247_language_render($label)])
                    : gp247_language_render('admin.shop_config.search.alert_driver_drift', ['driver' => gp247_language_render($label), 'at' => IndexState::driftAt()])),
                'search driver ' . $driver . ($pending ? ' not synced yet' : ' out of sync since ' . IndexState::driftAt())
                    . ' - rebuild on Configuration > Search or run php artisan gp247:shop-search-index',
                $url,
                (string) gp247_language_render('admin.shop_config.search.tab'),
            );
        }

        $failed = app(SearchIndexer::class)->failedCount();
        if ($failed > 0) {
            return AdminAlert::warning(
                self::KEY,
                (string) gp247_language_render('admin.shop_config.search.alert_failed', ['count' => $failed]),
                $failed . ' product(s) could not be indexed, search shows their old data - see storage/logs',
                $url,
                (string) gp247_language_render('admin.shop_config.search.tab'),
            );
        }

        return AdminAlert::ok(self::KEY, (string) gp247_language_render('admin.shop_config.search.alert_ok'), 'product search index ready');
    }
}
