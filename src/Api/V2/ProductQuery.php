<?php

namespace GP247\Shop\Api\V2;

use GP247\Core\Api\V2\ApiQuery;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Search\ProductSearch;
use GP247\Shop\Search\ProductSearchQuery;
use GP247\Shop\Search\ProductSearchResult;
use Illuminate\Database\Eloquent\Builder;

/**
 * Declared filters, sorts and search of product lists in REST API v2 (public and
 * admin share them; the admin list adds status/approve filters). While the store hides its
 * prices, the public list does not know the price filters and the price sort.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-api-v2-query-parameters
 * @aidlc-adr compat-foundation_rest-api-hardening
 */
final class ProductQuery
{
    /**
     * @param bool $admin Add moderation filters.
     * @return array<string, callable>
     */
    public static function filters(bool $admin = false): array
    {
        $t = (new ShopProduct)->getTable();
        $filters = [
            'category_id'  => fn (Builder $q, string $v) => $q->whereHas('categories', fn ($c) => $c->where($c->getModel()->getTable() . '.id', $v)),
            'brand_id'     => fn (Builder $q, string $v) => $q->where($t . '.brand_id', $v),
            'kind'         => fn (Builder $q, string $v) => $q->where($t . '.kind', (int) $v),
            'product_type' => fn (Builder $q, string $v) => $q->where($t . '.product_type', $v),
            'price_min'    => fn (Builder $q, string $v) => $q->where($t . '.price', '>=', (float) $v),
            'price_max'    => fn (Builder $q, string $v) => $q->where($t . '.price', '<=', (float) $v),
        ];
        if ($admin) {
            $filters['status'] = fn (Builder $q, string $v) => $q->where($t . '.status', (int) $v);
            $filters['approve'] = fn (Builder $q, string $v) => $q->where($t . '.approve', (int) $v);
            $filters['supplier_id'] = fn (Builder $q, string $v) => $q->where($t . '.supplier_id', $v);
        } elseif (!ShopProduct::pricesShown()) {
            unset($filters['price_min'], $filters['price_max']);
        }
        return $filters;
    }

    /**
     * @param bool $admin Administrators always sort by price.
     * @return array<string, string>
     */
    public static function sorts(bool $admin = false): array
    {
        $t = (new ShopProduct)->getTable();
        $sorts = ['price' => $t . '.price', 'created_at' => $t . '.created_at', 'sort' => $t . '.sort', 'sku' => $t . '.sku'];
        if (!$admin && !ShopProduct::pricesShown()) {
            unset($sorts['price']);
        }

        return $sorts;
    }

    /**
     * Search through the product search service (US-CMP-api-v2-query-parameters): the same index and word-prefix
     * matching as the storefront, every language unless `lang` is given; without `sort` the best matches come first.
     * With no index yet, the former bound LIKE on SKU or name (any language).
     *
     * @return callable fn(Builder $q, string $term): void
     *
     * @aidlc-adr compat-foundation_product-search-db-index
     */
    public static function search(): callable
    {
        $t = (new ShopProduct)->getTable();

        return function (Builder $q, string $term) use ($t): void {
            $request = request();
            $lang = (string) $request->query('lang', '');
            $search = app(ProductSearch::class);
            $result = $search->search(ProductSearchQuery::make($term, $lang !== '' ? ApiQuery::lang($request) : null, null, ProductSearchQuery::CONTEXT_API));
            if ($result->mode !== ProductSearchResult::MODE_LIKE) {
                // WHY not with updated_since: sync mode pages by (updated_at, id); a relevance order in front breaks its cursor.
                $rank = (string) $request->query('sort', '') === '' && $request->query('updated_since') === null;
                $search->constrain($q, $result, $t . '.id', $rank);

                return;
            }
            $q->where(function (Builder $w) use ($t, $term) {
                $w->where($t . '.sku', 'like', ApiQuery::like($term))
                  ->orWhereHas('descriptions', fn ($d) => $d->where('name', 'like', ApiQuery::like($term)));
            });
        };
    }
}
