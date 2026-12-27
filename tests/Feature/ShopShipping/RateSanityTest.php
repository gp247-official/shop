<?php

namespace GP247\Shop\Tests\Feature\ShopShipping;

use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Services\CartItem;
use GP247\Shop\Shipping\Data\Money;
use GP247\Shop\Shipping\Data\ShippingRate;
use GP247\Shop\Shipping\RateRequestFactory;
use GP247\Shop\Shipping\RateService;
use GP247\Shop\Shipping\ShippingCheckout;
use GP247\Shop\Shipping\ShippingItemFactory;
use GP247\Shop\Tests\Feature\ShopShipping\Support\FakeCarrier;
use GP247\Shop\Tests\Feature\ShopShipping\Support\FakeShippingRegistry;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * A wrong answer of a carrier never becomes free delivery or a broken order; a fractional
 * quantity is shipped as what it weighs; goods that are downloaded need no delivery.
 *
 * @aidlc-unit shop-shipping
 * @aidlc-story US-shop-shipping-checkout-rates
 * @aidlc-story US-LW-checkout-nothing-to-ship
 */
#[Group('shop-shipping')]
class RateSanityTest extends TestCase
{
    use DatabaseTransactions;

    private function product(array $overrides = []): ShopProduct
    {
        return ShopProduct::create(array_merge([
            'sku' => 'ZZ-RS-' . uniqid(), 'alias' => 'zz-rs-' . uniqid(), 'price' => 10, 'stock' => 100, 'status' => 1, 'approve' => 1,
            'kind' => 0, 'weight' => 1000, 'weight_class' => 'g', 'tax_id' => 0,
        ], $overrides));
    }

    private function line(ShopProduct $product, float $qty): CartItem
    {
        $item = new CartItem($product->id, 'ZZ line', [], (string) config('app.storeId'));
        $item->qty = $qty;

        return $item;
    }

    /**
     * @param array<int, ShippingRate> $rates
     * @return array<string, mixed>
     */
    private function quote(array $rates): array
    {
        session()->forget([RateService::SESSION_QUOTES, RateService::SESSION_DOWN]);
        $carrier = new FakeCarrier();
        $carrier->key = 'SaneFake';
        $carrier->rates = $rates;
        FakeShippingRegistry::bind(['SaneFake' => $carrier]);
        $request = RateRequestFactory::fromCheckout(['country' => 'VN'], [$this->line($this->product(), 1)], (string) config('app.storeId'));

        return RateService::instance()->quote($request, false);
    }

    private function rate(string $code, mixed $amount): ShippingRate
    {
        return new ShippingRate('SaneFake', $code, 'Fake ' . $code, new Money($amount, (string) (gp247_currency_code() ?: 'USD')));
    }

    public function test_a_price_that_is_not_one_is_dropped_instead_of_becoming_free(): void
    {
        $answer = $this->quote([$this->rate('minus', '-5'), $this->rate('text', 'n/a'), $this->rate('huge', '99999999999999'),
            $this->rate(str_repeat('x', 101), '5'), $this->rate('free', '0'), $this->rate('ok', '7')]);

        $this->assertSame(['SaneFake:free', 'SaneFake:ok'], array_keys($answer['rates']));
        $this->assertNotEmpty($answer['errors']['SaneFake']);
    }

    public function test_a_carrier_shows_at_most_fifty_prices(): void
    {
        $answer = $this->quote(array_map(fn (int $i) => $this->rate('s' . $i, (string) $i), range(1, 80)));

        $this->assertCount(50, $answer['rates']);
    }

    public function test_a_fractional_quantity_weighs_and_is_worth_exactly_that_much(): void
    {
        $request = RateRequestFactory::fromCheckout(['country' => 'VN'], [$this->line($this->product(), 2.5)], (string) config('app.storeId'));

        $this->assertSame(2500, $request->totalWeightGrams());
        $this->assertEqualsWithDelta(25, $request->declaredValue->value(), 0.001);
        $this->assertSame(1, $request->items[0]->qty, 'one parcel');
        $this->assertEqualsWithDelta(25, $request->items[0]->unitValue->value(), 0.001);

        $light = RateRequestFactory::fromCheckout(['country' => 'VN'], [$this->line($this->product(), 0.3)], (string) config('app.storeId'));
        $this->assertSame(300, $light->totalWeightGrams());
    }

    public function test_a_whole_quantity_is_described_as_before(): void
    {
        $item = ShippingItemFactory::fromProduct($this->product(), 3, [], new Money('10', 'USD'), (string) config('app.storeId'));

        $this->assertSame(3, $item->qty);
        $this->assertSame(1000, $item->weightGrams);
    }

    public function test_only_a_cart_of_downloads_needs_no_delivery(): void
    {
        DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'admin_config')->where('key', 'use_shipping')->update(['value' => '1']);
        \GP247\Core\Models\AdminConfig::forgetMemo();
        $file = $this->product(['product_type' => 'download']);
        $box = $this->product();

        $this->assertTrue(ShippingCheckout::required([]), 'nothing known about the cart yet');
        $this->assertTrue(ShippingCheckout::required([$this->line($box, 1)]));
        $this->assertTrue(ShippingCheckout::required([$this->line($file, 1), $this->line($box, 1)]));
        $this->assertFalse(ShippingCheckout::required([$this->line($file, 1)]));
        $this->assertFalse(ShippingCheckout::required([json_decode((string) json_encode($this->line($file, 1)), true)]), 'lines of a JSON session');

        DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'admin_config')->where('key', 'use_shipping')->update(['value' => '0']);
        \GP247\Core\Models\AdminConfig::forgetMemo();
        $this->assertFalse(ShippingCheckout::required([$this->line($box, 1)]));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        \GP247\Core\Models\AdminConfig::forgetMemo();
    }
}
