<?php

namespace GP247\Shop\Middleware;

use Closure;

class EmailIsVerifiedMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @param  string|null  $redirectToRoute
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse|null
     */
    public function handle($request, Closure $next, $redirectToRoute = null)
    {
        if (gp247_config('customer_verify')) {
            $arrExclude = [
                'customer.verify',
                'customer.verify_resend',
                'customer.verify_process',
                'customer.logout',
            ];
            if (customer()->user() && customer()->user()->hasVerifiedEmail()) {
                if (!in_array($request->route()->getName(), $arrExclude)) {
                    return redirect()->guest(gp247_route_front('customer.verify'));
                }
            } else {
                // Nothing left to verify: the notice pages lead to the account. Signing out and the
                // link of the mail go through — the link also works without a session.
                if (in_array($request->route()->getName(), ['customer.verify', 'customer.verify_resend'], true)) {
                    return redirect(gp247_route_front('customer.index'));
                }
            }
        }

        return $next($request);
    }
}
