<?php

namespace GP247\Shop\Models\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * A country nobody chose is stored as "no country".
 *
 * WHY said explicitly: the columns were created with the default 'VN', which the database
 * fills in when an insert leaves the column out — orders and customers of a shop that does not
 * ask for the country then all came from Vietnam.
 *
 * @aidlc-unit shop-address
 * @aidlc-story US-shop-address-structured-meta
 */
final class CountryDefault
{
    /**
     * @param Model $model Row about to be inserted.
     * @return void
     */
    public static function none(Model $model): void
    {
        if (trim((string) $model->getAttribute('country')) === '') {
            $model->setAttribute('country', null);
        }
    }
}
