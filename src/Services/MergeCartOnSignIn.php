<?php

namespace GP247\Shop\Services;

use GP247\Shop\Models\ShopCustomer;
use Illuminate\Auth\Events\Login;

/**
 * Brings back the saved cart, wishlist and compare list whichever way the customer signs in:
 * password, "remember me", sign-up, password reset, a social account.
 *
 * WHY a listener: only the password form used to do it. A customer coming back through "remember
 * me" saw an empty cart, and the first product added then replaced the saved one.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-LW-cart-kept-on-sign-in
 */
final class MergeCartOnSignIn
{
    /**
     * @param Login $event
     * @return void
     */
    public static function handle(Login $event): void
    {
        if ($event->guard !== 'customer' || !$event->user instanceof ShopCustomer || !request()->hasSession()) {
            return;
        }
        foreach (['default', 'compare', 'wishlist'] as $instance) {
            try {
                (new CartService())->instance($instance)->syncCartAfterLogin($event->user->getKey());
            } catch (\Throwable $e) {
                // A cart that cannot be read must never keep a customer out of their account.
                gp247_report('Cart merge on sign-in failed (' . $instance . '): ' . $e->getMessage());
            }
        }
    }
}
