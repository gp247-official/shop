<?php

namespace GP247\Shop\Admin\Livewire;

use GP247\Core\AdminShell\Infrastructure\GP247AdminComponent;
use GP247\Shop\Search\IndexState;
use GP247\Shop\Search\ProductSearch;
use GP247\Shop\Search\SearchIndexer;
use Illuminate\Contracts\View\View;

/**
 * "Search" tab of the Configuration hub: state of the product search index, a rebuild that runs slice by slice in
 * the browser (one slice per poll, so a shared host without CLI can build it and a closed tab resumes from the
 * cursor), and the search driver a plugin registered.
 *
 * Same permission as the shop configuration; only the root admin (root store context) gets the controls — the index
 * and the driver are site-wide.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-product-search-settings
 * @aidlc-adr compat-foundation_product-search-db-index, compat-foundation_product-search-driver-contract
 */
class ProductSearchSettings extends GP247AdminComponent
{
    /** Products per slice (one poll). */
    private const SLICE = 500;

    protected ?string $permission = 'admin_shop_config';

    protected ?string $screenUri = 'gp247_admin/shop_config';

    /** @var bool A rebuild is in progress (the view polls tickSearchIndex()). */
    public bool $building = false;

    /** @var string Driver key selected in the picker. */
    public string $driver = 'database';

    /**
     * @return void
     */
    public function mount(): void
    {
        $prefix = defined('GP247_ADMIN_PREFIX') ? GP247_ADMIN_PREFIX : 'gp247_admin';
        $this->screenUri = $prefix . '/shop_config';
        parent::mount();
        $this->building = $this->inProgress();
        $this->driver = IndexState::driverKey();
    }

    /**
     * Start (or resume) a rebuild; the view then polls tickSearchIndex().
     *
     * @return void
     * @throws \GP247\Core\AdminShell\Domain\AuthorizationException When denied.
     */
    public function rebuild(): void
    {
        $this->authorizeAction('update');
        if (!$this->isRoot() || !IndexState::available()) {
            return;
        }
        $indexer = app(SearchIndexer::class);
        if (!$indexer->start()) {
            $this->notify('error', (string) gp247_language_render('admin.shop_config.search.locked'));

            return;
        }
        $indexer->release();
        $this->building = true;
    }

    /**
     * Index the next slice and send it to the chosen external search driver (the first slice of a fresh rebuild tells
     * the driver it starts, the last one that it finished). Each slice takes the lock and gives it back, so two open
     * tabs never write at once and a closed tab never blocks the next one.
     *
     * @return void
     * @throws \GP247\Core\AdminShell\Domain\AuthorizationException When denied.
     */
    public function tickSearchIndex(): void
    {
        $this->authorizeAction('update');
        if (!$this->isRoot() || !$this->inProgress()) {
            $this->building = false;

            return;
        }
        $indexer = app(SearchIndexer::class);
        if (!$indexer->start()) {
            return;
        }
        $search = app(ProductSearch::class);
        try {
            if (IndexState::cursor() === '') {
                $search->startExternalRebuild();
            }
            $progress = $indexer->rebuildSlice(self::SLICE);
            $search->syncExternalSlice($progress['ids']);
        } finally {
            $indexer->release();
        }
        if ($progress['finished']) {
            $this->building = false;
            $synced = $search->finishExternalRebuild();
            $this->notify($synced === false ? 'warning' : 'success', (string) gp247_language_render($synced === false ? 'admin.shop_config.search.done_driver_failed' : 'admin.shop_config.search.done'));
        }
    }

    /**
     * Save the picked driver (only a registered one).
     *
     * @return void
     * @throws \GP247\Core\AdminShell\Domain\AuthorizationException When denied.
     */
    public function saveDriver(): void
    {
        $this->authorizeAction('update');
        if (!$this->isRoot() || !array_key_exists($this->driver, ProductSearch::drivers())) {
            $this->driver = IndexState::driverKey();

            return;
        }
        if ($this->driver !== IndexState::driverKey() && $this->inProgress()) {
            // WHY refuse: the engine picked now would receive only the products after the cursor of the running rebuild.
            $this->driver = IndexState::driverKey();
            $this->notify('warning', (string) gp247_language_render('admin.shop_config.search.driver_busy'));

            return;
        }
        IndexState::setDriver($this->driver);
        $pending = $this->driver !== 'database' && IndexState::driverSynced() !== $this->driver;
        $this->notify('success', (string) gp247_language_render($pending ? 'admin.shop_config.search.driver_saved_sync' : 'admin.shop_config.search.driver_saved'));
    }

    /**
     * @return View
     */
    public function render(): View
    {
        $status = app(SearchIndexer::class)->status();
        $drivers = ProductSearch::drivers();
        $chosen = IndexState::available() ? IndexState::driverKey() : 'database';

        return view('gp247-shop-admin::livewire.product-search-settings', [
            'status' => $status,
            'percent' => $status['products'] > 0 && ($status['state'] === IndexState::BUILDING || $status['rebuilding'])
                ? (int) floor(app(SearchIndexer::class)->builtCount() * 100 / $status['products']) : 0,
            'drivers' => $drivers,
            'activeDriver' => app(ProductSearch::class)->activeDriverKey(),
            'driverMissing' => $chosen !== 'database' && app(ProductSearch::class)->chosenDriverKey() === 'database' ? $chosen : null,
            'driverSync' => $this->driverSync(),
            'isRoot' => $this->isRoot(),
        ]);
    }

    /**
     * Sync line of the chosen external driver: `pending` (no full sync yet — the database index answers), `drift` (a
     * change failed to reach it since `at`) or `ok`. Null while the `database` driver is chosen.
     *
     * @return array{state: string, at: string}|null
     */
    private function driverSync(): ?array
    {
        $key = app(ProductSearch::class)->chosenDriverKey();
        if ($key === 'database') {
            return null;
        }
        $drift = IndexState::driftAt();

        return [
            'state' => IndexState::driverSynced() !== $key ? 'pending' : ($drift !== '' ? 'drift' : 'ok'),
            'at' => $drift,
        ];
    }

    /**
     * Whether a first build or a rebuild of a ready index is in progress.
     *
     * @return bool
     */
    private function inProgress(): bool
    {
        return IndexState::state() === IndexState::BUILDING || IndexState::rebuilding();
    }

    /**
     * Whether the admin works in the root store context (the index and the driver are site-wide).
     *
     * @return bool
     */
    private function isRoot(): bool
    {
        $root = (string) (defined('GP247_STORE_ID_ROOT') ? GP247_STORE_ID_ROOT : '1');
        $session = (string) session('adminStoreId', $root);

        return $session === '' || $session === $root;
    }
}
