<?php

namespace GP247\Shop\Search;

/**
 * One product search: the keyword as typed, its normalised terms, and where it comes from. Immutable.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-product-search-driver-contract, US-storefront-product-search-index
 * @aidlc-adr compat-foundation_product-search-driver-contract
 */
final class ProductSearchQuery
{
    public const CONTEXT_STOREFRONT = 'storefront';
    public const CONTEXT_ADMIN = 'admin';
    public const CONTEXT_API = 'api';
    public const CONTEXT_MCP = 'mcp';

    /** Most product ids an external driver is asked for. */
    public const DEFAULT_LIMIT = 1000;

    /**
     * @param string             $keyword Keyword as typed (for engines that do their own analysis).
     * @param array<int, string> $terms   Normalised terms (Tokenizer::queryTerms).
     * @param string|null        $lang    Language searched; null = every language.
     * @param string|null        $storeId Store of the caller; null = no store hint (the core still filters).
     * @param string             $context One of the CONTEXT_* constants.
     * @param int                $limit   Most ids an external driver should return.
     */
    public function __construct(
        public readonly string $keyword,
        public readonly array $terms,
        public readonly ?string $lang,
        public readonly ?string $storeId,
        public readonly string $context,
        public readonly int $limit = self::DEFAULT_LIMIT,
    ) {
    }

    /**
     * Build a query from a raw keyword.
     *
     * @param string      $keyword
     * @param string|null $lang
     * @param string|null $storeId
     * @param string      $context
     * @param int         $limit
     * @return self
     */
    public static function make(string $keyword, ?string $lang, ?string $storeId, string $context, int $limit = self::DEFAULT_LIMIT): self
    {
        $keyword = mb_substr(trim($keyword), 0, Tokenizer::MAX_KEYWORD);

        return new self($keyword, Tokenizer::queryTerms($keyword), $lang !== '' ? $lang : null, $storeId, $context, max(1, $limit));
    }
}
