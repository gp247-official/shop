<?php

namespace GP247\Shop\Tests\Feature\ShopAdmin;

use GP247\Core\Models\AdminConfig;
use GP247\Shop\Admin\Models\AdminCategory;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;

/**
 * The cached category title list of the admin is read in one step: it is an array on every
 * read, even when the cached key expires between "is it cached?" and "read it".
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-AUI-cache-config-hardening
 * @aidlc-adr admin-shell_cache-config-hardening
 */
class CategoryTitleCacheTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @return void
     */
    public function test_the_cached_category_title_list_is_an_array_on_the_first_and_on_later_reads(): void
    {
        foreach (['cache_status', 'cache_category'] as $key) {
            AdminConfig::setConfigValue('global', $key, GP247_STORE_ID_GLOBAL, '1');
        }
        AdminConfig::forgetMemo();
        session(['adminStoreId' => 'zz-category-title-store']);
        // The key is reported present, then gone when read: the old two-step read returned null.
        Cache::shouldReceive('has')->andReturn(true);
        Cache::shouldReceive('get')->andReturnNull();
        Cache::shouldReceive('put')->andReturnTrue();
        Cache::shouldReceive('remember')->andReturnUsing(fn ($key, $ttl, $build) => $build());

        $this->assertIsArray(AdminCategory::getListTitleAdmin());
        $this->assertIsArray(AdminCategory::getListTitleAdmin());
    }
}
