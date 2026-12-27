<?php

namespace GP247\Shop\Services;

use GP247\Shop\Models\ShopProductAttribute;

/**
 * Keeps the options of cart lines at today's surcharge.
 *
 * A line stores its options as "name__surcharge__slug", copied when it was added. That copy is
 * what every price is read from, and a cart can wait for weeks — so it is rebuilt from the
 * product whenever the cart or the checkout is read.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-LW-cart-option-price-current
 * @aidlc-adr storefront_attribute-price-integrity
 */
final class CartOptions
{
    /**
     * Update the options of the given lines in place, in one query for all of them. An option
     * the product no longer has is left as it is: the order is then refused with its reason.
     *
     * @param iterable<CartItem> $lines
     * @return bool Whether anything changed.
     */
    public static function refresh(iterable $lines): bool
    {
        $withOptions = [];
        foreach ($lines as $line) {
            if (self::of($line) !== []) {
                $withOptions[] = $line;
            }
        }
        if ($withOptions === []) {
            return false;
        }

        $current = [];
        $ids = array_values(array_unique(array_map(static fn (CartItem $line) => (string) $line->id, $withOptions)));
        foreach (ShopProductAttribute::whereIn('product_id', $ids)->get() as $row) {
            $slug = trim((string) $row->slug);
            $current[$row->product_id . '|' . $row->attribute_group_id . '|' . $row->name] = $row->name . '__' . $row->add_price . ($slug !== '' ? '__' . $slug : '');
        }

        $changed = false;
        foreach ($withOptions as $line) {
            $options = self::of($line);
            foreach ($options as $group => $option) {
                $now = $current[$line->id . '|' . $group . '|' . self::name($option)] ?? null;
                if ($now !== null && $now !== $option) {
                    $options[$group] = $now;
                    $changed = true;
                }
            }
            $line->options = $options;
        }

        return $changed;
    }

    /**
     * What makes two lines the same purchase: the product and the options picked, whatever they
     * cost at the time each was added.
     *
     * @param CartItem $line
     * @return string
     */
    public static function identity(CartItem $line): string
    {
        $names = array_map(self::name(...), self::of($line));
        ksort($names);

        return $line->id . '|' . $line->storeId . '|' . json_encode($names);
    }

    /**
     * @param CartItem $line
     * @return array<int|string, string>
     */
    private static function of(CartItem $line): array
    {
        $options = is_object($line->options) ? (array) $line->options : $line->options;

        return array_filter(is_array($options) ? $options : [], 'is_string');
    }

    private static function name(string $option): string
    {
        return explode('__', $option)[0];
    }
}
