<?php

namespace GP247\Shop\Controllers\Auth;


use GP247\Shop\Support\ShopLayoutPage;
use GP247\Front\Controllers\RootFrontController;
use Auth;
use Illuminate\Foundation\Auth\ResetsPasswords;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;

class ResetPasswordController extends RootFrontController
{
    /*
    |--------------------------------------------------------------------------
    | Password Reset Controller
    |--------------------------------------------------------------------------
    |
    | This controller is responsible for handling password reset requests
    | and uses a simple trait to include this behavior. You're free to
    | explore this trait and override any methods you wish to tweak.
    |
     */

    use ResetsPasswords;

    /**
     * Where to redirect users after resetting their password.
     *
     * @var string
     */
    // protected $redirectTo = '/home';
    protected $redirectTo = '/';

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct(); //
    }

    /**
     * Process front Form forgot password
     *
     * @param [type] ...$params
     * @return void
     */
    public function showResetFormProcessFront(...$params)
    {
        if (GP247_SEO_LANG) {
            $lang = $params[0] ?? '';
            $token = $params[1] ?? '';
            gp247_lang_switch($lang);
        } else {
            $token = $params[0] ?? '';
        }
        return $this->_showResetForm($token);
    }

    /**
     * Form reset password
     *
     * @param   Request  $request
     * @param   [string]   $token
     *
     * @return  [view]
     */
    private function _showResetForm($token = null)
    {
        if (customer()->user()) {
            return redirect(gp247_route_front('front.home'));
        }
        $subPath = 'auth.shop_reset';
        $view = gp247_shop_process_view($this->GP247TemplatePath,$subPath);
        gp247_check_view($view);
        return view(
            $view,
            [
                'title'       => gp247_language_render('customer.password_reset'),
                'token'       => $token,
                'layout_page' => ShopLayoutPage::Auth->value,
                'breadcrumbs' => [
                    ['url'    => '', 'title' => gp247_language_render('customer.password_reset')],
                ],
            ]
        );
    }

    /**
     * Get the guard to be used during authentication.
     *
     * @return \Illuminate\Contracts\Auth\StatefulGuard
     */
    protected function guard()
    {
        return Auth::guard('customer');
    }

    protected function broker()
    {
        return Password::broker('customer_password');
    }

    /**
     * Reset rules: the new password follows the customer password policy — the same rule
     * as sign-up and the API reset (Laravel's default rule would differ from both).
     *
     * @return array<string, mixed>
     *
     * @aidlc-unit storefront
     * @aidlc-story US-admin-shell-password-policy-single-source
     * @aidlc-adr admin-shell_password-policy-registry
     */
    protected function rules()
    {
        return [
            'token'    => 'required',
            'email'    => 'required|email',
            'password' => array_merge(gp247_customer_validate_password()['password'], ['confirmed']),
        ];
    }

    /**
     * Reset the password; sign the customer in only when the account is active.
     *
     * WHY: the trait signs in unconditionally, which let a locked customer (status 0)
     * back in through "forgot password".
     *
     * @param \GP247\Shop\Models\ShopCustomer $user
     * @param string                          $password
     * @return void
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-customer-locked-login-block, US-LW-password-change-revokes-api-sessions
     */
    protected function resetPassword($user, $password)
    {
        // Also revokes every API token of the customer (US-LW-password-change-revokes-api-sessions).
        app(\GP247\Shop\Services\CustomerAccountService::class)->resetPassword($user, $password);

        if ((int) $user->status === 1) {
            $this->guard()->login($user);
        }
    }

    /**
     * One answer for a wrong link and for an address without an account.
     *
     * @param Request $request
     * @param string  $response
     * @return mixed
     *
     * @aidlc-story US-CMP-account-probe-protection
     */
    protected function sendResetFailedResponse(Request $request, $response)
    {
        $message = trans(Password::INVALID_TOKEN);
        if ($request->wantsJson()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['email' => [$message]]);
        }

        return redirect()->back()->withInput($request->only('email'))->withErrors(['email' => $message]);
    }
}
