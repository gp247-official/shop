<?php

namespace GP247\Shop\Services;

use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use GP247\Shop\Models\ShopCart;
use GP247\Shop\Services\Cart\CartStore;
use GP247\Shop\Services\Cart\SessionCartStore;
use Carbon\Carbon;

class CartService
{
    const DEFAULT_INSTANCE = 'default';

    /**
     * Holds the current cart instance.
     *
     * @var string
     */
    private $instance;

    /**
     * Where the cart contents are kept (the session for the web).
     *
     * @var CartStore
     */
    private $store;

    /**
     * Cart constructor.
     *
     * @param CartStore|null $store Cart storage; defaults to the bound CartStore (the session).
     */
    public function __construct(?CartStore $store = null)
    {
        $this->store = $store ?? (app()->bound(CartStore::class) ? app(CartStore::class) : new SessionCartStore());
        $this->instance(self::DEFAULT_INSTANCE);
    }

    /**
     * Set the current cart instance.
     *
     * @param string|null $instance
     * @return \GP247\Shop\Services\CartService
     */
    public function instance($instance = null)
    {
        $instance = $instance ?: self::DEFAULT_INSTANCE;
        $instance = ($instance == 'cart') ? self::DEFAULT_INSTANCE : $instance;

        $this->instance = sprintf('%s.%s', 'cart', $instance);

        return $this;
    }

    /**
     * Get the current cart instance.
     *
     * @return string
     */
    public function currentInstance()
    {
        return str_replace('cart.', '', $this->instance);
    }

    /**
     * Add an item to the cart.
     *
     * @param array     $dataCart
     * @return \GP247\Shop\Services\CartItem
     */
    public function add(array $dataCart)
    {
        $cartItem = $this->createCartItem($dataCart);

        $content = $this->getContent();

        // The same product with the same options is one line, even when an option's surcharge
        // (part of the row id) changed since the first one was added.
        $same = $content->search(static fn (CartItem $line): bool => CartOptions::identity($line) === CartOptions::identity($cartItem));
        if ($same !== false) {
            $cartItem->rowId = $same;
        }

        if ($content->has($cartItem->rowId)) {
            $cartItem->qty = min(CartItem::MAX_QUANTITY, $cartItem->qty + $content->get($cartItem->rowId)->qty);
        }

        $content->put($cartItem->rowId, $cartItem);

        $this->store->put($this->instance, $content);

        if (customer()->user()) {
            $userId = customer()->user()->id;
            $this->_updateDatabase($userId);
        }

        return $cartItem;
    }

    /**
     * Update the cart item with the given rowId.
     *
     * @param string $rowId
     * @param mixed  $qty
     * @return \GP247\Shop\Services\CartItem
     * @throws \InvalidArgumentException When $qty is a fractional value and
     *         product_qty_decimal is disabled (ADR-016).
     */
    public function update($rowId, $qty)
    {
        $cartItem = $this->get($rowId);
        if (!$cartItem) {
            return;
        }

        if ($qty <= 0) {
            $this->remove($cartItem->rowId);
            return;
        }

        // WHY: setQuantity() enforces the product_qty_decimal rule (ADR-016) —
        // previously this assigned $qty directly, bypassing that guard and
        // letting the whole-number rule be bypassed via cart.update/checkout.prepare
        // (RISK-TECH-016 materialized).
        $cartItem->setQuantity($qty);

        $content = $this->getContent();
        $content->put($cartItem->rowId, $cartItem);

        $this->store->put($this->instance, $content);

        if (customer()->user()) {
            $userId = customer()->user()->id;
            $this->_updateDatabase($userId);
        }

        return $cartItem;
    }

    /**
     * Remove the cart item with the given rowId from the cart.
     *
     * @param string $rowId
     * @return void
     */
    public function remove($rowId)
    {
        $cartItem = $this->get($rowId);
        // WHY: another tab may have removed the line already; completing an order whose lines are
        // gone from the cart must not fail (US-LW-checkout-resume).
        if (!$cartItem) {
            return;
        }

        $content = $this->getContent();

        $content->pull($cartItem->rowId);

        $this->store->put($this->instance, $content);

        if (customer()->user()) {
            $userId = customer()->user()->id;
            $this->_updateDatabase($userId);
        }
    }

