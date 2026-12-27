<?php

namespace GP247\Shop\Tests\Feature\ShopAdmin;

use GP247\Core\Models\AdminUser;
use GP247\Shop\Services\Catalog\ProductWriter;
use GP247\Shop\Services\Catalog\WriteContext;
use GP247\Shop\Tests\Feature\Compat\Support\ApiFixtures;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;

/**
 * Staff format a product description but cannot put code in it; administrators and writes without
 * a person behind them are not affected.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-CMP-staff-html-no-active-content
 */
class ProductStaffHtmlTest extends TestCase
{
    use DatabaseTransactions;
    use ApiFixtures;

    private function write(string $id, string $html, ?AdminUser $by): string
    {
        $ctx = new WriteContext((string) GP247_STORE_ID_ROOT, WriteContext::ACTOR_ADMIN, $by !== null ? (string) $by->id : null);
        app(ProductWriter::class)->save($ctx, ['descriptions' => ['en' => ['content' => $html]]], $id, ['validated' => true]);

        return (string) \GP247\Shop\Models\ShopProductDescription::where('product_id', $id)->where('lang', 'en')->value('content');
    }

    public function test_code_from_staff_is_refused_and_an_administrators_text_is_kept(): void
    {
        $id = (string) $this->makeProduct()->id;
        $staff = $this->makeAdmin();
        $owner = $this->makeAdmin([], ['administrator']);
        $code = '<p>a</p><script>x()</script>';

        try {
            $this->write($id, $code, $staff);
            $this->fail('refused');
        } catch (ValidationException $e) {
            $this->assertSame(['desc.en.content'], array_keys($e->errors()));
        }
        $this->assertSame('<p><b>a</b></p>', $this->write($id, '<p><b>a</b></p>', $staff));
        $this->assertSame($code, $this->write($id, $code, $owner));
        $this->assertSame($code, $this->write($id, $code, $staff), 'an unchanged text is not looked at');
        $this->assertSame('<script>y()</script>', $this->write($id, '<script>y()</script>', null));
    }
}
