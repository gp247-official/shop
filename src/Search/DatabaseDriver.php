<?php

namespace GP247\Shop\Search;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Built-in search driver on the three index tables. Each term of the query matches the beginning of indexed terms
 * (`term LIKE 'x%'` on the dictionary — a B-tree range); a product must match every term; its score is the sum, over
 * the query terms, of the best field weight it matched with.
 *
 * Answers with a subquery of (product_id, score) rather than an id list, so a common word on a large catalog never
 * loads tens of thousands of ids into PHP. Portable SQL: GROUP BY selects only grouped columns and aggregates
 * (NFR-MAINT-sql-mysql-mariadb-portable), every value is bound (NFR-SEC-dynamic-sql-allowlist).
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-storefront-product-search-index, US-CMP-product-search-index-schema
 * @aidlc-adr compat-foundation_product-search-db-index
 */
class DatabaseDriver implements ProductSearchDriver
{
    /** Most dictionary terms one query term expands to — guards a short prefix on a large shop. */
    public const MAX_EXPANSION = 300;

    /**
     * Most postings a term may have to restrict the other terms of the keyword to its documents. Read with `static::`
     * so a test can lower it; 0 turns the restriction off.
     */
    public const RARE_TERM_CAP = 5000;

    /**
     * @param ProductSearchQuery $query
     * @return ProductSearchResult
     */
    public function search(ProductSearchQuery $query): ProductSearchResult
    {
        $db = DB::connection(GP247_DB_CONNECTION);
        // WHY: the terms of SAMPLE-2-1 are just "sample" (single characters are dropped), which listed every
        // SAMPLE product. When that very code exists it is what was asked for; otherwise search by terms.
        $code = Tokenizer::codeTerm($query->keyword);
        if ($code !== null && $query->terms !== [$code]) {
            $codeIds = $this->expand($code);
            if ($codeIds !== [] && $this->postings($db, $query, $codeIds)->exists()) {
                return $this->search(new ProductSearchQuery($query->keyword, [$code], $query->lang, $query->storeId, $query->context, $query->limit));
            }
        }
        $sets = [];
        foreach ($query->terms as $term) {
            $termIds = $this->expand($term);
            if ($termIds === []) {
                // A term nothing starts with: no product can match every term.
                return new ProductSearchResult(ProductSearchResult::MODE_IDS, [], null, 0, 'database');
            }
            $sets[] = $termIds;
        }

        $counts = $this->postingCounts($db, $query, $sets);
        $broad = $this->isBroad($query, $counts);
        [$rare, $docIds] = $broad ? [null, []] : $this->rareTerm($db, $query, $sets, $counts);
        $branches = [];
        foreach ($sets as $i => $termIds) {
            $branch = $this->postings($db, $query, $termIds)->selectRaw('doc_id, MAX(weight) AS w');
            if ($rare !== null && $i !== $rare) {
                $branch->whereIn('doc_id', $docIds);
                if (in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
                    // WHY: with `lang IN (x, '')` (admin) MySQL picks the doc_id index and reads every posting of each
                    // document; the primary key (term_id, lang, doc_id) looks each (term, document) pair up directly.
                    $branch->useIndex('PRIMARY');
                }
            }
            $branches[] = $branch->groupBy('doc_id');
        }
        $union = array_shift($branches);
        foreach ($branches as $branch) {
            $union->unionAll($branch);
        }

        // WHY group by doc first: only documents matching every term are joined to their product id.
        $matched = $db->query()->fromSub($union, 'x')
            ->selectRaw('x.doc_id AS doc_id, SUM(x.w) AS score')
            ->groupBy('x.doc_id')
            ->havingRaw('COUNT(*) = ?', [count($query->terms)]);
        $sub = $db->query()->fromSub($matched, 'm')
            ->join(GP247_DB_PREFIX . 'shop_search_doc as d', 'd.id', '=', 'm.doc_id')
            ->select(['d.product_id AS product_id', 'm.score AS score']);

        return new ProductSearchResult(ProductSearchResult::MODE_SUBQUERY, [], $sub, null, 'database', false, $broad,
            $broad ? $this->members($db, $query, $sets) : null);
    }

    /**
     * The `database` index is written by SearchIndexer; nothing to do here.
     *
     * @param array<int, SearchDocument> $documents
     * @return void
     */
    public function sync(array $documents): void
    {
    }

    /**
     * @param array<int, string> $productIds
     * @return void
     */
    public function remove(array $productIds): void
    {
    }

