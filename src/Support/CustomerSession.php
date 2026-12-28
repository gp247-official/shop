<?php

namespace GP247\Shop\Support;

use GP247\Shop\Services\Checkout\OrderResult;
use GP247\Shop\Services\Checkout\SessionCheckoutState;
use GP247\Shop\Shipping\RateService;
use GP247\Shop\Shipping\ShippingCheckout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Ends the session of a customer who signs out. The admin area shares the web session: when
 * somebody else is signed in there too (an administrator trying the shop), only what belongs to
 * the customer goes; otherwise the whole session does.
 *
 * A plugin keeping something about the customer in the session adds its key to
 * `gp247-config.shop.customer_session_keys`.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-LW-shopper-state-same-site
 * @aidlc-adr storefront_shopper-state-same-site
 */
final class CustomerSession
{
    private const KEYS = [
        'customer', 'cart', 'shippingAddress', 'address_process', 'gp247_checkout_captcha_passed', 'orderPurchaseWaiting',
        'gp247_commerce_events', 'url.intended',
        // The customer's own mark of a passed second step (MFA plugin); the administrator's one stays.
        'mfa_verified.customer',
        OrderResult::SESSION_KEY, ShippingCheckout::SESSION_RATE, ShippingCheckout::SESSION_REQUEST, RateService::SESSION_QUOTES,
    ];

    /**
     * Call after the customer guard signed out.
     *
     * @param Request $request
     * @return void
     */
    public static function end(Request $request): void
    {
        $session = $request->session();
        if (!self::somebodyElseSignedIn()) {
            $session->invalidate();

            return;
        }
        (new SessionCheckoutState)->clear();
        $session->forget(array_merge(self::KEYS, array_filter((array) config('gp247-config.shop.customer_session_keys', []), 'is_string')));
        // A new id, but the same form token: the admin pages open in other tabs keep working.
        $session->migrate(true);
    }

    /**
     * @return bool Whether a session account of another guard (admin area, vendor) is signed in.
     */
    private static function somebodyElseSignedIn(): bool
    {
        foreach ((array) config('auth.guards', []) as $name => $guard) {
            if (($guard['driver'] ?? '') !== 'session' || $name === 'customer' || $name === 'web') {
                continue;
            }
            try {
                if (Auth::guard($name)->check()) {
                    return true;
                }
            } catch (\Throwable $e) {
                // A guard left by a removed plugin: nobody is signed in with it.
                continue;
            }
        }

        return false;
    }
}