    /**
     * Message when the cart would hold more of a product than the shop can sell, or null. Same
     * stock rule as placing the order (ShopProduct::hasStockForOrder()).
     *
     * @param \GP247\Shop\Models\ShopProduct $product
     * @param int|float|string $qty Quantity added, or the new quantity of $rowId.
     * @param string|null $rowId Line being changed: its present quantity does not count.
     * @return string|null
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-cart-stock-notice
     */
    public function stockShortage(\GP247\Shop\Models\ShopProduct $product, $qty, ?string $rowId = null): ?string
    {
        // WHY every line of the product: options make separate lines, the stock is one.
        $held = $this->getContent()
            ->filter(static fn (CartItem $line): bool => (string) $line->id === (string) $product->id && (string) $line->rowId !== (string) $rowId)
            ->sum('qty');
        $wanted = (float) $qty + (float) $held;

        return (float) $qty <= 0 || $product->hasStockForOrder($wanted)
            ? null
            : gp247_language_render('cart.item_over_qty', ['sku' => $product->sku, 'qty' => $wanted]);
    }

    /**
     * Get a cart item from the cart by its rowId.
     *
     * @param string $rowId
     * @return \GP247\Shop\Services\CartItem
     */
    public function get($rowId)
    {
        $content = $this->getContent();

        if (!$content->has($rowId)) {
            return;
        }

        return $content->get($rowId);
    }

    /**
     * Destroy the current cart instance.
     *
     * @return void
     */
    public function destroy()
    {
        $this->store->forget($this->instance);
        if (customer()->user()) {
            $userId = customer()->user()->id;
            $this->_updateDatabase($userId);
        }
    }

    /**
     * Get the content of the cart.
     *
     * @return \Illuminate\Support\Collection
     */
    public function content()
    {
        $content = $this->getContent();

        // WHY: batch the existence/active check into 1 query instead of 1 per
        // item (N+1) — previously scaled linearly with cart size.
        $validIds = \GP247\Shop\Models\ShopProduct::whereIn('id', $content->pluck('id'))
            ->where('status', 1) //Active
            ->where('approve', 1) //Approve
            ->pluck('id')
            ->all();

        foreach ($content as $key => $item) {
            if (!in_array($item->id, $validIds)) {
                $this->remove($key);
            }
        }

        $content = $this->getContent();
        if (CartOptions::refresh($content)) {
            $this->store->put($this->instance, $content);
            if (customer()->user()) {
                $this->_updateDatabase(customer()->user()->id);
            }
        }

        return $content;
    }

    /**
     * Get items in cart group by storeId
     *
     * @return  [type]  [return description]
     */
    public function getItemsGroupByStore()
    {
        return $this->content()->groupBy('storeId');
    }

    /**
     * Get the number of items in the cart, as the cart page shows them: a line whose product
     * cannot be shown now (off sale, no text in this language, its store closed) stays in the cart
     * but is not counted.
     *
     * @return int|float
     *
     * @aidlc-story US-LW-cart-count-matches-page
     */
    public function count()
    {
        $content = $this->getContent();
        if ($content->isEmpty()) {
            return 0;
        }
        // WHY remembered for the request: a page prints this number in several places.
        app()->scopedIf('gp247.shop.cart_shown', static fn () => new \ArrayObject());
        $memory = app('gp247.shop.cart_shown');
        $key = gp247_get_locale() . '|' . $content->pluck('id')->unique()->sort()->implode(',');
        $shown = $memory[$key] ??= \GP247\Shop\Models\ShopProduct::shown($content->pluck('id')->all())->pluck('id')->flip();

        return $content->filter(static fn ($item): bool => $shown->has($item->id))->sum('qty');
    }

    /**
     * Search the cart content for a cart item matching the given search closure.
     *
     * @param \Closure $search
     * @return \Illuminate\Support\Collection
     */
    public function search(Closure $search)
    {
        $content = $this->getContent();

        return $content->filter($search);
    }

    /**
     * Associate the cart item with the given rowId with the given model.
     *
     * @param string $rowId
     * @param mixed  $model
     * @return void
     */
    public function associate($rowId, $model)
    {
        if (is_string($model) && !class_exists($model)) {
            throw new \Exception("The supplied model {$model} does not exist.");
        }

        $cartItem = $this->get($rowId);
        if (!$cartItem) {
            return;
        }

        $cartItem->associate($model);

        $content = $this->getContent();

        $content->put($cartItem->rowId, $cartItem);

        $this->store->put($this->instance, $content);
    }

