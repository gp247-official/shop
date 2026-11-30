<?php

namespace GP247\Shop\Admin\Livewire\Concerns;

use GP247\Shop\Search\ProductSearch;
use GP247\Shop\Search\ProductSearchResult;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Livewire\Attributes\Locked;

/**
 * Product list: a very broad keyword search shows its page first and counts its total afterwards. An exact count of a
 * match spanning most of a large catalog takes seconds, a page of it ~0.3 s; the pagination shows "counting…" until
 * countSearchTotal() — called by the pending pager once rendered — stores the total, which page turns reuse.
 *
 * Only list rendering takes this path (listRows()); rows() keeps the exact paginator for screens extending the list.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-product-list-find
 * @aidlc-adr compat-foundation_product-search-db-index
 */
trait HasDeferredSearchTotal
{
    /**
     * Total of the broad search named by $searchTotalFor. Locked: set only by countSearchTotal() on the server.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $searchTotal = null;

    /**
     * Signature (keyword · language · store · category) the stored total belongs to.
     *
     * @var string
     */
    #[Locked]
    public string $searchTotalFor = '';

    /** Whether the last keyword search of this request was broad. */
    private bool $searchBroad = false;

    /** Set while listRows() builds the page: a broad result may then be filtered without its score. */
    private bool $searchPageOnly = false;

    /**
     * Rows of the list: the exact paginator, or for a broad search a page whose total is counted afterwards.
     *
     * @return LengthAwarePaginator|Paginator
     */
    protected function listRows()
    {
        $this->searchPageOnly = true;
        try {
            $query = $this->listQuery();
        } finally {
            $this->searchPageOnly = false;
        }
        if (!$this->searchBroad) {
            return $query->paginate($this->perPage);
        }

        // WHY keys first: sorting whole product rows of a broad match costs ~150 ms more at 200k products than sorting
        // their keys; the page's rows are then read by key.
        $key = $query->getModel()->getQualifiedKeyName();
        $keys = (clone $query)->toBase();
        $page = $this->searchTotal !== null && $this->searchTotalFor === $this->searchSignature()
            ? $keys->paginate($this->perPage, [$key . ' as gp247_k'], 'page', null, $this->searchTotal)
            : $keys->simplePaginate($this->perPage, [$key . ' as gp247_k']);
        $ids = array_map(fn ($row) => (string) $row->gp247_k, $page->items());
        $order = array_flip($ids);
        $models = $ids === [] ? collect() : $query->getModel()->newQuery()->with($query->getEagerLoads())->whereKey($ids)->get()
            ->sortBy(fn ($model) => $order[(string) $model->getKey()] ?? PHP_INT_MAX)->values();

        return $page->setCollection($models);
    }

    /**
     * Count the total of the current broad search (called by the pending pager once the page shows).
     *
     * @return void
     */
    public function countSearchTotal(): void
    {
        $signature = $this->searchSignature();
        if ($this->searchKeyword() === '' || ($this->searchTotal !== null && $this->searchTotalFor === $signature)) {
            return;
        }
        $this->searchTotal = (int) $this->filteredQuery()->toBase()->getCountForPagination();
        $this->searchTotalFor = $signature;
    }

    /**
     * Apply a search result to the list query: a broad result is filtered without score only while a page is built,
     * every other caller (count, record locator, screens extending the list) gets the scored, countable form.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param ProductSearch                         $search
     * @param ProductSearchResult                   $result
     * @return void
     */
    protected function constrainSearch($query, ProductSearch $search, ProductSearchResult $result): void
    {
        $this->searchBroad = $result->broad && $result->members !== null && $this->pendingPagerAvailable();
        $search->constrain($query, $this->searchBroad && $this->searchPageOnly ? $result : $result->exact(),
            $query->getModel()->getQualifiedKeyName());
    }

    /**
     * A broad search keeps the page in view after a save: locating the record's page counts the whole result.
     *
     * @param int|string $id
     * @return int|null
     */
    protected function recordPage($id): ?int
    {
        $this->filteredQuery();
        if ($this->searchBroad) {
            return null;
        }

        return parent::recordPage($id);
    }

    /**
     * Forget the stored total (a product was saved, duplicated or deleted).
     *
     * @return void
     */
    protected function forgetSearchTotal(): void
    {
        $this->searchTotal = null;
        $this->searchTotalFor = '';
    }

    /**
     * @return string
     */
    private function searchSignature(): string
    {
        return md5(json_encode([
            $this->searchKeyword(), gp247_get_locale(), (string) $this->storeId(), (string) ($this->filterCategory ?? ''),
        ]));
    }

    /**
     * The pending pager ships with gp247/core; an older core keeps the exact count.
     *
     * @return bool
     */
    private function pendingPagerAvailable(): bool
    {
        return view()->exists('gp247-admin::partials.pagination-pending');
    }
}
