<?php

namespace GP247\Shop\Payment\Support;

use GP247\Core\Models\AdminNotice;

/**
 * Tells the administrators, once, about money that was recorded but needs a person: paid on a
 * cancelled order, paid twice, or reported under a reference that belongs to something else.
 *
 * @aidlc-unit payment-request
 * @aidlc-story US-payment-request-confirmed-money
 * @aidlc-story US-payment-request-movement-ledger
 */
final class MoneyNotice
{
    /**
     * @param string $type Notice type ("Order" links to the order, "PaymentRequest").
     * @param string $id   Record the notice is about.
     * @param string $key  Language key; `:name` is replaced by the id.
     * @return void
     */
    public static function once(string $type, string $id, string $key): void
    {
        $content = $key . '::name__' . $id;
        try {
            // WHY once: gateways repeat their notifications for hours.
            if (!AdminNotice::where('type', $type)->where('type_id', $id)->where('content', $content)->exists()) {
                gp247_notice_add(type: $type, typeId: $id, content: $content);
            }
        } catch (\Throwable $e) {
            // The money is what matters: a notice that cannot be written never undoes it.
            gp247_report('[payment] notice for ' . $type . ' ' . $id . ' failed: ' . $e->getMessage());
        }
    }
}
