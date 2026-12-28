<?php

namespace GP247\Shop\Tests\Feature\ShopAdmin;

use GP247\Core\Models\AdminRole;
use GP247\Core\Models\AdminUser;
use GP247\Shop\Models\ShopOrder;
use GP247\Shop\Models\ShopOrderDetail;
use GP247\Shop\Models\ShopOrderStatus;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Models\ShopProductDescription;
use GP247\Shop\Models\ShopTax;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\ConfiguresStockPolicy;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopOrders;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The lines of an order typed by an admin: the order keeps the tax percent shown on the
 * screen, a wrong line stops the whole order and names itself, and an order created as
 * cancelled holds no goods.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-order-create-line-normalization
 * @aidlc-story US-SADM-order-stock-parity
 * @aidlc-adr shop-admin_order-discount-pre-tax
 */
class OrderCreateLinesTest extends TestCase
{
    use ConfiguresStockPolicy;
    use DatabaseTransactions;
    use MakesShopOrders;

    protected function setUp(): void
    {
        parent::setUp();
        $suffix = substr(uniqid(), -6);
        $user = AdminUser::create([
            'id' => 'AU-OCL-' . $suffix, 'username' => 'ocl_' . $suffix, 'password' => bcrypt('secret'),
            'name' => 'Order Lines', 'email' => 'ocl' . $suffix . '@example.com', 'status' => 1,
        ]);
        $user->roles()->sync([AdminRole::firstOrCreate(['slug' => 'administrator'], ['name' => 'Administrator'])->id]);
        $this->actingAs($user, 'admin');
        session(['adminStoreId' => $this->storeId()]);
        $this->setProductStock(true);
        $this->setBuyOutOfStock(false);
    }

    /**
     * @param array<int, array<string, mixed>> $lines
     * @param array<string, mixed>             $overrides
     * @return \Illuminate\Testing\TestResponse
     */
    private function submit(array $lines, array $overrides = [])
    {
        return $this->from(route('admin_order.create'))->post(route('admin_order.post_create'), array_merge([
            'first_name' => 'John', 'last_name' => 'Doe', 'email' => 'zz-ocl@example.com', 'phone' => '0912345678',
            'address1' => 'Addr 1', 'country' => 'US', 'postcode' => '12345', 'company' => 'ACME',
            'currency' => 'USD', 'exchange_rate' => '1', 'status' => (string) ShopOrderStatus::NEW,
            'payment_method' => 'Cash', 'shipping_method' => 'Free', 'shipping' => 0, 'discount' => 0, 'received' => 0,
            'products' => $lines,
        ], $overrides));
    }

    private function created(): ?ShopOrder
    {
        return ShopOrder::where('email', 'zz-ocl@example.com')->first();
    }

    /**
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    private function line(ShopProduct $product, array $line = []): array
    {
        return array_merge(['product_id' => (string) $product->id, 'name' => 'ZZ line', 'qty' => 1, 'price' => 100, 'tax' => 0], $line);
    }

    public function test_the_order_keeps_the_tax_percent_the_admin_typed(): void
    {
        $product = $this->makeProduct();

        $this->submit([$this->line($product, ['qty' => 2, 'tax' => 8.375])])->assertSessionHasNoErrors();

        $detail = ShopOrderDetail::where('order_id', $this->created()->id)->first();
        $this->assertEqualsWithDelta(8.375, (float) $detail->tax_rate, 0.00001);
        $this->assertEqualsWithDelta(16.75, (float) $detail->tax, 0.001);
        $this->assertEqualsWithDelta(216.75, (float) $this->created()->total, 0.001);
    }

    public function test_a_tax_of_zero_stays_zero_for_a_product_that_is_taxed(): void
    {
        $tax = ShopTax::create(['name' => 'ZZ Ten', 'value' => 10]);
        $this->putStockConfig('product_config', 'product_tax', (string) $tax->id);
        $this->resetTaxMemo();
        $product = $this->makeProduct(['tax_id' => 'auto']);
        $this->assertEqualsWithDelta(10, (float) $product->getTaxValue(), 0.001, 'the product is taxed at 10%');

        $this->submit([$this->line($product, ['tax' => 0])])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(100, (float) $this->created()->total, 0.001);
    }

    public function test_the_product_search_tells_the_screen_the_tax_percent_of_each_product(): void
    {
        $tax = ShopTax::create(['name' => 'ZZ Ten', 'value' => 10]);
        $this->putStockConfig('product_config', 'product_tax', (string) $tax->id);
        $this->resetTaxMemo();
        $product = $this->makeProduct(['tax_id' => 'auto']);
        ShopProductDescription::insert(['product_id' => $product->id, 'lang' => gp247_get_locale(), 'name' => 'ZZ Taxed', 'keyword' => '', 'description' => '', 'content' => '']);

        $this->get(route('admin_order.product_search', ['term' => $product->sku]))
            ->assertOk()
            ->assertJsonPath('0.tax', 10);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function wrongLines(): array
    {
        return [
            'quantity zero' => [['qty' => 0], 'products.0.qty'],
            'negative quantity' => [['qty' => -3], 'products.0.qty'],
            'negative price' => [['price' => -1], 'products.0.price'],
            'negative tax' => [['tax' => -1], 'products.0.tax'],
            'tax above the column' => [['tax' => 10000], 'products.0.tax'],
            'no product chosen' => [['product_id' => ''], 'products.0.product_id'],
            'unknown product' => [['product_id' => 'zz-missing'], 'products.0.product_id'],
        ];
    }

    /**
     * @param array<string, mixed> $wrong
     */
    #[DataProvider('wrongLines')]
    public function test_a_wrong_line_stops_the_order_and_is_named(array $wrong, string $key): void
    {
        $product = $this->makeProduct(['stock' => 10]);

        $response = $this->submit([$this->line($product, $wrong)]);

        $response->assertSessionHasErrors($key);
        $this->assertStringContainsString('#1', (string) session('errors')->first($key));
        $this->assertNull($this->created());
        $this->assertEqualsWithDelta(10, (float) $product->fresh()->stock, 0.0001);
    }

