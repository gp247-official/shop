<?php

namespace GP247\Shop\Support;

use GP247\Shop\Models\ShopOrder;
use GP247\Shop\Payment\Models\PaymentRequest;

/**
 * Types of admin notices the shop sends (`gp247-config.admin.notice_types` of gp247/core): the
 * screen a colleague must be able to open to be told, the store the record belongs to, and what
 * the notice opens.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-admin-shell-notice-right-people
 * @aidlc-adr admin-shell_notice-type-registry
 */
final class ShopNotices
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function types(): array
    {
        return [
            'Order' => [
                'screen' => 'admin_order.index', 'icon' => 'fas fa-cart-plus',
                'url' => [self::class, 'orderUrl'], 'store' => [self::class, 'orderStore'],
            ],
            'PaymentRequest' => [
                'screen' => 'admin.payment_request.index', 'icon' => 'fas fa-money-check-alt',
                'url' => [self::class, 'paymentRequestUrl'], 'store' => [self::class, 'paymentRequestStore'],
            ],
        ];
    }

    /**
     * @param string $id
     * @return string
     */
    public static function orderUrl(string $id): string
    {
        return route('admin_order.detail', ['id' => $id]);
    }

    /**
     * @param string $id
     * @return string|null
     */
    public static function orderStore(string $id): ?string
    {
        return self::text(ShopOrder::whereKey($id)->value('store_id'));
    }

    /**
     * @param string $id
     * @return string
     */
    public static function paymentRequestUrl(string $id): string
    {
        return route('admin.payment_request.edit', ['id' => $id]);
    }

    /**
     * @param string $id
     * @return string|null
     */
    public static function paymentRequestStore(string $id): ?string
    {
        return self::text(PaymentRequest::whereKey($id)->value('store_id'));
    }

    /**
     * @param mixed $value
     * @return string|null
     */
    private static function text($value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }
}
