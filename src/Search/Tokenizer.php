<?php

namespace GP247\Shop\Search;

/**
 * Normalises text into search terms — the same way for product texts at index time and for the shopper's keyword at
 * search time, so the two always meet.
 *
 * Steps: full-width ASCII to half-width and odd spaces to a space; kana to full-width katakana (half-width katakana and
 * hiragana alike); lower case; accents removed from Latin letters only
 * (`đ` → `d`); every character that is not a letter or a digit separates words; a run of CJK characters becomes the
 * pairs of neighbouring characters (bigrams) — and, on the index side only, each character too, so a one-character keyword
 * finds every product containing it; each term is cut to 64 characters.
 * Needs only mbstring (no ext-intl, often missing on shared hosts).
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-storefront-product-search-index, US-CMP-product-search-index-schema
 * @aidlc-adr compat-foundation_product-search-db-index
 */
final class Tokenizer
{
    /** Longest stored term (column width of shop_search_term.term). */
    public const MAX_TERM = 64;

    /** Longest keyword read, in characters, before it is split. */
    public const MAX_KEYWORD = 100;

    /** Words of a keyword that are used; the rest is ignored. */
    public const MAX_KEYWORD_TERMS = 8;

    /** CJK scripts (Han, Hiragana, Katakana incl. long vowel mark, Hangul) — the runs split into bigrams. */
    private const CJK = '\x{3005}\x{3006}\x{3040}-\x{30FF}\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}\x{F900}-\x{FAFF}\x{AC00}-\x{D7AF}\x{1100}-\x{11FF}\x{FF66}-\x{FF9F}';

    /** @var array<string, string>|null Latin letters with accents => base letter. */
    private static ?array $fold = null;

    /**
     * Terms of a product text (index side). Duplicates removed, order kept.
     *
     * @param string $text Any text (HTML already removed by the caller).
     * @return array<int, string>
     */
    public static function terms(string $text): array
    {
        return self::tokens($text, true);
    }

    /**
     * Terms of a text, with or without the single characters of CJK runs.
     *
     * @param string $text
     * @param bool   $index Index side: add each CJK character of a run of two or more.
     * @return array<int, string>
     */
    private static function tokens(string $text, bool $index): array
    {
        $terms = [];
        foreach (self::words(self::normalize($text)) as $word) {
            foreach (self::split($word, $index) as $term) {
                $terms[$term] = true;
            }
        }

        return array_map('strval', array_keys($terms));
    }

