<?php

namespace GP247\Shop\Services\Checkout;

use GP247\Shop\Models\ShopOrder;
use GP247\Shop\Models\ShopOrderStatus;

/**
 * What the shopper is told about the order they just placed: paid, being confirmed by the
 * gateway, not paid yet (with a way to pay), cancelled, or settled outside the site.
 *
 * The order id lives in the session under its own key, so the page survives a reload; only the
 * browser that placed the order can read it or pay from it.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-LW-order-result-page
 * @aidlc-adr storefront_order-result-and-pay-again
 */
final class OrderResult
{
    /** Session key: ['id' => order id, 'completed' => bool]. */
    public const SESSION_KEY = 'orderResult';

    /** Request attribute set while the shopper pays an existing order: a gateway failure must not cancel it. */
    public const PAY_AGAIN = 'gp247.order_pay_again';

    public const PAID = 'paid';
    /** The shopper came back from the gateway; the money is not recorded yet. */
    public const CONFIRMING = 'confirming';
    public const UNPAID = 'unpaid';
    public const CANCELED = 'canceled';
    /** Cash on delivery, bank transfer…: nothing to pay on the site. */
    public const OFFLINE = 'offline';

    private function __construct(
        public readonly ShopOrder $order,
        public readonly string $state,
        public readonly bool $canPay,
    ) {
    }

    /**
     * Keep the order this browser just placed.
     *
     * @param mixed $orderId
     * @param bool  $completed Whether the shopper finished the checkout (came back from the gateway, or needed none).
     * @return void
     */
    public static function remember($orderId, bool $completed): void
    {
        $known = session(self::SESSION_KEY);
        // A replayed submit must not reopen the payment of an order already finished.
        $completed = $completed || (is_array($known) && (string) ($known['id'] ?? '') === (string) $orderId && !empty($known['completed']));
        session([self::SESSION_KEY => ['id' => (string) $orderId, 'completed' => $completed]]);
    }

    /**
     * Result of the order this browser holds, or null.
     *
     * @param mixed $orderId Order of the running checkout; the remembered one when empty.
     * @return self|null
     */
    public static function current($orderId = null): ?self
    {
        $known = (array) session(self::SESSION_KEY, []);
        $orderId = (string) ($orderId ?: ($known['id'] ?? ''));
        $order = $orderId !== '' ? ShopOrder::find($orderId) : null;
        if ($order === null) {
            return null;
        }
        $completed = (string) ($known['id'] ?? '') === $orderId && !empty($known['completed']);
        $state = self::stateOf($order, $completed);

        return new self($order, $state, $state === self::UNPAID && self::takesPayment($order));
    }

    /**
     * Class of the gateway plugin that takes the shopper to pay this order, or null.
     *
     * @param ShopOrder $order
     * @return string|null
     */
    public static function gatewayController(ShopOrder $order): ?string
    {
        $key = (string) $order->payment_method;
        if ($key === '') {
            return null;
        }
        $class = gp247_extension_get_namespace(type: 'Plugins', key: $key) . '\Controllers\FrontController';

        return class_exists($class) && method_exists($class, 'processOrder') ? $class : null;
    }

    /**
     * @param ShopOrder $order
     * @param bool      $completed
     * @return string
     */
    private static function stateOf(ShopOrder $order, bool $completed): string
    {
        if (in_array((int) $order->status, [ShopOrderStatus::CANCELED, ShopOrderStatus::FAILED, ShopOrderStatus::REFUNDED], true)) {
            return self::CANCELED;
        }
        if ((float) $order->total <= 0 || $order->isPaidInFull()) {
            return self::PAID;
        }
        if ($completed) {
            return $order->paysOnline() ? self::CONFIRMING : self::OFFLINE;
        }

        return self::gatewayController($order) !== null ? self::UNPAID : self::OFFLINE;
    }

    /**
     * Whether the gateway may be opened again. Nothing may have been received: a gateway asks
     * for the whole total of the order.
     *
     * @param ShopOrder $order
     * @return bool
     */
    private static function takesPayment(ShopOrder $order): bool
    {
        return (float) $order->received == 0.0
            && !$order->isLocked()
            // The plugin may have been switched off since the order was placed.
            && (int) gp247_config((string) $order->payment_method, gp247_plugin_store_id()) === 1;
    }
}
