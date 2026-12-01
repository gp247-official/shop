<?php

namespace GP247\Shop\Tests\Unit\Compat;

use GP247\Shop\Search\ProductSearchQuery;
use GP247\Shop\Search\ProductSearchResult;
use GP247\Shop\Search\Tokenizer;
use PHPUnit\Framework\TestCase;

/**
 * Normalisation shared by the product search index and the keyword: case, Latin accents, widths, separators, CJK bigrams.
 */
class ProductSearchTokenizerTest extends TestCase
{
    public function test_lower_case_and_vietnamese_accents_are_removed(): void
    {
        $this->assertSame(['am', 'dun', 'nuoc'], Tokenizer::terms('ẤM ĐUN Nước'));
        $this->assertSame(['dong', 'ho'], Tokenizer::terms('Đồng hồ'));
    }

    public function test_decomposed_accents_are_removed_too(): void
    {
        $this->assertSame(['nuoc'], Tokenizer::terms("nu\u{031B}\u{0301}o\u{031B}c"));
    }

    public function test_every_non_letter_non_digit_separates_words(): void
    {
        $this->assertSame(['zz', 'kettle', '001', 'a', 'b'], Tokenizer::terms('ZZ-kettle_001 / a.b'));
    }

    public function test_full_width_ascii_and_odd_spaces_are_normalised(): void
    {
        $this->assertSame(['abc', '12'], Tokenizer::terms("ＡＢＣ\u{3000}１２"));
        $this->assertSame(['blue', 'mug'], Tokenizer::terms("blue\u{00A0}mug"));
    }

    public function test_cjk_runs_become_bigrams_and_a_single_character_stays(): void
    {
        $this->assertSame(['電気', '気ケ', 'ケト', 'トル', '電', '気', 'ケ', 'ト', 'ル'], Tokenizer::terms('電気ケトル'));
        $this->assertSame(['傘'], Tokenizer::terms('傘'));
        $this->assertSame(['ステ', 'テン', 'ンレ', 'レス', 'ス', 'テ', 'ン', 'レ', 'mug'], Tokenizer::terms('ステンレスmug'));
        $this->assertSame(['電気', '気ケ', 'ケト', 'トル'], Tokenizer::queryTerms('電気ケトル'));
    }

    public function test_kana_is_folded_to_full_width_katakana(): void
    {
        // Half-width katakana, a detached voiced mark and hiragana all reach the same terms as full-width katakana.
        $this->assertSame(Tokenizer::terms('ケトル'), Tokenizer::terms('ｹﾄﾙ'));
        $this->assertSame(Tokenizer::terms('ケトル'), Tokenizer::terms('けとる'));
        $this->assertSame(Tokenizer::terms('デンキ'), Tokenizer::terms('ﾃﾞﾝｷ'));
        $this->assertSame(Tokenizer::queryTerms('パン'), Tokenizer::queryTerms('ﾊﾟﾝ'));
        $this->assertSame(['ステ', 'テン', 'ンレ', 'レス'], Tokenizer::queryTerms('ｽﾃﾝﾚｽ'));

        // Han, Latin and Vietnamese are left as they were; folding twice changes nothing.
        $this->assertSame(['緑茶', '緑', '茶'], Tokenizer::terms('緑茶'));
        $this->assertSame(['am', 'dun', 'nuoc'], Tokenizer::terms('Ấm đun nước'));
        $this->assertSame(Tokenizer::normalize('ケトル'), Tokenizer::normalize(Tokenizer::normalize('ｹﾄﾙ')));
    }

    public function test_terms_are_cut_to_64_characters_and_deduplicated(): void
    {
        $terms = Tokenizer::terms(str_repeat('a', 80) . ' x x');
        $this->assertSame(64, mb_strlen($terms[0]));
        $this->assertSame(['x'], array_slice($terms, 1));
    }

    public function test_keyword_keeps_eight_terms_and_drops_lone_letters_when_others_remain(): void
    {
        $this->assertSame(['one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight'], Tokenizer::queryTerms('one two three four five six seven eight nine'));
        $this->assertSame(['mug'], Tokenizer::queryTerms('a mug'));
        $this->assertSame(['a'], Tokenizer::queryTerms('a'));
        $this->assertSame(['ケ'], Tokenizer::queryTerms('ケ'));
        $this->assertSame([], Tokenizer::queryTerms('?!…'));
    }

    public function test_keyword_is_read_up_to_100_characters(): void
    {
        // 98 characters of "x " then "late": only "la" is inside the first 100 characters.
        $this->assertSame(['la'], Tokenizer::queryTerms(str_repeat('x ', 49) . 'late'));
        $this->assertSame([], Tokenizer::queryTerms(str_repeat(' ', 100) . 'late'));
    }

    public function test_compact_form_of_a_code_has_no_separator(): void
    {
        $this->assertSame('zzbysku001', Tokenizer::compact('ZZ-BYSKU-001'));
        $this->assertSame('', Tokenizer::compact('--'));
    }

    public function test_a_query_carries_its_normalised_terms(): void
    {
        $query = ProductSearchQuery::make('  Ấm  đun ', 'vi', '1', ProductSearchQuery::CONTEXT_STOREFRONT);
        $this->assertSame(['am', 'dun'], $query->terms);
        $this->assertSame('vi', $query->lang);
        $this->assertNull(ProductSearchQuery::make('x', '', null, ProductSearchQuery::CONTEXT_API)->lang);
    }

    public function test_driver_ids_are_deduplicated_and_unsafe_values_dropped(): void
    {
        $result = ProductSearchResult::ids(['a', 'b', 'a', '', ['x'], str_repeat('z', 65), 7], 3, 'fake');
        $this->assertSame(['a', 'b', '7'], $result->ids);
        $this->assertSame(ProductSearchResult::MODE_IDS, $result->mode);
        $this->assertTrue($result->asDegraded()->degraded);
    }

    public function test_index_side_adds_single_cjk_characters_and_keyword_side_keeps_pairs(): void
    {
        $this->assertSame(['緑茶', '緑', '茶'], Tokenizer::terms('緑茶'));
        $this->assertSame(['緑茶'], Tokenizer::queryTerms('緑茶'));
        $this->assertSame(['茶'], Tokenizer::queryTerms('茶'));
    }
}
