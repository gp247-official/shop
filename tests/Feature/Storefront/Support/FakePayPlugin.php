<?php

/**
 * A gateway plugin as the shop finds it: App\GP247\Plugins\<Key>\Controllers\FrontController
 * with processOrder(). Sends the shopper to a hosted page, or gives up when told to.
 */

namespace App\GP247\Plugins\ZzPayPlugin\Controllers;

use GP247\Shop\Controllers\ShopCartController;

class FrontController
{
    /** @var array<int, string> Orders the gateway was opened for. */
    public static array $opened = [];

    /** @var bool When true the gateway cannot be opened: the plugin gives the order up, as real ones do. */
    public static bool $down = false;

    public function processOrder()
    {
        if (self::$down) {
            return (new ShopCartController())->cancelOrder();
        }
        self::$opened[] = (string) session('orderID');

        return redirect()->away('https://pay.example.test/' . session('orderID'));
    }
}
