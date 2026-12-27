<?php

namespace GP247\Shop\Exceptions;

/**
 * The shop refuses to take these goods from stock. The message is written for the reader of
 * the screen; the caller's transaction must be rolled back.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-order-stock-parity
 */
class OutOfStockException extends \RuntimeException
{
}