    /**
     * Words of a text after normalisation, in order, duplicates kept (used to take the first N words of a field).
     *
     * @param string $text
     * @return array<int, string>
     */
    public static function words(string $text): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);

        return $parts === false ? [] : $parts;
    }

    /**
     * Terms of a keyword (search side): cut to 100 characters, at most 8 terms, and one-character Latin / digit terms
     * dropped while other terms remain (they would match too much and add nothing).
     *
     * @param string $keyword Raw keyword typed by a person or sent by a client.
     * @return array<int, string> Empty when the keyword holds no letter or digit.
     */
    public static function queryTerms(string $keyword): array
    {
        // Keyword side: CJK pairs only (each pair implies its characters, already indexed).
        $terms = self::tokens(mb_substr($keyword, 0, self::MAX_KEYWORD), false);
        $long = array_values(array_filter($terms, fn (string $t) => mb_strlen($t) > 1 || preg_match('/[' . self::CJK . ']/u', $t) === 1));
        $terms = $long !== [] ? $long : $terms;

        return array_slice($terms, 0, self::MAX_KEYWORD_TERMS);
    }

    /**
     * The keyword as one code, when it reads like a product code whose short parts queryTerms() drops:
     * `SAMPLE-2-1` → `sample21`. SKUs are indexed in this form too.
     *
     * @param string $keyword
     * @return string|null Null for words, phrases and codes that keep all their parts.
     */
    public static function codeTerm(string $keyword): ?string
    {
        $words = self::words(self::normalize(trim($keyword)));
        $short = array_filter($words, static fn (string $w): bool => mb_strlen($w) === 1);
        // A digit tells a code from a word such as "t-shirt", which is looked for in names.
        if (count($words) < 2 || $short === [] || preg_match('/\s/u', trim($keyword)) === 1 || preg_match('/\d/', $keyword) !== 1) {
            return null;
        }

        return self::compact($keyword);
    }

    /**
     * Compact form of a code (SKU): normalised and every separator removed — `ZZ-BYSKU-001` → `zzbysku001`.
     *
     * @param string $code
     * @return string '' when nothing is left.
     */
    public static function compact(string $code): string
    {
        return mb_substr(implode('', self::words(self::normalize($code))), 0, self::MAX_TERM);
    }

    /**
     * Normalise a text: width, kana, case, Latin accents, spaces.
     *
     * @param string $text
     * @return string
     */
    public static function normalize(string $text): string
    {
        // Full-width ASCII (U+FF01–U+FF5E) to half-width; ideographic space and NBSP to a plain space.
        $text = (string) preg_replace_callback('/[\x{FF01}-\x{FF5E}]/u', fn ($m) => mb_chr(mb_ord($m[0]) - 0xFEE0), $text);
        $text = str_replace(["\u{3000}", "\u{00A0}"], ' ', $text);
        // WHY: shoppers and imported data write the same Japanese word as half-width katakana (old POS / spreadsheets) or in
        // hiragana; folding both to full-width katakana (detached voiced marks joined) makes them meet. Terms only — names shown
        // to shoppers are unchanged.
        $text = mb_convert_kana($text, 'KVC', 'UTF-8');

        $text = strtr(mb_strtolower($text), self::foldMap());

        // WHY: some keyboards (macOS) send decomposed letters — a base letter followed by combining accents.
        return (string) preg_replace('/(?<=[a-z])\p{Mn}+/u', '', $text);
    }

    /**
     * Split one normalised word: CJK runs into bigrams (plus each character on the index side), everything else kept whole
     * (cut to 64 characters).
     *
     * @param string $word
     * @param bool   $index
     * @return array<int, string>
     */
    private static function split(string $word, bool $index): array
    {
        $out = [];
        $chunks = preg_split('/([' . self::CJK . ']+)/u', $word, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($chunks as $chunk) {
            if (preg_match('/^[' . self::CJK . ']+$/u', $chunk) !== 1) {
                $out[] = mb_substr($chunk, 0, self::MAX_TERM);
                continue;
            }
            $chars = mb_str_split($chunk);
            if (count($chars) === 1) {
                $out[] = $chars[0];
                continue;
            }
            for ($i = 0; $i < count($chars) - 1; $i++) {
                $out[] = $chars[$i] . $chars[$i + 1];
            }
            if ($index) {
                array_push($out, ...$chars);
            }
        }

        return $out;
    }

    /**
     * Lower-case Latin letters with diacritics (Latin-1 Supplement, Latin Extended-A/B, Latin Extended Additional)
     * mapped to their base letter. A fixed table, built once per process (no ext-intl needed).
     *
     * @return array<string, string>
     */
    private static function foldMap(): array
    {
        if (self::$fold !== null) {
            return self::$fold;
        }
        $map = ['đ' => 'd', 'ð' => 'd', 'ø' => 'o', 'ł' => 'l', 'ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe', 'þ' => 'th', 'ı' => 'i'];
        $groups = [
            'a' => 'àáâãäåāăąǎǟǡǻȁȃȧạảấầẩẫậắằẳẵặ', 'c' => 'çćĉċč', 'd' => 'ďđ', 'e' => 'èéêëēĕėęěȅȇȩẹẻẽếềểễệ',
            'g' => 'ĝğġģǧǵ', 'h' => 'ĥħȟḥ', 'i' => 'ìíîïĩīĭįǐȉȋịỉ', 'j' => 'ĵǰ', 'k' => 'ķǩ', 'l' => 'ĺļľŀł',
            'n' => 'ñńņňǹ', 'o' => 'òóôõöōŏőơǒǫǭȍȏȫȭȯȱọỏốồổỗộớờởỡợ', 'r' => 'ŕŗřȑȓ', 's' => 'śŝşšșṡ', 't' => 'ţťŧțṫ',
            'u' => 'ùúûüũūŭůűųưǔǖǘǚǜȕȗụủứừửữự', 'w' => 'ŵẁẃẅ', 'y' => 'ýÿŷȳỳỵỷỹ', 'z' => 'źżžẓ',
        ];
        foreach ($groups as $base => $letters) {
            foreach (mb_str_split($letters) as $letter) {
                $map[$letter] = $base;
            }
        }

        return self::$fold = $map;
    }
}