    public function test_an_order_needs_at_least_one_line(): void
    {
        $this->submit([])->assertSessionHasErrors('products');

        $this->assertNull($this->created());
    }

    public function test_a_product_group_cannot_be_ordered(): void
    {
        $group = $this->makeProduct(['kind' => GP247_PRODUCT_GROUP]);

        $this->submit([$this->line($group)])->assertSessionHasErrors('products.0.product_id');
    }

    public function test_a_hidden_product_can_be_sold_by_an_admin(): void
    {
        $product = $this->makeProduct(['status' => 0, 'stock' => 10]);

        $this->submit([$this->line($product, ['qty' => 2])])->assertSessionHasNoErrors();

        $this->assertSame(1, ShopOrderDetail::where('order_id', $this->created()->id)->count());
        $this->assertEqualsWithDelta(8, (float) $product->fresh()->stock, 0.0001);
    }

    public function test_the_lines_come_back_with_what_was_typed_after_an_error(): void
    {
        $product = $this->makeProduct(['stock' => 7]);
        $this->submit([$this->line($product, ['qty' => 3, 'price' => 45.5, 'tax' => 8.375])], ['first_name' => '']);

        $lines = $this->get(route('admin_order.create'))->assertOk()->viewData('oldLines');

        $this->assertCount(1, $lines);
        $this->assertSame((string) $product->id, $lines[0]['product_id']);
        $this->assertSame($product->sku, $lines[0]['sku']);
        $this->assertEqualsWithDelta(3, $lines[0]['qty'], 0.0001);
        $this->assertEqualsWithDelta(45.5, $lines[0]['price'], 0.0001);
        $this->assertEqualsWithDelta(8.375, $lines[0]['tax'], 0.0001);
        $this->assertEqualsWithDelta(7, $lines[0]['stock'], 0.0001);
    }

    public function test_an_order_created_as_cancelled_takes_no_stock_until_it_is_reopened(): void
    {
        $product = $this->makeProduct(['stock' => 10, 'sold' => 0]);

        $this->submit([$this->line($product, ['qty' => 4])], ['status' => (string) ShopOrderStatus::CANCELED])->assertSessionHasNoErrors();

        $order = $this->created();
        $this->assertEqualsWithDelta(10, (float) $product->fresh()->stock, 0.0001);
        $this->assertNotNull($order->stock_returned_at);

        $this->assertNull($order->changeStatus(ShopOrderStatus::PROCESSING));
        $this->assertEqualsWithDelta(6, (float) $product->fresh()->stock, 0.0001, 'reopening takes the goods');
    }

    /** ShopTax keeps its lists for the request. */
    private function resetTaxMemo(): void
    {
        foreach (['getList', 'status', 'arrayId', 'arrayValue'] as $name) {
            (new \ReflectionProperty(ShopTax::class, $name))->setValue(null, null);
        }
    }

    protected function tearDown(): void
    {
        $this->resetTaxMemo();
        parent::tearDown();
    }

    /** @aidlc-story US-SADM-status-discount-guard */
    public function test_a_discount_larger_than_the_goods_creates_no_order(): void
    {
        $product = $this->makeProduct();

        $this->submit([$this->line($product)], ['discount' => 150])->assertSessionHasErrors('discount');
        $this->assertNull($this->created());

        $this->submit([$this->line($product)], ['discount' => 100])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(0, (float) $this->created()->total, 0.001);
    }
}
