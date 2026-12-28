<?php

namespace GP247\Shop\Tests\Feature\Storefront;

use GP247\Shop\Models\ShopCustomer;
use GP247\Shop\Tests\Feature\Compat\Support\ApiFixtures;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

/**
 * The forms of the customer account do not tell who has an account, stop repeated attempts,
 * and a changed password signs every other browser out.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-CMP-account-probe-protection, US-CMP-password-change-ends-sessions, US-LW-email-verify-signed-link, US-CMP-api-customer-profile
 * @aidlc-adr compat-foundation_password-session-mark
 */
class CustomerAccountProtectionTest extends TestCase
{
    use DatabaseTransactions;
    use ApiFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
    }

    private function resets(string $email): int
    {
        return DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'shop_password_resets')->where('email', $email)->count();
    }

    /** The next requests come from a browser of their own. */
    private function anotherBrowser(): void
    {
        $this->app['session']->flush();
        Auth::forgetGuards();
        Auth::guard('customer')->forgetUser();
    }

    public function test_forgot_password_answers_the_same_for_a_known_and_an_unknown_address(): void
    {
        $customer = $this->makeCustomer();
        $url = gp247_route_front('customer.password_email');

        $known = $this->from('/x')->post($url, ['email' => $customer->email])->assertRedirect('/x')->assertSessionHasNoErrors();
        $text = session('status');
        $unknown = $this->from('/x')->post($url, ['email' => 'zz-nobody@example.test'])->assertRedirect('/x')->assertSessionHasNoErrors();

        $this->assertNotEmpty($text);
        $this->assertSame($text, session('status'));
        $this->assertSame($known->getStatusCode(), $unknown->getStatusCode());
        $this->assertSame(1, $this->resets($customer->email), 'the owner still gets a link');
        $this->assertSame(0, $this->resets('zz-nobody@example.test'));
    }

    public function test_a_second_reset_mail_waits_a_minute(): void
    {
        $customer = $this->makeCustomer();
        $url = gp247_route_front('customer.password_email');
        $this->post($url, ['email' => $customer->email]);
        $first = DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'shop_password_resets')->where('email', $customer->email)->value('token');

        $this->post($url, ['email' => $customer->email])->assertSessionHasNoErrors();

        $this->assertSame($first, DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'shop_password_resets')->where('email', $customer->email)->value('token'));
    }

    public function test_reset_answers_the_same_for_a_wrong_link_and_an_unknown_address(): void
    {
        $customer = $this->makeCustomer();
        $url = gp247_route_front('customer.password_request');
        $data = ['token' => 'wrong', 'password' => 'New#Secret456', 'password_confirmation' => 'New#Secret456'];

        $this->post($url, $data + ['email' => $customer->email])->assertSessionHasErrors('email');
        $known = session('errors')->first('email');
        $this->post($url, $data + ['email' => 'zz-nobody@example.test'])->assertSessionHasErrors('email');

        $this->assertSame($known, session('errors')->first('email'));
    }

    /** @return array<string, array{0: string}> */
    public static function limitedForms(): array
    {
        return ['sign-up' => ['customer.postRegister'], 'forgot' => ['customer.password_email'], 'reset' => ['customer.password_request']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('limitedForms')]
    public function test_the_sixth_request_of_a_minute_is_stopped_and_other_forms_still_work(string $route): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->from('/x')->post(gp247_route_front($route), ['email' => 'not-an-address']);
        }
        $this->from('/x')->post(gp247_route_front($route), ['email' => 'not-an-address'])->assertRedirect('/x')->assertSessionHasErrors('email');
        $stopped = session('errors')->first('email');

        $other = $route === 'customer.password_email' ? 'customer.password_request' : 'customer.password_email';
        $this->from('/x')->post(gp247_route_front($other), ['email' => 'not-an-address'])->assertSessionHasErrors('email');

        $this->assertStringContainsString('Too many', $stopped);
        $this->assertStringNotContainsString('Too many', session('errors')->first('email'));
    }

    public function test_one_password_tried_on_many_addresses_is_stopped_per_ip(): void
    {
        config(['gp247-config.login_throttle.ip' => '3,1']);
        for ($i = 0; $i < 3; $i++) {
            $this->post(gp247_route_front('customer.postLogin'), ['email' => "zz-$i@example.test", 'password' => 'Secret#123']);
        }
        $customer = $this->makeCustomer();

        $this->post(gp247_route_front('customer.postLogin'), ['email' => $customer->email, 'password' => 'Secret#123']);

        $this->assertFalse(Auth::guard('customer')->check());
    }

    public function test_sign_up_says_taken_only_when_everything_else_is_right(): void
    {
        $this->useMinimalCustomerForm();
        $taken = $this->makeCustomer()->email;
        $url = gp247_route_front('customer.postRegister');

        $this->post($url, ['email' => $taken])->assertSessionHasErrors('first_name');
        $this->assertFalse(session('errors')->has('email'), 'an incomplete form does not tell');

        $this->post($url, ['first_name' => 'ZZ', 'address1' => '1 ZZ street', 'email' => $taken, 'password' => 'Secret#123', 'password_confirmation' => 'Secret#123'])
            ->assertSessionHasErrors('email');
        $this->assertSame(1, ShopCustomer::where('email', $taken)->count());
    }

    public function test_a_changed_password_signs_the_other_browser_out_and_keeps_this_one(): void
    {
        $customer = $this->makeCustomer();
        $this->post(gp247_route_front('customer.postLogin'), ['email' => $customer->email, 'password' => 'Secret#123']);
        $this->assertTrue(Auth::guard('customer')->check());
        $other = $this->app['session']->all();
        $remember = $customer->fresh()->remember_token;

        $this->post(gp247_route_front('customer.post_change_password'),
            ['password_old' => 'Secret#123', 'password' => 'New#Secret456', 'password_confirmation' => 'New#Secret456'])->assertSessionHasNoErrors();
        $this->get(gp247_route_front('customer.index'))->assertOk();

        $this->assertNotSame($remember, $customer->fresh()->remember_token, 'remembered browsers are forgotten');
        $this->anotherBrowser();
        $this->withSession($other)->get(gp247_route_front('customer.index'))->assertRedirect(gp247_route_front('customer.login'));
        $this->assertFalse(Auth::guard('customer')->check());
    }

    public function test_a_session_from_before_the_update_stays_open(): void
    {
        $this->actingAs($this->makeCustomer(), 'customer');

        $this->get(gp247_route_front('customer.index'))->assertOk();
        $this->get(gp247_route_front('customer.index'))->assertOk();
    }

    public function test_a_password_changed_by_the_shop_kills_the_reset_link(): void
    {
        $customer = $this->makeCustomer();
        Password::broker('customer_password')->createToken($customer);
        $this->assertSame(1, $this->resets($customer->email));

        $customer->update(['password' => gp247_password_hash('New#Secret456')]);

        $this->assertSame(0, $this->resets($customer->email));
    }

    public function test_the_profile_keeps_the_email_and_the_group(): void
    {
        $this->useMinimalCustomerForm();
        $this->setStoreConfig(['customer_email' => '1', 'customer_email_required' => '1', 'customer_group' => '1']);
        $customer = $this->makeCustomer();
        $email = $customer->email;
        $before = $customer->fresh()->group;
        $this->actingAs($customer, 'customer');

        $this->post(gp247_route_front('customer.post_change_infomation'), ['first_name' => 'ZZ Renamed', 'address1' => '1 ZZ street', 'email' => 'zz-other@example.test', 'group' => 2])
            ->assertSessionHasNoErrors();

        $fresh = $customer->fresh();
        $this->assertSame(['ZZ Renamed', $email, $before], [$fresh->first_name, $fresh->email, $fresh->group]);
    }

    public function test_with_email_verification_on_a_verified_customer_signs_out_and_the_link_works_signed_out(): void
    {
        $this->setStoreConfig(['customer_verify' => '1']);
        $verified = $this->makeCustomer();
        $verified->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($verified, 'customer');
        $this->get(gp247_route_front('customer.verify'))->assertRedirect(gp247_route_front('customer.index'));

        $this->post(gp247_route_front('customer.logout'));
        $this->assertFalse(Auth::guard('customer')->check());

        $new = $this->makeCustomer();
        $this->get(\Illuminate\Support\Facades\URL::temporarySignedRoute('customer.verify_process', now()->addHour(), ['id' => $new->id, 'token' => sha1($new->email)]));
        $this->assertNotNull($new->fresh()->email_verified_at);
    }
}
