<?php

namespace GP247\Shop\Search;

use GP247\Core\Models\AdminConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * State of the product search index and the chosen search driver, kept as GLOBAL rows of the shop configuration.
 *
 * Rows are read in one query per request (not through the shared config memo) and re-read after every write here,
 * because a rebuild changes them while the request runs. A site that never wrote the state gets it inferred once — tables missing ⇒ no
 * index; fewer index documents than products ⇒ `empty`; otherwise `ready` — and the inferred value is stored, never
 * written by a migration (ADR compat-foundation_public-release-migration-policy). Where it cannot be stored (the
 * request may not write), it is still answered and inferred again by a later request.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-product-search-index-schema, US-SADM-product-search-settings
 * @aidlc-adr compat-foundation_product-search-db-index
 */
final class IndexState
{
    public const EMPTY = 'empty';
    public const BUILDING = 'building';
    public const READY = 'ready';

    private const GROUP = 'shop_search';
    private const KEY_STATE = 'product_search_index_state';
    private const KEY_CURSOR = 'product_search_index_cursor';
    private const KEY_BUILT_AT = 'product_search_index_built_at';
    private const KEY_DRIVER = 'product_search_driver';
    private const KEY_REBUILDING = 'product_search_index_rebuilding';
    private const KEY_DRIVER_SYNCED = 'product_search_driver_synced';
    private const KEY_DRIVER_DRIFT = 'product_search_driver_drift_at';

    /** Container key of this request's copy of the rows. */
    private const MEMO = 'gp247.product_search.state_rows';

    /** @var bool|null Whether the three index tables exist. */
    private static ?bool $tables = null;

    /** @var float When $tables was checked (a long-running worker checks a missing table again after a minute). */
    private static float $tablesAt = 0.0;

    /** Seconds a request's copy of the rows is trusted (queue workers run many jobs in one app). */
    private const MEMO_SECONDS = 5;

    /**
     * Whether the index tables exist (false until `gp247:update` created them on an upgraded site).
     *
     * @return bool
     */
    public static function available(): bool
    {
        if (self::$tables === false && microtime(true) - self::$tablesAt > 60) {
            self::$tables = null;
        }
        if (self::$tables === null) {
            self::$tablesAt = microtime(true);
            try {
                $schema = Schema::connection(GP247_DB_CONNECTION);
                self::$tables = $schema->hasTable(self::table('shop_search_term'))
                    && $schema->hasTable(self::table('shop_search_doc'))
                    && $schema->hasTable(self::table('shop_search_posting'));
            } catch (\Throwable $e) {
                self::$tables = false;
            }
        }

        return self::$tables;
    }

    /**
     * Forget the cached table check (after the tables were created in this process).
     *
     * @return void
     */
    public static function refresh(): void
    {
        self::$tables = null;
    }

    /**
     * Current state: `empty`, `building` or `ready` (`empty` when the tables are missing).
     *
     * @return string
     */
    public static function state(): string
    {
        if (!self::available()) {
            return self::EMPTY;
        }
        $state = self::read(self::KEY_STATE);
        if (in_array($state, [self::EMPTY, self::BUILDING, self::READY], true)) {
            return $state;
        }
        // A failed read is not "never written": answer not ready (LIKE) and keep whatever is stored.
        if (!empty(app(self::MEMO)['__error'])) {
            return self::EMPTY;
        }
        $state = self::infer();
        try {
            self::write(self::KEY_STATE, $state);
        } catch (\Throwable $e) {
            // WHY: reading the state must work where the request may not write (a read-only database, an area kept
            // view-only) — a refused write here took the whole configuration screen down. Keep the inferred value
            // for this request, so later reads neither count again nor retry; a request that can write stores it.
            app()->instance(self::MEMO, [self::KEY_STATE => $state] + (app()->bound(self::MEMO) ? app(self::MEMO) : []) + ['__at' => microtime(true)]);
        }

        return $state;
    }

    /**
     * @param string $state One of the state constants.
     * @return void
     * @throws \InvalidArgumentException On an unknown state.
     */
    public static function set(string $state): void
    {
        if (!in_array($state, [self::EMPTY, self::BUILDING, self::READY], true)) {
            throw new \InvalidArgumentException('Unknown index state: ' . $state);
        }
        self::write(self::KEY_STATE, $state);
        if ($state === self::READY) {
            self::write(self::KEY_BUILT_AT, date('Y-m-d H:i:s'));
            self::write(self::KEY_CURSOR, '');
        }
    }

    /**
     * Drop the stored state so the next read infers it again.
     *
     * @return void
     */
    public static function forget(): void
    {
        AdminConfig::where('store_id', self::globalStore())->where('key', self::KEY_STATE)->delete();
        app()->forgetInstance(self::MEMO);
    }

    /**
     * Product id of the last indexed row of a rebuild in progress ('' when none).
     *
     * @return string
     */
    public static function cursor(): string
    {
        return self::read(self::KEY_CURSOR);
    }

    /**
     * @param string $productId
     * @return void
     */
    public static function setCursor(string $productId): void
    {
        self::write(self::KEY_CURSOR, $productId);
    }