    /**
     * Store an the current instance of the cart.
     *
     * @param mixed $identifier
     * @return void
     */
    public function saveDatabase($identifier)
    {
        $content = $this->getContent();
        $currentInstance = $this->currentInstance();

        if ($this->storedCartWithIdentifierExists($identifier, $currentInstance)) {
            throw new \Exception("A cart with identifier {$identifier}_{$currentInstance} was already stored.");
        }

        $storeId = config('app.storeId');

        ShopCart::insert(
            [
                'identifier' => $identifier,
                'instance' => $currentInstance,
                'content' => $content->toJson(),
                'store_id' => $storeId,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]
        );
    }

    /**
     * Restore the cart with the given identifier.
     *
     * @param mixed $identifier
     * @return void
     */
    public function removeDatabase($identifier)
    {
        $currentInstance = $this->currentInstance();
        return ShopCart::where([
                ['identifier', '=', (string)$identifier],
                ['instance', '=', (string)$currentInstance],
                ['store_id', '=', (string)config('app.storeId')]
            ])->delete();
    }

    /**
     * Magic method.
     *
     * @param string $attribute
     * @return float|null
     */
    public function __get($attribute)
    {
        return null;
    }

    /**
     * Get the carts content, if there is no cart content set yet, return a new empty Collection
     *
     * @return \Illuminate\Support\Collection
     */
    protected function getContent()
    {
        $content = $this->store->has($this->instance)
        ? $this->store->get($this->instance)
        : new Collection;

        // WHY: stale/legacy session payloads may hold a plain array instead of
        // a Collection (e.g. leftover sessions from before this format), which
        // breaks Collection-only calls like sum()/put()/has() downstream.
        if (!$content instanceof Collection) {
            $content = collect($content);
        }

        // WHY: when config('session.serialization') is "json", Laravel decodes
        // the whole session payload via json_decode(..., true), so a Collection
        // of CartItem objects comes back as nested plain arrays and loses its
        // class. Rehydrate each entry back into a CartItem so downstream code
        // (e.g. $item->id) keeps working regardless of the serialization mode.
        return $content->map(function ($item) {
            return CartItem::hydrate($item);
        });
    }

    /**
     * Create a new CartItem from the supplied attributes.
     *
     * @param array     $dataCart
     * @return \GP247\Shop\Services\CartItem
     */
    private function createCartItem($dataCart)
    {
        $cartItem = CartItem::fromArray($dataCart);
        $cartItem->setQuantity($dataCart['qty']);

        return $cartItem;
    }

    /**
     * @param $identifier
     * @param $instance
     * @return bool
     */
    private function storedCartWithIdentifierExists($identifier, $instance)
    {
        return (new ShopCart)
            ->where('identifier', $identifier)
            ->where('instance', $instance)
            ->where('store_id', config('app.storeId'))
            ->exists();
    }

    /*
    Get list Cart
    */
    public static function getListCart($instance = self::DEFAULT_INSTANCE)
    {
        $cart = (new CartService)->instance($instance);
        $content = $cart->content();
        $arrCart['count'] = 0;
        $arrCart['items'] = [];
        if ($content->isNotEmpty()) {

            // WHY: batch-fetch products into a keyed map instead of 1
            // ShopProduct::find() per item (N+1) — previously scaled linearly
            // with cart size.
            $products = \GP247\Shop\Models\ShopProduct::shown($content->pluck('id')->all())
                ->get()
                ->keyBy('id');
            // The same number as count(), from the products just read.
            $arrCart['count'] = $content->filter(static fn ($item): bool => $products->has($item->id))->sum('qty');

            foreach ($content as $key => $item) {
                $product = $products->get($item->id);
                if ($product) {
                    $arrCart['items'][] = [
                        'id'        => $item->id,
                        'rowId'     => $item->rowId,
                        'name'      => $product->getName(),
                        'qty'       => $item->qty,
                        'image'     => gp247_file($product->getThumb()),
                        'price'     => $product->getFinalPrice(),
                        'showPrice' => $product->showPrice(),
                        'url'       => $product->getUrl(),
                        'storeId'   => $item->storeId,
                    ];
                }
            }
        }

        return $arrCart;
    }

