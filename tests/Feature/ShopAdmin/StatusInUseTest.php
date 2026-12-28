<?php

namespace GP247\Shop\Tests\Feature\ShopAdmin;

use GP247\Core\Testing\InteractsWithAdminUser;
use GP247\Shop\Admin\Livewire\OrderStatusManager;
use GP247\Shop\Admin\Livewire\PaymentStatusManager;
use GP247\Shop\Admin\Livewire\ShippingStatusManager;
use GP247\Shop\Models\ShopOrderStatus;
use GP247\Shop\Models\ShopPaymentStatus;
use GP247\Shop\Models\ShopShippingStatus;
use GP247\Shop\Tests\Feature\ShopAdmin\Support\MakesShopOrders;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A status that orders still use cannot be deleted: those orders would show none.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-status-discount-guard
 */
class StatusInUseTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAdminUser;
    use MakesShopOrders;

    /** @return array<string, array{0: class-string, 1: class-string, 2: string}> */
    public static function kinds(): array
    {
        return [
            'order' => [OrderStatusManager::class, ShopOrderStatus::class, 'status'],
            'payment' => [PaymentStatusManager::class, ShopPaymentStatus::class, 'payment_status'],
            'shipping' => [ShippingStatusManager::class, ShopShippingStatus::class, 'shipping_status'],
        ];
    }

    #[DataProvider('kinds')]
    public function test_a_status_is_deleted_only_once_no_order_uses_it(string $screen, string $model, string $column): void
    {
        $this->asUser(administrator: true);
        $status = $model::create(['name' => 'ZZ Used']);
        $order = $this->makeOrder();
        $order->forceFill([$column => $status->id])->save();

        Livewire::test($screen)->call('delete', $status->id);
        $this->assertNotNull($model::find($status->id));

        $order->forceFill([$column => 1])->save();
        Livewire::test($screen)->call('delete', $status->id);
        $this->assertNull($model::find($status->id));
    }
}
