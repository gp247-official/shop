<?php

namespace GP247\Shop\Controllers\Auth;


use GP247\Shop\Support\CustomerSession;
use GP247\Shop\Support\SameSiteRequest;
use GP247\Shop\Support\ShopLayoutPage;
use GP247\Front\Controllers\RootFrontController;
use GP247\Core\Models\AdminCountry;
use GP247\Core\Support\LoginThrottle;
use GP247\Shop\Models\ShopCustomer;
use Illuminate\Foundation\Auth\AuthenticatesUsers;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;


class LoginController extends RootFrontController
{
    /*
    |--------------------------------------------------------------------------
    | Login Controller
    |--------------------------------------------------------------------------
    |
    | This controller handles authenticating users for the application and
    | redirecting them to your home screen. The controller uses a trait
    | to conveniently provide its functionality to your applications.
    |
     */

    use AuthenticatesUsers;

    /** @var int|null Seconds until the next attempt, when the limit is reached. */
    private ?int $retryAfter = null;

    /**
     * Where to redirect users after login.
     *
     * @var string
     */
    // protected $redirectTo = '/';
    protected function redirectTo()
    {
        return gp247_route_front('customer.index');
    }
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    protected function validateLogin(Request $request)
    {
        $messages = [
            'email.email'       => gp247_language_render('validation.email', ['attribute'=> gp247_language_render('customer.email')]),
            'email.required'    => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('customer.email')]),
            'password.required' => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('customer.password')]),
            ];
        $validator = Validator::make($request->all(), [
            'email'    => 'required|string|email',
            'password' => 'required|string',
        ], $messages);
        $validator->validate();
    }

    /**
     * Sign-in attempts are counted per account and per IP on the counters of the API login
     * (LoginThrottle), so trying one password on many addresses stops too.
     *
     * @param Request $request
     * @return bool
     *
     * @aidlc-story US-CMP-account-probe-protection
     */
    protected function hasTooManyLoginAttempts(Request $request)
    {
        $this->retryAfter = LoginThrottle::hit($request, 'customer', $this->loginSubject($request));

        return $this->retryAfter !== null;
    }

    /**
     * The attempt was already counted before the password was checked.
     *
     * @param Request $request
     * @return void
     */
    protected function incrementLoginAttempts(Request $request)
    {
    }

    /**
     * @param Request $request
     * @return void
     */
    protected function clearLoginAttempts(Request $request)
    {
        LoginThrottle::succeeded($request, 'customer', $this->loginSubject($request));
    }

    /**
     * LoginThrottle has already written the refused sign-in to the log.
     *
     * @param Request $request
     * @return void
     */
    protected function fireLockoutEvent(Request $request)
    {
    }

    /**
     * @param Request $request
     * @return never
     * @throws ValidationException
     */
    protected function sendLockoutResponse(Request $request)
    {
        throw ValidationException::withMessages([
            $this->username() => [trans('auth.throttle', ['seconds' => $this->retryAfter, 'minutes' => ceil($this->retryAfter / 60)])],
        ])->status(429);
    }

    /**
     * @param Request $request
     * @return string
     */
    private function loginSubject(Request $request): string
    {
        $email = (string) $request->input('email');

        return LoginThrottle::subject(ShopCustomer::where('email', $email)->value('id'), $email);
    }

    /**
     * Credentials used for the login attempt: only active customers (status 1).
     *
     * WHY: a locked customer gets the same "credentials do not match" answer as a
     * wrong password, so the form does not reveal which accounts exist or are locked.
     *
     * @param Request $request
     * @return array
     *
     * @aidlc-unit storefront
     * @aidlc-story US-LW-customer-locked-login-block
     */
    protected function credentials(Request $request)
    {
        return array_merge($request->only($this->username(), 'password'), ['status' => 1]);
    }

    /**
     * Process front form login
     *
     * @param [type] ...$params
     * @return void
     */
    public function showLoginFormProcessFront(...$params)
    {
        if (GP247_SEO_LANG) {
            $lang = $params[0] ?? '';
            gp247_lang_switch($lang);
        }
        return $this->_showLoginForm();
    }


    /**
     * Form login
     *
     * @return  [type]  [return description]
     */
    private function _showLoginForm()
    {
        if (customer()->user()) {
            return redirect(gp247_route_front('front.home'));
        }
        $subPath = 'auth.shop_login';
        $view = gp247_shop_process_view($this->GP247TemplatePath,$subPath);
        gp247_check_view($view);
        return view(
            $view,
            array(
                'title'       => gp247_language_render('customer.login_title'),
                'countries'   => AdminCountry::getCodeAll(),
                'layout_page' => ShopLayoutPage::Auth->value,
                'breadcrumbs' => [
                    ['url'    => '', 'title' => gp247_language_render('customer.login_title')],
                ],
            )
        );
    }


    public function logout(Request $request)
    {
        if (!SameSiteRequest::mayChange($request)) {
            return redirect(gp247_route_front('customer.index'));
        }
        $this->guard()->logout();

        CustomerSession::end($request);

        return $this->loggedOut($request) ?: redirect(gp247_route_front('customer.login'));
    }

    protected function authenticated(Request $request, $user)
    {
        if (customer()->user()) {
            session(['customer' => customer()->user()->toJson()]);
            // The carts are merged by MergeCartOnSignIn, for every way of signing in.
        } else {
            session(['customer' => []]);
        }
    }

    
    /**
     * Get the login username to be used by the controller.
     *
     * @return string
     */
    protected function username()
    {
        return 'email';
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
}