    /**
     * Update database cart
     *
     * @param [type] $identifier
     * @return void
     */
    private function _updateDatabase($identifier)
    {
        // WHY: delete-then-insert was not atomic — a concurrent request for
        // the same identifier/instance could interleave between the two
        // statements (shop_shoppingcart has no unique constraint backing
        // this pair). Wrapping in a transaction closes most of that window.
        DB::connection(GP247_DB_CONNECTION)->transaction(function () use ($identifier) {
            $this->removeDatabase($identifier);
            $this->saveDatabase($identifier);
        });
    }

    /**
     * Report a cart line dropped while restoring a stored cart because its quantity
     * breaks the cart quantity rule (likely written before that rule existed, or
     * tampered with).
     *
     * @param mixed $identifier Customer id the stored cart belongs to.
     * @param mixed $productId
     * @param mixed $qty
     * @return void
     *
     * @aidlc-unit compat-foundation
     * @aidlc-story US-LW-cart-qty-positive
     */
    private function reportDroppedLine($identifier, $productId, $qty): void
    {
        gp247_report('[cart] dropped a line with an invalid quantity while restoring the cart of customer '
            . $identifier . ': product ' . $productId . ', qty ' . json_encode($qty));
    }

    /**
     * Merge the saved cart of a customer with the cart of this session. Runs on every sign-in
     * (listener MergeCartOnSignIn); a second call in the same request does nothing, so a site or
     * plugin that still calls it after signing the customer in never doubles the quantities.
     *
     * @param int $userId User ID after login
     * @return void
     *
     * @aidlc-story US-LW-cart-kept-on-sign-in
     */
    public function syncCartAfterLogin($userId)
    {
        if ($this->store instanceof SessionCartStore) {
            $done = 'gp247.cart_merged.' . $this->currentInstance() . '.' . $userId;
            if (request()->attributes->get($done)) {
                return;
            }
            request()->attributes->set($done, true);
        }

        // Get cart data from database
        $dbCart = ShopCart::where('identifier', $userId)
            ->where('instance', $this->currentInstance())
            ->where('store_id', config('app.storeId'))
            ->first();

        if ($dbCart) {
            // If user has cart in database, merge with current session cart
            $dbContent = collect(json_decode($dbCart->content, true));
            $sessionContent = $this->getContent();

            // WHY: batch-fetch active/approved products for both carts in 1
            // query instead of 1 per item across 2 loops (N+1) — previously
            // scaled linearly with combined cart size.
            $validIds = \GP247\Shop\Models\ShopProduct::whereIn(
                'id',
                $dbContent->pluck('id')->merge($sessionContent->pluck('id'))->unique()
            )
                ->where('status', 1)
                ->where('approve', 1)
                ->pluck('id')
                ->all();

            // Merge products from both carts
            $mergedContent = new Collection();

            // WHY skip instead of setQuantity() throwing: a cart stored before the
            // positive-quantity rule may hold a line it now refuses, and that must
            // not break the customer's login (RISK-SEC-cart-negative-quantity).
            // Add items from database cart
            foreach ($dbContent as $item) {
                if (in_array($item['id'], $validIds)) {
                    if (!CartItem::isValidQuantity($item['qty'] ?? null)) {
                        $this->reportDroppedLine($userId, $item['id'], $item['qty'] ?? null);
                        continue;
                    }
                    $cartItem = CartItem::fromArray($item);
                    $cartItem->setQuantity($item['qty']);
                    $mergedContent->put($cartItem->rowId, $cartItem);
                }
            }

            // Add or update items from session cart
            foreach ($sessionContent as $item) {
                if (!in_array($item->id, $validIds)) {
                    continue;
                }
                if (!CartItem::isValidQuantity($item->qty)) {
                    $this->reportDroppedLine($userId, $item->id, $item->qty);
                    continue;
                }
                if ($mergedContent->has($item->rowId)) {
                    // If item exists in both carts, add quantities
                    $existing = $mergedContent->get($item->rowId);
                    $existing->setQuantity(min(CartItem::MAX_QUANTITY, $existing->qty + $item->qty));
                } else {
                    $mergedContent->put($item->rowId, $item);
                }
            }

            // Update session with merged content
            $this->store->put($this->instance, $mergedContent);
            
            // Update database
            $this->_updateDatabase($userId);
        } else {
            // If no database cart, just save current session cart
            $this->_updateDatabase($userId);
        }
    }
}
