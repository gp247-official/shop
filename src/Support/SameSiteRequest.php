<?php

namespace GP247\Shop\Support;

use Illuminate\Http\Request;

/**
 * Whether a request may change what belongs to the shopper (cart, lists, sign-in): a POST (the
 * "web" group checks its token), or a link followed on this very site. A picture or a link on
 * another site, a prefetch or a typed address changes nothing.
 *
 * WHY links still count: templates made for a site use plain links to the same addresses.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-LW-shopper-state-same-site
 * @aidlc-adr storefront_shopper-state-same-site
 */
final class SameSiteRequest
{
    /**
     * @param Request $request
     * @return bool
     */
    public static function mayChange(Request $request): bool
    {
        if (!$request->isMethodSafe()) {
            return true;
        }
        if (stripos((string) ($request->headers->get('Sec-Purpose') ?? $request->headers->get('Purpose')), 'prefetch') !== false) {
            return false;
        }
        $site = $request->headers->get('Sec-Fetch-Site');
        if ($site !== null) {
            return strtolower(trim($site)) === 'same-origin';
        }
        // Browsers before 2023 do not say where a request comes from: the page it left is asked instead.
        $from = parse_url((string) $request->headers->get('Referer'));

        return is_array($from) && isset($from['host'])
            && strcasecmp($from['host'] . (isset($from['port']) ? ':' . $from['port'] : ''), $request->getHttpHost()) === 0;
    }
}
