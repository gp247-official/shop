<?php

namespace GP247\Shop\Tests\Unit\Compat;

use GP247\Shop\Models\ShopProductTag;
use GP247\Shop\Tests\TestCase;

/**
 * The canonical alias of a product tag name: a name with nothing usable in a URL gives an
 * empty alias (so the product form skips it), never a lone "-".
 *
 * @aidlc-unit compat-foundation
 */
class ProductTagAliasTest extends TestCase
{
    /**
     * @return void
     */
    public function test_a_name_with_no_usable_character_gives_an_empty_alias(): void
    {
        foreach (['###', ' - ', '!!', '--', '#-#'] as $name) {
            $this->assertSame('', ShopProductTag::normalizeAlias($name), json_encode($name));
        }
    }

    /**
     * @return void
     */
    public function test_a_usable_name_keeps_its_inner_dashes_but_not_the_outer_ones(): void
    {
        $this->assertSame('ao-1', ShopProductTag::normalizeAlias('Áo #1'));
        $this->assertSame('summer-sale', ShopProductTag::normalizeAlias('-Summer sale-'));
    }
}
