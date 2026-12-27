<?php

namespace GP247\Shop\Support;

use Illuminate\Http\Request;

/**
 * Pages a shopper needs to finish a payment already under way while the store is in maintenance:
 * the payment link, the result of the order, and the pages the gateway sends them back to.
 *
 * Registered in `gp247-config.front.maintenance_open_routes` (gp247/front).
 *
 * @aidlc-unit seo
 * @aidlc-story US-SEO-maintenance-payment-open
 */
final class PaymentDuringMaintenance
{
    /**
     * @param Request $request
     * @return bool
     */
    public static function allows(Request $request): bool
    {
        if ($request->routeIs('payment_request.*', 'order.success', 'order.pay')) {
            return true;
        }
        // WHY by plugin, not by route name: every gateway names its return pages differently.
        $controller = (string) $request->route()?->getControllerClass();
        if (preg_match('/^App\\\\GP247\\\\Plugins\\\\([^\\\\]+)\\\\Controllers\\\\/', $controller, $m) !== 1) {
            return false;
        }

        return array_key_exists($m[1], gp247_extension_get_via_code(code: 'payment'));
    }
}
