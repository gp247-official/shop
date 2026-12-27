<?php

namespace GP247\Shop\Front\Livewire\Concerns;

use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Services\CartItem;
use GP247\Shop\Services\CartService;
use GP247\Shop\Tracking\CommercePayload;

/**
 * Shared add-to-cart/wishlist/compare logic for storefront Livewire components.
 *
 * Extracted (modification 20260702T210000, ADR-015) so CartManager (cart page)
 * and ProductCard (product listings) apply the exact same validation instead
 * of each re-implementing it — including the MultiVendorPro store-resolution
 * branch that the legacy ShopCartController::addToCartAjax() endpoint had but
 * CartManager was missing.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-LW-004
 * @aidlc-adr ADR-015
 */
trait AddsProductToCart
{
    /**
     * Attempt to add a product to a cart instance, applying the same rules as
     * the legacy ShopCartController::addToCartAjax() endpoint it replaces.
     *
     * @param string $productId ShopProduct id (UUID — see GP247\Core\Models\UuidTrait).
     * @param string $instance 'default'|'wishlist'|'compare'
     * @param int|float $qty Client-supplied quantity; refused unless CartItem::isValidQuantity().
     * @param string|null $storeId Explicit store context; resolved when null.
     * @return array{status: string, message: ?string, url: ?string, count: ?int}
     *         status is one of: 'added', 'redirect', 'error'.
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-004
     * @aidlc-story US-LW-cart-qty-positive
     */
    protected function attemptAddToCart(string $productId, string $instance = 'default', int|float $qty = 1, ?string $storeId = null): array
    {
        // WHY here as well as in CartItem: $qty comes straight from a public Livewire
        // action, so refuse it before any lookup and answer with a translated message
        // instead of the exception text (RISK-SEC-cart-negative-quantity).
        if (!CartItem::isValidQuantity($qty)) {
            return $this->errorResult(gp247_language_render('cart.have_error'));
        }

        // WHY here: the name comes from the browser, and "cart" is the purchase cart too — it used
        // to skip the sale and option checks below. An unknown name has no list to go to.
        $instance = $instance === 'cart' ? 'default' : $instance;
        if (!in_array($instance, ['default', 'wishlist', 'compare'], true)) {
            return $this->errorResult(gp247_language_render('front.data_notfound'));
        }

        $resolvedStoreId = $storeId ?? $this->resolveCartStoreId($productId);

        $product = (new ShopProduct())->getDetail($productId, null, $resolvedStoreId);

        if (!$product) {
            return $this->errorResult(gp247_language_render('front.data_notfound'));
        }

        if ($instance === 'default') {
            // Products with mandatory attribute selection must go through the product page.
            if ($product->attributes->count() || $product->kind == GP247_PRODUCT_GROUP) {
                return ['status' => 'redirect', 'message' => null, 'url' => $product->getUrl(), 'count' => null];
            }

            if (!$product->allowSale()) {
                return $this->errorResult(
                    gp247_language_render('product.dont_allow_sale', ['sku' => $product->sku])
                );
            }
            if ($shortage = (new CartService())->stockShortage($product, $qty)) {
                return $this->errorResult($shortage);
            }
        }

        $cart = (new CartService())->instance($instance);

        // For wishlist/compare, prevent duplicate product entries.
        if ($instance !== 'default') {
            $existingIds = array_keys($cart->content()->groupBy('id')->toArray());
            if (in_array((string) $productId, $existingIds)) {
                return $this->errorResult(
                    gp247_language_render('cart.item_exist_in_cart', ['instance' => $instance])
                );
            }
        }

        $cart->add([
            'id' => $productId,
            'name' => $product->name,
            'qty' => $qty,
            'storeId' => $resolvedStoreId,
        ]);
        if ($instance === 'default') {
            $this->reportAddToCart($product, $qty);
        }

        return [
            'status' => 'added',
            'message' => gp247_language_render(
                'cart.add_to_cart_success',
                ['instance' => $instance === 'default' ? 'cart' : $instance]
            ),
            'url' => null,
            'count' => $cart->count(),
        ];
    }

    /**
     * Resolve the effective store id for a cart add, honouring MultiVendorPro:
     * a root-store shopper adds to the product's own vendor store rather than
     * the root store itself (ported from the legacy addToCartAjax() endpoint).
     *
     * @param string $productId
     * @return string
     */
    private function resolveCartStoreId(string $productId): string
    {
        $storeId = (string) config('app.storeId');

        // WHY the partner helper: Free (MultiVendor) and Pro (MultiVendorPro) both
        // resolve the vendor store (ADR multi-vendor_free-pro-split).
        if (gp247_store_check_multi_partner_installed() && config('app.storeId') == GP247_STORE_ID_ROOT) {
            $product = (new ShopProduct())->getDetail($productId);
            if ($product) {
                // WHY: 1-1 ownership — the product's owning store is its scalar store_id.
                $storeId = (string) $product->store_id;
            }
        }

        return $storeId;
    }

    /**
     * Build a standard error result array.
     *
     * @param string $message
     * @return array{status: string, message: ?string, url: ?string, count: ?int}
     */
    private function errorResult(string $message): array
    {
        return ['status' => 'error', 'message' => $message, 'url' => null, 'count' => null];
    }

    /**
     * Tell the page a product went into the cart (browser event `gp247-commerce`), for the
     * tracking layer of gp247/front if the page has one; no listener ⇒ nothing happens.
     * WHY never throw: the product is already in the cart, a reporting fault must not undo
     * the success message.
     *
     * @param ShopProduct $product
     * @param int|float   $qty
     * @return void
     *
     * @aidlc-story US-LW-commerce-tracking-events
     * @aidlc-adr tracking-consent_commerce-event-contract
     */
    private function reportAddToCart(ShopProduct $product, $qty): void
    {
        try {
            if (!\GP247\Shop\Events\CommerceEventOccurred::wanted('add_to_cart')) {
                return;
            }
            $this->dispatch('gp247-commerce', type: 'add_to_cart', payload: CommercePayload::forProduct($product, $qty));
        } catch (\Throwable $e) {
            if (function_exists('gp247_report')) {
                gp247_report('[commerce-event] add_to_cart not reported: ' . $e->getMessage());
            }
        }
    }
}
