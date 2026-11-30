<?php

namespace GP247\Shop\Tests\Feature\Compat\Support;

use GP247\Shop\Search\ProductSearchDriver;
use GP247\Shop\Search\ProductSearchQuery;
use GP247\Shop\Search\ProductSearchResult;
use GP247\Shop\Search\SearchDocument;

/**
 * External search engine stand-in for the product search tests.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-product-search-driver-contract
 */
class FakeSearchDriver implements ProductSearchDriver
{
    /** @var array<int, string> */
    public static array $answer = [];
    public static bool $throw = false;
    public static int $sleepMs = 0;
    public static int $calls = 0;
    public static ?ProductSearchQuery $lastQuery = null;
    /** @var array<int, SearchDocument> */
    public static array $synced = [];
    /** @var array<int, string> */
    public static array $removed = [];

    /**
     * @return void
     */
    public static function reset(): void
    {
        self::$answer = [];
        self::$throw = false;
        self::$sleepMs = 0;
        self::$calls = 0;
        self::$lastQuery = null;
        self::$synced = [];
        self::$removed = [];
    }

    /**
     * @param ProductSearchQuery $query
     * @return ProductSearchResult
     */
    public function search(ProductSearchQuery $query): ProductSearchResult
    {
        self::$lastQuery = $query;
        self::$calls++;
        if (self::$sleepMs > 0) {
            usleep(self::$sleepMs * 1000);
        }
        if (self::$throw) {
            throw new \RuntimeException('engine down');
        }

        return ProductSearchResult::ids(self::$answer, count(self::$answer), 'fake');
    }

    /**
     * @param array<int, SearchDocument> $documents
     * @return void
     */
    public function sync(array $documents): void
    {
        if (self::$throw) {
            throw new \RuntimeException('engine down');
        }
        array_push(self::$synced, ...$documents);
    }

    /**
     * @param array<int, string> $productIds
     * @return void
     */
    public function remove(array $productIds): void
    {
        array_push(self::$removed, ...$productIds);
    }
}