    /**
     * Whether a ready index is being rebuilt (it stays `ready`; searches keep using it while each product is replaced).
     *
     * @return bool
     */
    public static function rebuilding(): bool
    {
        return self::read(self::KEY_REBUILDING) === '1';
    }

    /**
     * @param bool $on
     * @return void
     */
    public static function setRebuilding(bool $on): void
    {
        self::write(self::KEY_REBUILDING, $on ? '1' : '');
    }

    /**
     * When the last full rebuild finished ('' when never).
     *
     * @return string
     */
    public static function builtAt(): string
    {
        return self::read(self::KEY_BUILT_AT);
    }

    /**
     * Key of the driver the root admin chose (`database` when never chosen). May name a driver no longer registered.
     *
     * @return string
     */
    public static function driverKey(): string
    {
        $key = self::read(self::KEY_DRIVER);

        return $key === '' ? 'database' : $key;
    }

    /**
     * @param string $key Driver key (validated against the registry by the caller).
     * @return void
     */
    public static function setDriver(string $key): void
    {
        // WHY forget the sync marks on a change: the new engine holds nothing yet — it must receive a full sync before it
        // answers searches (US-CMP-product-search-driver-contract).
        if ($key !== self::driverKey()) {
            self::write(self::KEY_DRIVER_SYNCED, '');
            self::write(self::KEY_DRIVER_DRIFT, '');
        }
        self::write(self::KEY_DRIVER, $key);
    }

    /**
     * Key of the external driver that last received a full sync ('' when none). An external driver answers searches only
     * when it is this one.
     *
     * @return string
     */
    public static function driverSynced(): string
    {
        return self::read(self::KEY_DRIVER_SYNCED);
    }

    /**
     * Record that an external driver received every product; clears the drift mark.
     *
     * @param string $key
     * @return void
     */
    public static function setDriverSynced(string $key): void
    {
        self::write(self::KEY_DRIVER_SYNCED, $key);
        self::write(self::KEY_DRIVER_DRIFT, '');
    }

    /**
     * When a sync / remove of the external driver first failed since its last full sync ('' when in sync).
     *
     * @return string
     */
    public static function driftAt(): string
    {
        return self::read(self::KEY_DRIVER_DRIFT);
    }

    /**
     * Forget the drift mark (a full rebuild sends every product again).
     *
     * @return void
     */
    public static function clearDrift(): void
    {
        self::write(self::KEY_DRIVER_DRIFT, '');
    }

    /**
     * Mark the external index out of sync (keeps the first moment). Never throws: it runs where a failure is already
     * being handled.
     *
     * @return void
     */
    public static function markDrift(): void
    {
        try {
            if (self::driftAt() === '') {
                self::write(self::KEY_DRIVER_DRIFT, date('Y-m-d H:i:s'));
            }
        } catch (\Throwable $e) {
            // The configuration table is unreachable; the failure itself is reported by the caller.
        }
    }

    /**
     * Prefixed table name.
     *
     * @param string $name
     * @return string
     */
    public static function table(string $name): string
    {
        return GP247_DB_PREFIX . $name;
    }

    /**
     * @return string
     */
    private static function infer(): string
    {
        $db = DB::connection(GP247_DB_CONNECTION);
        $docs = $db->table(self::table('shop_search_doc'))->count();
        $products = $db->table(self::table('shop_product'))->count();

        return $docs >= $products ? self::READY : self::EMPTY;
    }

    /**
     * @param string $key
     * @return string '' when the row is missing.
     */
    private static function read(string $key): string
    {
        // WHY one query per request: a search reads the state and the driver; a storefront suggestion box has a
        // small query budget. Every write forgets the memo, so a rebuild in the same request reads fresh values.
        if (app()->bound(self::MEMO) && microtime(true) - (app(self::MEMO)['__at'] ?? 0) > self::MEMO_SECONDS) {
            app()->forgetInstance(self::MEMO);
        }
        if (!app()->bound(self::MEMO)) {
            try {
                $rows = AdminConfig::where('store_id', self::globalStore())
                    ->whereIn('key', [self::KEY_STATE, self::KEY_CURSOR, self::KEY_BUILT_AT, self::KEY_DRIVER, self::KEY_REBUILDING, self::KEY_DRIVER_SYNCED, self::KEY_DRIVER_DRIFT])
                    ->pluck('value', 'key')->all();
            } catch (\Throwable $e) {
                $rows = ['__error' => true];
            }
            app()->instance(self::MEMO, $rows + ['__at' => microtime(true)]);
        }

        return trim((string) (app(self::MEMO)[$key] ?? ''));
    }

    /**
     * @param string $key
     * @param string $value
     * @return void
     */
    private static function write(string $key, string $value): void
    {
        AdminConfig::setConfigValue(self::GROUP, $key, self::globalStore(), $value);
        app()->forgetInstance(self::MEMO);
        if (method_exists(AdminConfig::class, 'forgetMemo')) {
            AdminConfig::forgetMemo();
        }
    }

    /**
     * @return string GLOBAL store id as a string (store_id is char(36); an int would loose-match every store).
     */
    private static function globalStore(): string
    {
        return (string) (defined('GP247_STORE_ID_GLOBAL') ? GP247_STORE_ID_GLOBAL : 0);
    }
}
