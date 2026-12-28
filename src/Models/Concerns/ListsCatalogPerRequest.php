<?php

namespace GP247\Shop\Models\Concerns;

use Illuminate\Database\Query\Expression;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;

/**
 * Request-scoped help for the storefront product lists of ShopProduct:
 * - the products of a listed page are remembered so the product cards of the same page reuse them;
 * - the total of a paginated list is counted once per request (the page controller and the
 *   product filter component build the same list on the first render);
 * - the text join reads the small language index instead of the whole text rows.
 *
 * The memories are scoped container bindings: Laravel drops them after each request, queue job
 * and Octane request. They are capped, so a long console command that lists many pages does not
 * keep growing.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-storefront-catalog-listing-scales
 * @aidlc-adr storefront_catalog-listing-query
 */
trait ListsCatalogPerRequest
{
    /** Container key of the products listed in the current scope (store | locale | id => row). */
    private static string $listedKey = 'gp247.shop.listed_products';

    /** Container key of the totals counted in the current scope (query fingerprint => total). */
    private static string $totalsKey = 'gp247.shop.listed_totals';

    /** A list longer than this is not remembered (feeds, exports, unbounded lists). */
    private static int $listedPerList = 100;

    /** At most this many products / totals are remembered per scope. */
    private static int $listedPerScope = 500;

    private static int $totalsPerScope = 50;

    /** @var array<string, string|null> Connection | table => language index name, or null when it cannot be used. */
    private static array $textLanguageIndex = [];

    /**
     * A product listed earlier in this request for the current store and language, if any.
     *
     * @param string $id Product id.
     * @return self|null
     */
    public static function listedInRequest(string $id): ?self
    {
        return self::scopeMemory(self::$listedKey)[self::listedKey($id)] ?? null;
    }

    /**
     * Paginate the list, reusing a total already counted in this request for the same query.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Built list query.
     * @param int $perPage
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator
     */
    protected function paginateCountedOnce($query, int $perPage)
    {
        $base = $query->toBase();
        try {
            // WHY bindings as JSON: a binding that differs (a date taken from now(), another store
            // or language) gives another key, so a total is only reused for the very same query.
            $fingerprint = sha1($base->toSql() . '|' . json_encode($base->getBindings(), JSON_THROW_ON_ERROR));
        } catch (\JsonException $e) {
            return $query->paginate($perPage);
        }
        $totals = self::scopeMemory(self::$totalsKey);
        $total = $totals[$fingerprint] ?? null;
        $page = Paginator::resolveCurrentPage('page');
        if ($page > 1) {
            $total ??= $query->toBase()->getCountForPagination();
        }
        // WHY: the database would read and skip the whole list to find that a page past the end is empty.
        $data = $page > 1 && ($page - 1) * $perPage >= $total
            ? new LengthAwarePaginator($query->getModel()->newCollection(), $total, $perPage, $page, ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page'])
            : $query->paginate($perPage, ['*'], 'page', $page, $total);
        if (isset($totals[$fingerprint]) || count($totals) < self::$totalsPerScope) {
            $totals[$fingerprint] = $data->total();
        }

        return $data;
    }

    /**
     * Remember the products of a bounded list for the product cards of the same request.
     *
     * @param mixed $data A collection, a paginator or a grouped collection.
     * @param bool $bounded Whether the list was paginated or limited.
     * @return void
     */
    protected function rememberListed($data, bool $bounded): void
    {
        $rows = $data instanceof \Illuminate\Contracts\Pagination\Paginator ? $data->items() : $data;
        if (!$bounded || !is_iterable($rows) || (is_countable($rows) && count($rows) > self::$listedPerList)) {
            return;
        }
        $listed = self::scopeMemory(self::$listedKey);
        foreach ($rows as $row) {
            if (count($listed) >= self::$listedPerScope) {
                return;
            }
            if ($row instanceof self && !empty($row->id)) {
                $listed[self::listedKey((string) $row->id)] = $row;
            }
        }
    }

    /**
     * The text table to join, with a hint to read it through its language index.
     *
     * WHY: the text table has no primary key, so InnoDB clusters it by its unique
     * (product_id, lang) index. The optimizer then picks that index for the join and reads whole
     * rows, long descriptions included — a count over a large catalog read gigabytes. On InnoDB
     * with index extensions on (the default), the language index carries (product_id, lang) too and
     * is small. On another engine, driver or setting the plain join is kept.
     *
     * @param string $tableDescription Text table name.
     * @return string|Expression
     */
    protected function textJoinTable(string $tableDescription)
    {
        $connection = $this->getConnection();
        if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $tableDescription;
        }
        $key = $connection->getName() . '|' . $tableDescription;
        if (!array_key_exists($key, self::$textLanguageIndex)) {
            self::$textLanguageIndex[$key] = $this->usableTextLanguageIndex($connection, $tableDescription);
        }
        $index = self::$textLanguageIndex[$key];
        if ($index === null) {
            return $tableDescription;
        }
        $grammar = $connection->getQueryGrammar();

        return new Expression($grammar->wrapTable($tableDescription) . ' FORCE INDEX (' . $grammar->wrap($index) . ')');
    }

    /**
     * The language index name when it exists on an InnoDB table and index extensions are on.
     *
     * @param \Illuminate\Database\Connection $connection
     * @param string $tableDescription
     * @return string|null
     */
    private function usableTextLanguageIndex($connection, string $tableDescription): ?string
    {
        $index = GP247_DB_PREFIX . 'shop_product_description_lang_index';
        try {
            // One look-up for the three conditions: the index exists, the table is InnoDB, and the
            // optimizer extends secondary indexes with the clustered key (MySQL use_index_extensions,
            // MariaDB extended_keys).
            $row = $connection->selectOne(
                'select t.engine as engine, @@optimizer_switch as switches'
                . ' from information_schema.tables t'
                . ' join information_schema.statistics s on s.table_schema = t.table_schema and s.table_name = t.table_name'
                . ' where t.table_schema = database() and t.table_name = ? and s.index_name = ? limit 1',
                [$connection->getTablePrefix() . $tableDescription, $index]
            );
        } catch (\Throwable $e) {
            return null;
        }
        if ($row === null || strcasecmp((string) $row->engine, 'InnoDB') !== 0) {
            return null;
        }
        $switches = (string) $row->switches;
        if (str_contains($switches, 'use_index_extensions=off') || str_contains($switches, 'extended_keys=off')) {
            return null;
        }

        return $index;
    }

    /**
     * The scoped memory stored under a container key.
     *
     * @param string $key
     * @return \ArrayObject
     */
    private static function scopeMemory(string $key): \ArrayObject
    {
        if (!app()->bound($key)) {
            app()->scoped($key, fn () => new \ArrayObject());
        }

        return app($key);
    }

    /**
     * @param string $id
     * @return string
     */
    private static function listedKey(string $id): string
    {
        return (string) config('app.storeId') . '|' . gp247_get_locale() . '|' . $id;
    }
}
