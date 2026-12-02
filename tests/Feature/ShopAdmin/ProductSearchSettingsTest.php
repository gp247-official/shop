<?php

namespace GP247\Shop\Tests\Feature\ShopAdmin;

use GP247\Core\AdminShell\Support\AdminAlertRegistry;
use GP247\Core\AdminShell\Support\SettingsHubTabRegistry;
use GP247\Core\Models\AdminStore;
use GP247\Core\Testing\InteractsWithAdminUser;
use GP247\Shop\Admin\Livewire\ProductSearchSettings;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Search\IndexState;
use GP247\Shop\Search\ProductSearchHealthCheck;
use GP247\Shop\Tests\Feature\Compat\Support\FakeRebuildAwareSearchDriver;
use GP247\Shop\Tests\Feature\Compat\Support\FakeSearchDriver;
use GP247\Shop\Tests\Feature\Compat\Support\ProductSearchFixtures;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * The "Search" tab of the Configuration hub shows the product search index, rebuilds it slice by slice in the
 * browser and lets the root admin pick a search engine a plugin registered.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-product-search-settings
 */
class ProductSearchSettingsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAdminUser;
    use ProductSearchFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->asUser(slugs: ['admin_shop_config']);
        session(['adminStoreId' => defined('GP247_STORE_ID_ROOT') ? GP247_STORE_ID_ROOT : 1]);
    }

    public function test_the_tab_is_registered_on_the_configuration_hub_with_the_shop_config_permission(): void
    {
        $tab = collect(SettingsHubTabRegistry::all())->firstWhere('key', 'product_search');

        $this->assertNotNull($tab);
        $this->assertSame('gp247-shop-admin::product-search-settings', $tab['component']);
        $this->assertStringEndsWith('/shop_config', $tab['authUri']);
    }

    public function test_the_tab_shows_an_index_not_built_yet(): void
    {
        $this->searchIndexEmpty();

        Livewire::test(ProductSearchSettings::class)
            ->assertSeeHtml('data-testid="shop-config-search-state"')
            ->assertSeeHtml('data-testid="shop-config-search-rebuild"')
            ->assertSee(gp247_language_render('admin.shop_config.search.state_empty'))
            ->assertDontSeeHtml('data-testid="shop-config-search-driver"');
    }

    public function test_the_tab_opens_when_the_index_state_cannot_be_stored(): void
    {
        IndexState::forget();
        $this->refuseConfigWrites();

        Livewire::test(ProductSearchSettings::class)
            ->assertSeeHtml('data-testid="shop-config-search-state"')
            ->assertSeeHtml('data-testid="shop-config-search-rebuild"');
    }

    public function test_rebuilding_runs_slice_by_slice_until_ready(): void
    {
        $this->searchIndexEmpty();

        $component = Livewire::test(ProductSearchSettings::class)->call('rebuild');
        $this->assertSame(IndexState::BUILDING, IndexState::state());
        for ($i = 0; $i < 50 && IndexState::state() === IndexState::BUILDING; $i++) {
            $component->call('tickSearchIndex');
        }

        $this->assertSame(IndexState::READY, IndexState::state());
        $this->assertSame(ShopProduct::count(), DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'shop_search_doc')->count());
        $component->assertSee(gp247_language_render('admin.shop_config.search.state_ready'));
    }

    public function test_a_closed_tab_resumes_the_build_where_it_stopped(): void
    {
        $this->atLeastProducts(6);
        $this->searchIndexEmpty();
        Livewire::test(ProductSearchSettings::class)->call('rebuild');
        // WHY a small slice: the tab indexes SLICE (500) products per poll — a catalog smaller than that would be finished
        // by the first poll and leave nothing to resume.
        $indexer = app(\GP247\Shop\Search\SearchIndexer::class);
        $indexer->start();
        $this->assertFalse($indexer->rebuildSlice(5)['finished']);
        $indexer->release();
        $cursor = IndexState::cursor();

        Livewire::test(ProductSearchSettings::class)->assertSet('building', true)->call('tickSearchIndex');

        $this->assertTrue(IndexState::state() === IndexState::READY || strcmp(IndexState::cursor(), $cursor) > 0);
    }

    public function test_the_alert_appears_while_the_index_is_not_built_and_points_to_the_tab(): void
    {
        $this->assertContains(ProductSearchHealthCheck::class, AdminAlertRegistry::all());

        $this->searchIndexEmpty();
        $alert = (new ProductSearchHealthCheck())->evaluate();
        $this->assertSame('warning', $alert->level);
        $this->assertNotSame('', $alert->fixUrl);

        IndexState::set(IndexState::READY);
        $this->assertSame('ok', (new ProductSearchHealthCheck())->evaluate()->level);
    }

    public function test_the_driver_picker_appears_only_when_a_plugin_registered_an_engine(): void
    {
        config(['gp247-config.shop.search_drivers' => array_merge(
            (array) config('gp247-config.shop.search_drivers', []),
            [['key' => 'fake', 'label' => 'Fake engine', 'class' => FakeSearchDriver::class]],
        )]);

        Livewire::test(ProductSearchSettings::class)
            ->assertSeeHtml('data-testid="shop-config-search-driver"')
            ->assertSee('Fake engine')
            ->set('driver', 'fake')
            ->call('saveDriver');

        $this->assertSame('fake', IndexState::driverKey());
    }

    public function test_an_unknown_driver_cannot_be_saved_and_a_missing_one_is_reported(): void
    {
        IndexState::setDriver('removed-plugin');
        config(['gp247-config.shop.search_drivers' => array_merge(
            (array) config('gp247-config.shop.search_drivers', []),
            [['key' => 'fake', 'label' => 'Fake engine', 'class' => FakeSearchDriver::class]],
        )]);

        Livewire::test(ProductSearchSettings::class)
            ->assertSee(gp247_language_render('admin.shop_config.search.driver_missing', ['driver' => 'removed-plugin']))
            ->set('driver', 'not-registered')
            ->call('saveDriver');

        $this->assertSame('removed-plugin', IndexState::driverKey());
    }

    public function test_a_store_admin_does_not_get_the_controls(): void
    {
        $suffix = uniqid();
        $store = AdminStore::create([
            'language' => 'en', 'currency' => 'USD', 'template' => 'GP247Front',
            'code' => 'ps' . substr($suffix, -10), 'domain' => 'ps-' . $suffix . '.local', 'status' => 1,
        ]);
        session(['adminStoreId' => $store->id]);
        $this->searchIndexEmpty();

        Livewire::test(ProductSearchSettings::class)
            ->assertDontSeeHtml('data-testid="shop-config-search-rebuild"')
            ->assertDontSee(gp247_language_render('admin.shop_config.search.built_at'))
            ->call('rebuild');

        $this->assertSame(IndexState::EMPTY, IndexState::state());
    }

    public function test_rebuilding_a_ready_index_keeps_the_shop_on_the_index(): void
    {
        $this->searchIndexReady();

        $component = Livewire::test(ProductSearchSettings::class)->call('rebuild');
        $this->assertSame(IndexState::READY, IndexState::state());
        $component->assertSet('building', true)
            ->assertSee(gp247_language_render('admin.shop_config.search.state_rebuilding', ['percent' => 0]));
        for ($i = 0; $i < 50 && IndexState::rebuilding(); $i++) {
            $component->call('tickSearchIndex');
        }

        $this->assertFalse(IndexState::rebuilding());
        $this->assertSame(IndexState::READY, IndexState::state());
        $component->assertSet('building', false);
    }

    /**
     * Register the fake engine next to the database driver.
     *
     * @return void
     */
    private function registerFakeEngine(): void
    {
        FakeSearchDriver::reset();
        Cache::forget('gp247_product_search_driver_down:fake');
        config(['gp247-config.shop.search_drivers' => array_merge(
            (array) config('gp247-config.shop.search_drivers', []),
            [['key' => 'fake', 'label' => 'Fake engine', 'class' => FakeSearchDriver::class]],
        )]);
    }

    public function test_rebuilding_from_the_search_tab_also_sends_every_product_to_the_chosen_external_driver(): void
    {
        $this->registerFakeEngine();
        $this->searchIndexReady();
        IndexState::setDriver('fake');

        $component = Livewire::test(ProductSearchSettings::class)->call('rebuild');
        for ($i = 0; $i < 50 && IndexState::rebuilding(); $i++) {
            $component->call('tickSearchIndex');
        }

        $sent = array_unique(array_map(fn ($d) => $d->id, FakeSearchDriver::$synced));
        $this->assertCount(ShopProduct::count(), $sent);
        $this->assertSame('fake', IndexState::driverSynced());
        $this->assertSame('', IndexState::driftAt());
    }

    public function test_the_search_tab_says_whether_the_external_driver_is_synced(): void
    {
        $this->registerFakeEngine();
        $this->searchIndexReady();
        IndexState::setDriver('fake');

        Livewire::test(ProductSearchSettings::class)
            ->assertSeeHtml('data-testid="shop-config-search-driver-sync"')
            ->assertSee(gp247_language_render('admin.shop_config.search.driver_sync_pending'));
        $this->assertSame('warning', (new ProductSearchHealthCheck())->evaluate()->level);

        IndexState::setDriverSynced('fake');
        Livewire::test(ProductSearchSettings::class)
            ->assertSee(gp247_language_render('admin.shop_config.search.driver_sync_ok'));
        $this->assertSame('ok', (new ProductSearchHealthCheck())->evaluate()->level);

        IndexState::markDrift();
        Livewire::test(ProductSearchSettings::class)
            ->assertSee(gp247_language_render('admin.shop_config.search.driver_sync_drift', ['at' => IndexState::driftAt()]));
        $this->assertSame('warning', (new ProductSearchHealthCheck())->evaluate()->level);
    }

    public function test_the_sync_line_is_hidden_while_the_database_driver_is_used(): void
    {
        $this->registerFakeEngine();
        $this->searchIndexReady();

        Livewire::test(ProductSearchSettings::class)->assertDontSeeHtml('data-testid="shop-config-search-driver-sync"');
    }

    public function test_the_engine_cannot_be_changed_while_the_index_is_being_rebuilt(): void
    {
        $this->registerFakeEngine();
        $this->searchIndexReady();

        Livewire::test(ProductSearchSettings::class)
            ->call('rebuild')
            ->set('driver', 'fake')
            ->call('saveDriver')
            ->assertSet('driver', 'database');

        $this->assertSame('database', IndexState::driverKey());
    }

    public function test_a_rebuild_resumed_in_a_new_tab_tells_the_engine_it_started_only_once(): void
    {
        FakeRebuildAwareSearchDriver::reset();
        config(['gp247-config.shop.search_drivers' => array_merge(
            (array) config('gp247-config.shop.search_drivers', []),
            [['key' => 'fake-aware', 'label' => 'Fake rebuild-aware engine', 'class' => FakeRebuildAwareSearchDriver::class]],
        )]);
        $this->atLeastProducts(6);
        $this->searchIndexReady();
        IndexState::setDriver('fake-aware');
        // A first tab started the rebuild and indexed a few products, then was closed.
        $indexer = app(\GP247\Shop\Search\SearchIndexer::class);
        $indexer->start();
        app(\GP247\Shop\Search\ProductSearch::class)->startExternalRebuild();
        $this->assertFalse($indexer->rebuildSlice(5)['finished']);
        $indexer->release();

        $tab = Livewire::test(ProductSearchSettings::class)->assertSet('building', true);
        for ($i = 0; $i < 50 && IndexState::rebuilding(); $i++) {
            $tab->call('tickSearchIndex');
        }

        $this->assertSame(1, count(array_keys(FakeRebuildAwareSearchDriver::$events, 'started')));
        $this->assertSame('finished', end(FakeRebuildAwareSearchDriver::$events));
        $this->assertSame('fake-aware', IndexState::driverSynced());
    }
}
