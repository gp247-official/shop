<?php

namespace GP247\Shop\Controllers\Auth;


use GP247\Shop\Support\ShopLayoutPage;
use GP247\Front\Controllers\RootFrontController;
use Auth;
use Illuminate\Foundation\Auth\SendsPasswordResetEmails;
use Illuminate\Support\Facades\Password;

class ForgotPasswordController extends RootFrontController
{
    /*
    |--------------------------------------------------------------------------
    | Password Reset Controller
    |--------------------------------------------------------------------------
    |
    | This controller is responsible for handling password reset emails and
    | includes a trait which assists in sending these notifications from
    | your application to your users. Feel free to explore this trait.
    |
     */

    use SendsPasswordResetEmails;

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Send a reset link to the given user.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Http\JsonResponse
     */
    public function sendResetLinkEmail(\Illuminate\Http\Request $request)
    {
        $data = $request->all();
        $dataMapping['email'] = 'required|string|email';
        
        //Process captcha
        if (gp247_captcha_method() && in_array('forgot', gp247_captcha_page())) {
            $data['captcha_field'] = $data[gp247_captcha_method()->getField()] ?? '';
            $dataMapping['captcha_field'] = ['required', 'string', new \GP247\Core\Rules\CaptchaRule];
        }
        $validator = \Illuminate\Support\Facades\Validator::make($data, $dataMapping);
        if ($validator->fails()) {
            return redirect()->back()
                        ->withErrors($validator)
                        ->withInput();
        }

        // One answer whether or not the address has an account, given before the mail is sent, so
        // neither the text nor the time tells which addresses exist (US-CMP-account-probe-protection).
        $credentials = ['email' => (string) $request->input('email')];
        \GP247\Core\Support\AfterResponse::run(fn () => $this->broker()->sendResetLink($credentials));

        return back()->with('status', gp247_language_quickly(
            'customer.password_reset_sent',
            'If this address has an account, a link to reset the password is on its way.'
        ));
    }


    /**
     * Process front Form forgot password
     *
     * @param [type] ...$params
     * @return void
     */
    public function showLinkRequestFormProcessFront(...$params)
    {
        if (GP247_SEO_LANG) {
            $lang = $params[0] ?? '';
            gp247_lang_switch($lang);
        }
        return $this->_showLinkRequestForm();
    }

    /**
     * Form forgot password
     * @return [view]
     */
    private function _showLinkRequestForm()
    {
        if (customer()->user()) {
            return redirect(gp247_route_front('front.home'));
        }
        $viewCaptcha = gp247_captcha_processview('forgot', gp247_language_render('action.submit'));
        $subPath = 'auth.shop_forgot';
        $view = gp247_shop_process_view($this->GP247TemplatePath,$subPath);
        gp247_check_view($view);
        return view(
            $view,
            array(
                'title'       => gp247_language_render('customer.password_forgot'),
                'layout_page' => ShopLayoutPage::Auth->value,
                'viewCaptcha' => $viewCaptcha,
                'breadcrumbs' => [
                    ['url'    => '', 'title' => gp247_language_render('customer.password_forgot')],
                ],
            )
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
}
