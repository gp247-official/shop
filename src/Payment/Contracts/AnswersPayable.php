<?php

namespace GP247\Shop\Payment\Contracts;

use GP247\Shop\Payment\Models\PaymentRequest;

/**
 * Optional hook for the owner of a money-IN purpose: whether the thing being paid for still
 * needs this money. Asked when a payment link is issued, opened and used, so a link does not
 * outlive the order (invoice, booking…) it was made for. Money a gateway has already taken is
 * recorded whatever the answer.
 *
 * @aidlc-unit payment-request
 * @aidlc-story US-payment-request-public-pay-page
 * @aidlc-adr payment-request_generic-money-request
 */
interface AnswersPayable
{
    /**
     * @param PaymentRequest $request
     * @return string|null Reason (for logs) why it takes no more money, null when it still does.
     */
    public function whyNotPayable(PaymentRequest $request): ?string;
}
