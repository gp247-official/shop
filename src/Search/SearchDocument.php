<?php

namespace GP247\Shop\Search;

use Illuminate\Support\Facades\DB;

/**
 * A product as the search index sees it — the only thing that goes into the `database` index and out to an external
 * driver. Built by the core from public fields: id, store, status, SKU, alias, name / keyword / short description per
 * language, brand, category names per language, selling price, current promotion price and whether it can be bought.
 * Never the cost price, custom fields, the long content or customer data. Immutable.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-product-search-index-schema, US-CMP-product-search-driver-contract
 * @aidlc-adr compat-foundation_product-search-driver-contract
 */
final class SearchDocument
{
    /** Field weights of the `database` index (largest wins when a term is in several fields). */
    public const WEIGHTS = ['name' => 10, 'sku' => 8, 'alias' => 8, 'keyword' => 6, 'brand' => 4, 'category' => 3, 'description' => 1];

    /** Language key of the postings that carry no language (SKU, alias, brand) — searched by the admin list. */
    public const NEUTRAL_LANG = '';

    /** Words of the short description that are indexed. */
    public const DESCRIPTION_WORDS = 64;

    /**
     * @param string                                                         $id
     * @param string                                                         $storeId
     * @param int                                                            $status
     * @param string                                                         $sku
     * @param string                                                         $alias
     * @param array<string, array{name: string, keyword: string, description: string}> $texts lang => texts
     * @param string                                                         $brand Brand name ('' when none).
     * @param array<string, array<int, string>>                              $categories lang => category names
     * @param float                                                          $price
     * @param float|null                                                     $pricePromotion Current promotion price.
     * @param bool                                                           $sellable
     */
    public function __construct(
        public readonly string $id,
        public readonly string $storeId,
        public readonly int $status,
        public readonly string $sku,
        public readonly string $alias,
        public readonly array $texts,
        public readonly string $brand,
        public readonly array $categories,
        public readonly float $price,
        public readonly ?float $pricePromotion,
        public readonly bool $sellable,
    ) {
    }

    /**
     * Documents of existing products, keyed by product id (deleted ids are simply absent).
     *
     * @param array<int, string> $productIds
     * @return array<string, self>
     */
    public static function forProducts(array $productIds): array
    {
        $productIds = array_values(array_unique(array_map('strval', $productIds)));
        if ($productIds === []) {
            return [];
        }
        $db = DB::connection(GP247_DB_CONNECTION);
        $t = fn (string $name): string => GP247_DB_PREFIX . $name;

        $products = $db->table($t('shop_product'))->whereIn('id', $productIds)
            ->get(['id', 'store_id', 'status', 'approve', 'sku', 'alias', 'brand_id', 'price', 'stock', 'kind'])->keyBy('id');
        if ($products->isEmpty()) {
            return [];
        }
        $ids = $products->keys()->map(fn ($id) => (string) $id)->all();

        $texts = [];
        foreach ($db->table($t('shop_product_description'))->whereIn('product_id', $ids)->get(['product_id', 'lang', 'name', 'keyword', 'description']) as $row) {
            $texts[(string) $row->product_id][(string) $row->lang] = [
                'name' => (string) $row->name, 'keyword' => (string) $row->keyword, 'description' => (string) $row->description,
            ];
        }
        $brandIds = $products->pluck('brand_id')->filter()->unique()->values()->all();
        $brands = $brandIds === [] ? [] : $db->table($t('shop_brand'))->whereIn('id', $brandIds)->pluck('name', 'id')->all();
        $categories = [];
        $rows = $db->table($t('shop_product_category') . ' as pc')
            ->join($t('shop_category_description') . ' as cd', 'cd.category_id', '=', 'pc.category_id')
            ->whereIn('pc.product_id', $ids)->get(['pc.product_id', 'cd.lang', 'cd.name']);
        foreach ($rows as $row) {
            $categories[(string) $row->product_id][(string) $row->lang][] = (string) $row->name;
        }
        $promotions = $db->table($t('shop_product_promotion'))->whereIn('product_id', $ids)->where('status_promotion', 1)
            ->where(fn ($q) => $q->whereNull('date_end')->orWhere('date_end', '>=', date('Y-m-d')))
            ->where(fn ($q) => $q->whereNull('date_start')->orWhere('date_start', '<=', date('Y-m-d H:i:s')))
            ->pluck('price_promotion', 'product_id')->all();

        $docs = [];
        foreach ($products as $id => $p) {
            $id = (string) $id;
            $docs[$id] = new self(
                $id, (string) $p->store_id, (int) $p->status, (string) $p->sku, (string) $p->alias, $texts[$id] ?? [],
                (string) ($brands[$p->brand_id] ?? ''), $categories[$id] ?? [], (float) $p->price,
                isset($promotions[$id]) ? (float) $promotions[$id] : null,
                (int) $p->status === 1 && (int) $p->approve === 1 && (float) $p->stock > 0 && (int) $p->kind !== (defined('GP247_PRODUCT_GROUP') ? GP247_PRODUCT_GROUP : 2),
            );
        }

        return $docs;
    }

    /**
     * Index entries of the `database` driver: lang => term => weight. SKU, alias and brand carry no language: they are
     * added to every language the product has a text in, and once more under NEUTRAL_LANG.
     *
     * @return array<string, array<string, int>>
     */
    public function postings(): array
    {
        $common = [];
        $this->add($common, Tokenizer::terms($this->sku), self::WEIGHTS['sku']);
        $compact = Tokenizer::compact($this->sku);
        if ($compact !== '') {
            $this->add($common, [$compact], self::WEIGHTS['sku']);
        }
        $this->add($common, Tokenizer::terms($this->alias), self::WEIGHTS['alias']);
        $this->add($common, Tokenizer::terms($this->brand), self::WEIGHTS['brand']);

        $out = [];
        foreach ($this->texts as $lang => $text) {
            $terms = $common;
            $this->add($terms, Tokenizer::terms($text['name']), self::WEIGHTS['name']);
            $this->add($terms, Tokenizer::terms($text['keyword']), self::WEIGHTS['keyword']);
            $this->add($terms, Tokenizer::terms(implode(' ', $this->categories[$lang] ?? [])), self::WEIGHTS['category']);
            $words = array_slice(Tokenizer::words(Tokenizer::normalize(strip_tags($text['description']))), 0, self::DESCRIPTION_WORDS);
            $this->add($terms, Tokenizer::terms(implode(' ', $words)), self::WEIGHTS['description']);
            $out[(string) $lang] = $terms;
        }
        if ($common !== []) {
            $out[self::NEUTRAL_LANG] = $common;
        }

        return $out;
    }

    /**
     * Plain array form, as an external engine stores it.
     *
     * @return array{id: string, store_id: string, status: int, sku: string, alias: string, texts: array<string, array<string, string>>, brand: string, categories: array<string, array<int, string>>, price: float, price_promotion: float|null, sellable: bool}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'store_id' => $this->storeId, 'status' => $this->status, 'sku' => $this->sku, 'alias' => $this->alias,
            'texts' => $this->texts, 'brand' => $this->brand, 'categories' => $this->categories, 'price' => $this->price,
            'price_promotion' => $this->pricePromotion, 'sellable' => $this->sellable,
        ];
    }

    /**
     * Merge terms into a map, keeping the larger weight.
     *
     * @param array<string, int> $terms
     * @param array<int, string> $new
     * @param int                $weight
     * @return void
     */
    private function add(array &$terms, array $new, int $weight): void
    {
        foreach ($new as $term) {
            if (($terms[$term] ?? 0) < $weight) {
                $terms[$term] = $weight;
            }
        }
    }
}
