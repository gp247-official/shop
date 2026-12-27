{{--
    S07 — Order success screen — no demo source in ecommerce-template/ (its
    checkout.html only toggles an inline "thank you" state, no dedicated
    page); designed fresh in the shared GP247Front visual language.

    Variables: $title, $orderResult (OrderResult: ->order, ->state, ->canPay), $orderInfo.
    A template that only prints session('orderID') keeps working.

    @aidlc-unit frontend-template-dev
    @aidlc-story US-TPL-009
    @aidlc-story US-LW-order-result-page
    @aidlc-adr ADR-014
--}}
@extends($GP247TemplatePath.'.layout')

@section('block_main_content_center')
@php
    // paid | confirming | unpaid | canceled | offline (GP247\Shop\Services\Checkout\OrderResult)
    $state = $orderResult->state;
    $order = $orderResult->order;
    $waiting = in_array($state, ['unpaid', 'confirming'], true);
@endphp
<div class="lg:col-span-12 w-full max-w-xl mx-auto text-center py-10" data-testid="storefront-order-result" data-state="{{ $state }}">
    <div class="w-20 h-20 mx-auto rounded-full {{ $waiting || $state === 'canceled' ? 'bg-ink-50' : 'bg-emerald-50' }} flex items-center justify-center mb-6">
        @if ($state === 'canceled')
            <svg class="w-10 h-10 text-ink-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 6l12 12M18 6L6 18"/></svg>
        @elseif ($waiting)
            <svg class="w-10 h-10 text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 3"/></svg>
        @else
            <svg class="w-10 h-10 text-emerald-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 13l4 4L19 7"/></svg>
        @endif
    </div>
    <h1 class="section-title mb-3">{{ $title }}</h1>
    <p class="text-ink-600 mb-2">
        @if ($state === 'unpaid')
            {{ gp247_language_quickly('checkout.unpaid_msg', 'Your order is saved but no payment was received.') }}
        @elseif ($state === 'confirming')
            {{ gp247_language_quickly('checkout.confirming_msg', 'Thank you! We are waiting for the payment to be confirmed.') }}
        @elseif ($state === 'canceled')
            {{ gp247_language_quickly('checkout.canceled_msg', 'This order was cancelled. Nothing more is to be paid.') }}
        @else
            {{ gp247_language_render('checkout.order_success_msg') }}
        @endif
    </p>
    <p class="text-ink-500 mb-2">{{ gp247_language_render('checkout.order_success_order_info', ['order_id' => $order->id]) }}</p>
    <p class="text-ink-900 font-semibold mb-8" data-testid="storefront-order-result-total">
        {{ gp247_language_render('order.totals.total') }}: {{ gp247_currency_render_symbol($order->total, $order->currency) }}
    </p>
    @if ($orderResult->canPay)
        <form method="POST" action="{{ gp247_route_front('order.pay') }}" class="mb-4">
            @csrf
            <button type="submit" class="btn-primary" data-testid="storefront-order-result-pay">{{ gp247_language_quickly('checkout.pay_now', 'Pay now') }}</button>
        </form>
    @endif
    <a href="{{ gp247_route_front('front.home') }}" class="{{ $orderResult->canPay ? 'text-brand-600 font-medium' : 'btn-primary' }}">
        {{ gp247_language_quickly('action.continue_shopping', 'Continue shopping') }}
    </a>
</div>
@endsection

@push('styles')
@endpush

@push('scripts')
@endpush
