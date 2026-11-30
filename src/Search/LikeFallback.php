<?php

namespace GP247\Shop\Search;

/**
 * The former "contains" search, kept for when no index can answer (not built yet, or being rebuilt) so results are
 * never fewer than before the index existed. Each search surface keeps its own columns; this class only makes the
 * pattern, with `%`, `_` and `\` escaped so they are plain characters (they used to match everything on the storefront).
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-LW-005, US-storefront-product-search-index
 * @aidlc-adr compat-foundation_product-search-db-index
 */
final class LikeFallback
{
    /**
     * LIKE pattern "%keyword%" with wildcards escaped (the value is bound, never concatenated into SQL).
     *
     * @param string $keyword
     * @return string
     */
    public static function pattern(string $keyword): string
    {
        return '%' . addcslashes(mb_substr(trim($keyword), 0, Tokenizer::MAX_KEYWORD), '%_\\') . '%';
    }
}
