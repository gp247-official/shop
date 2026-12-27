{{--
    Captcha before the order is placed. Shown when the confirm step of the template has no
    captcha, or when the answer was missing or wrong. The order itself is already in the session.

    Variables: $viewCaptcha, $failed

    @aidlc-unit storefront
    @aidlc-story US-storefront-checkout-captcha
--}}
@extends($GP247TemplatePath.'.layout')

@section('block_main_content_center')
<div class="lg:col-span-12 w-full card p-8 max-w-md mx-auto">
    <h1 class="section-title mb-6 text-center">{{ gp247_language_render('checkout.page_title') }}</h1>

    <p class="text-sm mb-4 {{ $failed ? 'text-red-600' : 'text-ink-700' }}" data-testid="checkout-captcha-text">
        {{ gp247_language_quickly('checkout.captcha_needed', 'Please confirm that you are not a robot, then place your order.') }}
    </p>

    <form method="POST" action="{{ gp247_route_front('order.add') }}" class="space-y-4">
        @csrf
        {!! $viewCaptcha ?? '' !!}
        <div class="flex justify-between">
            <a href="{{ gp247_route_front('checkout') }}" class="btn-ghost">&lsaquo; {{ gp247_language_quickly('action.back', 'Back') }}</a>
            <button type="submit" class="btn-primary" data-testid="checkout-captcha-submit">
                {!! gp247_language_quickly('checkout.place_order', 'Place order') !!}
            </button>
        </div>
    </form>
</div>
@endsection
