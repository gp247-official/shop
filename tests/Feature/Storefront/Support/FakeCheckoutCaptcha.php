<?php

namespace GP247\Shop\Tests\Feature\Storefront\Support;

/**
 * Stand-in captcha plugin: the surface the core captcha helpers call, with a fixed right answer.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-storefront-checkout-captcha
 */
class FakeCheckoutCaptcha
{
    public const CONFIG_KEY = 'ZzCheckoutCaptcha';

    public const FIELD = 'zz_captcha_answer';

    /** @var string */
    public $configKey = self::CONFIG_KEY;

    /** @var string View namespace of the widget. */
    public $appPath = 'zz-checkout-captcha';

    public function getField(): string
    {
        return self::FIELD;
    }

    public function validate($value): bool
    {
        if ($value === 'down') {
            throw new \RuntimeException('the captcha service does not answer');
        }

        return $value === 'right';
    }

    public function msgError(): string
    {
        return 'ZZ captcha is wrong';
    }
}