    /**
     * Dictionary ids of terms starting with a query term.
     *
     * @param string $term Normalised query term.
     * @return array<int, int>
     */
    protected function expand(string $term): array
    {
        $db = DB::connection(GP247_DB_CONNECTION);
        $table = $db->table(GP247_DB_PREFIX . 'shop_search_term');
        // WHY exact for one character: as a prefix it would expand to a large part of the dictionary; a CJK character is
        // indexed on its own too, so the exact term already finds every product containing it.
        if (mb_strlen($term) === 1) {
            return $table->where('term', $term)->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        // No ORDER BY: the B-tree range of the prefix stops at the limit.
        return $table->where('term', 'like', addcslashes($term, '%_\\') . '%')
            ->limit(self::MAX_EXPANSION)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Posting count of each term, read up to a cap (one query), or [] when no decision needs it: a keyword of one word
     * outside the admin.
     *
     * @param Connection                  $db
     * @param ProductSearchQuery          $query
     * @param array<int, array<int, int>> $sets Dictionary ids per query term.
     * @return array<int, int> Count per index of $sets; a count above the cap reads cap + 1.
     */
    private function postingCounts(Connection $db, ProductSearchQuery $query, array $sets): array
    {
        $rareCap = (int) static::RARE_TERM_CAP;
        $limit = $query->context === ProductSearchQuery::CONTEXT_ADMIN ? $this->adminExactCountLimit() : 0;
        $cap = max(count($sets) >= 2 ? $rareCap : 0, $limit);
        if ($cap <= 0) {
            return [];
        }

        $counts = $db->query();
        foreach ($sets as $i => $termIds) {
            $capped = $db->query()->fromSub($this->postings($db, $query, $termIds)->selectRaw('1')->limit($cap + 1), 'c' . $i)
                ->selectRaw('COUNT(*)');
            $counts->selectSub($capped, 'n' . $i);
        }
        $row = (array) $counts->first();
        $n = [];
        foreach (array_keys($sets) as $i) {
            $n[$i] = (int) ($row['n' . $i] ?? 0);
        }

        return $n;
    }

    /**
     * Admin only: every word has more postings than the exact-count limit, so counting the result exactly is slow.
     *
     * @param ProductSearchQuery $query
     * @param array<int, int>    $counts
     * @return bool
     */
    private function isBroad(ProductSearchQuery $query, array $counts): bool
    {
        $limit = $query->context === ProductSearchQuery::CONTEXT_ADMIN ? $this->adminExactCountLimit() : 0;

        return $limit > 0 && $counts !== [] && min($counts) > $limit;
    }

    /**
     * @return int Postings above which an admin search counts its total afterwards (0: always at once).
     */
    private function adminExactCountLimit(): int
    {
        return max(0, (int) config('gp247-config.shop.search_admin_exact_count_limit', 50000));
    }

    /**
     * The rare term of a keyword and its documents, when it is worth restricting the other terms to them: a term with
     * at most RARE_TERM_CAP postings while another term has more. When every term is that small the full query is
     * already cheap, and restricting costs more than it saves.
     *
     * @param Connection                  $db
     * @param ProductSearchQuery          $query
     * @param array<int, array<int, int>> $sets   Dictionary ids per query term.
     * @param array<int, int>             $counts Posting counts from postingCounts().
     * @return array{0: int|null, 1: array<int, int>} Index of the rare term in $sets (null: no restriction), its doc ids.
     */
    private function rareTerm(Connection $db, ProductSearchQuery $query, array $sets, array $counts): array
    {
        $cap = (int) static::RARE_TERM_CAP;
        if (count($sets) < 2 || $cap <= 0 || $counts === []) {
            return [null, []];
        }
        $rare = array_search(min($counts), $counts, true);
        if ($counts[$rare] > $cap || max($counts) <= $cap) {
            return [null, []];
        }

        $docIds = $this->postings($db, $query, $sets[$rare])->distinct()->pluck('doc_id')->map(fn ($id) => (int) $id)->all();

        return [$rare, $docIds];
    }

    /**
     * Product ids matching every term, without score: one semi-join per term on the document table.
     *
     * @param Connection                  $db
     * @param ProductSearchQuery          $query
     * @param array<int, array<int, int>> $sets
     * @return Builder
     */
    private function members(Connection $db, ProductSearchQuery $query, array $sets): Builder
    {
        $members = $db->table(GP247_DB_PREFIX . 'shop_search_doc')->select('product_id');
        foreach ($sets as $termIds) {
            $members->whereIn('id', $this->postings($db, $query, $termIds)->select('doc_id'));
        }

        return $members;
    }

    /**
     * Postings of a set of dictionary ids in the languages the query reads.
     *
     * @param Connection         $db
     * @param ProductSearchQuery $query
     * @param array<int, int>    $termIds
     * @return Builder
     */
    private function postings(Connection $db, ProductSearchQuery $query, array $termIds): Builder
    {
        return $db->table(GP247_DB_PREFIX . 'shop_search_posting')
            ->whereIn('term_id', $termIds)
            ->when($query->lang !== null, fn ($q) => $query->context === ProductSearchQuery::CONTEXT_ADMIN
                // The admin also finds a product by SKU / slug / brand without a text in its language (neutral postings).
                ? $q->whereIn('lang', [$query->lang, SearchDocument::NEUTRAL_LANG])
                : $q->where('lang', $query->lang));
    }
}
