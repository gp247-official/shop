<?php

namespace GP247\Shop\Services;

use GP247\Core\Api\Support\ApiSessions;
use GP247\Shop\Models\ShopCustomer;
use GP247\Shop\Models\ShopCustomerAddress;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Customer account rules and writes shared by the storefront forms and REST API v2:
 * register, profile, password, address book. Both channels call this class, so the
 * per-store `customer_*` settings, custom fields, captcha and the "customer created"
 * events apply identically; changing or resetting a password also signs the customer
 * out of every API client.
 *
 * Fields a customer must not set on themselves (`status`, `id`, and `password` outside
 * the password flow) are dropped before the shared mapping helpers see the input.
 *
 * @aidlc-unit storefront
 * @aidlc-story US-CMP-api-customer-register, US-CMP-api-customer-profile, US-CMP-api-customer-address, US-LW-password-change-revokes-api-sessions
 * @aidlc-adr compat-foundation_api-token-rotation
 */
class CustomerAccountService
{
    /** Input keys never taken from the customer on profile and register. */
    private const PROTECTED_KEYS = ['id', 'status', 'store_id', 'email_verified_at', 'remember_token', 'provider', 'provider_id', 'address_id'];

    /**
     * Fields the customer sees on the profile but only the shop changes. WHY e-mail: a verified
     * customer could move the account to somebody else's address and stay "verified".
     */
    private const PROFILE_READ_ONLY = ['email', 'group'];

    /**
     * Validator of the registration form (incl. custom fields and, when enabled for
     * the `register` page, the captcha).
     *
     * @param array $data Raw input.
     * @return ValidatorContract
     */
    public function registerValidator(array $data): ValidatorContract
    {
        $data = $this->withoutProtected($data);
        $mapping = gp247_customer_data_insert_mapping($data);

        // WHY: the mapping's password rule is nullable (an admin may create a customer without
        // one); a customer signing themselves up must choose one, on the web form and the API alike.
        $mapping['validate']['password'] = $this->newPasswordRule();
        // WHY: without an e-mail nobody could sign in again; only an administrator creates such a customer.
        if (is_string($mapping['validate']['email'] ?? null)) {
            $mapping['validate']['email'] = 'required|' . preg_replace('/^(?:(?:nullable|sometimes|required)\|)+/', '', $mapping['validate']['email'] . '|');
            $mapping['validate']['email'] = rtrim($mapping['validate']['email'], '|');
        }
        [$data, $rules] = $this->withCaptcha($data, $mapping['validate'], 'register');

        // WHY last: "already taken" tells that an address has an account, so it is only said once
        // everything else, the captcha included, is right (US-CMP-account-probe-protection).
        $unique = '|unique:"' . ShopCustomer::class . '",email';
        $checkTaken = is_string($rules['email'] ?? null) && str_ends_with($rules['email'], $unique);
        if ($checkTaken) {
            $rules['email'] = substr($rules['email'], 0, -strlen($unique));
        }

        return Validator::make($data, $rules, $mapping['messages'])->after(function ($validator) use ($data, $unique, $checkTaken, $mapping): void {
            if (!$checkTaken || $validator->errors()->isNotEmpty() || empty($data['email'])) {
                return;
            }
            $taken = Validator::make(['email' => $data['email']], ['email' => ltrim($unique, '|')], $mapping['messages']);
            $validator->errors()->merge($taken->errors());
        });
    }

    /**
     * Rule of a password the customer sets themselves: required, the site's customer password
     * policy, and confirmed by `password_confirmation`.
     *
     * @return array<int, mixed>
     */
    private function newPasswordRule(): array
    {
        return array_merge(gp247_customer_validate_password()['password'], ['confirmed']);
    }

    /**
     * Create the customer and run the "created by client" side effects (welcome and
     * verification mail). Input must have passed registerValidator().
     *
     * @param array $data
     * @return ShopCustomer
     */
    public function register(array $data): ShopCustomer
    {
        $data = $this->withoutProtected($data);
        $data['country'] = strtoupper($data['country'] ?? '');
        $customer = ShopCustomer::createCustomer(gp247_customer_data_insert_mapping($data)['dataInsert']);
        gp247_customer_created_by_client($customer);

        return $customer;
    }

    /**
     * Validator of the profile form of $customer.
     *
     * @param ShopCustomer $customer
     * @param array        $data
     * @return ValidatorContract
     */
    public function profileValidator(ShopCustomer $customer, array $data): ValidatorContract
    {
        $data = $this->profileInput($customer, $data);
        $mapping = gp247_customer_data_edit_mapping($data);

        return Validator::make($data, array_diff_key($mapping['validate'], array_flip(self::PROFILE_READ_ONLY)), $mapping['messages']);
    }

    /**
     * Update the profile of $customer. Input must have passed profileValidator().
     *
     * @param ShopCustomer $customer
     * @param array        $data
     * @return ShopCustomer
     */
    public function updateProfile(ShopCustomer $customer, array $data): ShopCustomer
    {
        $mapping = gp247_customer_data_edit_mapping($this->profileInput($customer, $data));
        ShopCustomer::updateInfo(array_diff_key($mapping['dataUpdate'], array_flip(self::PROFILE_READ_ONLY)), $customer->id);

        return $customer->fresh();
    }

    /**
     * Rules of a new password (customer block of the Password policy screen).
     *
     * @return array<string, mixed>
     */
    public function passwordRules(): array
    {
        return [
            'password_old' => 'required',
            // WHY not the nullable `password_confirm` rule: an empty new password was saved as the
            // hash of "" and locked the customer out of their own account.
            'password'     => $this->newPasswordRule(),
        ];
    }

    /**
     * Change the password of $customer after checking the old one, then revoke every
     * API credential except $keepTokenId (the API session asking for the change). An account
     * whose password has changed since $customer was read keeps that newer password.
     *
     * @param ShopCustomer $customer
     * @param string       $old
     * @param string       $new
     * @param int|null     $keepTokenId
     * @return void
     * @throws ValidationException When the old password is wrong, or no longer the current one.
     */
    public function changePassword(ShopCustomer $customer, string $old, string $new, ?int $keepTokenId = null): void
    {
        if (!Hash::check($old, $customer->password)) {
            throw ValidationException::withMessages([
                'password_old' => gp247_language_render('customer.password_old_notcorrect'),
            ]);
        }
        $newHash = gp247_password_hash($new);
        $customer->getConnection()->transaction(function () use ($customer, $newHash, $keepTokenId): void {
            // WHY: the old password was checked against the row as it was read; only write while
            // the account still has that very password.
            $stored = ShopCustomer::query()->whereKey($customer->getKey())->lockForUpdate()->toBase()->value('password');
            if (!hash_equals((string) $customer->getRawOriginal('password'), (string) $stored)) {
                throw ValidationException::withMessages([
                    'password_old' => gp247_language_render('customer.password_old_notcorrect'),
                ]);
            }
            $customer->password = $newHash;
            // WHY keeping(): the ShopCustomer `updated` hook revokes every API credential when
            // the password changes; the API session changing it must survive.
            ApiSessions::keeping($keepTokenId, fn () => $customer->save());
        });
    }

    /**
     * Set a new password through the "forgot password" flow and revoke every API
     * credential. Signing the customer in stays the caller's choice (web: only when
     * active; API: never).
     *
     * @param ShopCustomer $customer
     * @param string       $new
     * @return void
     */
    public function resetPassword(ShopCustomer $customer, string $new): void
    {
        $customer->password = gp247_password_hash($new);
        $customer->setRememberToken(Str::random(60));
        // The ShopCustomer `updated` hook revokes every API credential (password changed).
        $customer->save();
        event(new \Illuminate\Auth\Events\PasswordReset($customer));
    }

    /**
     * Validator of an address of the address book.
     *
     * @param array $data
     * @return ValidatorContract
     */
    public function addressValidator(array $data): ValidatorContract
    {
        $mapping = gp247_customer_address_mapping($data);

        return Validator::make($mapping['dataAddress'], $mapping['validate'], $mapping['messages']);
    }

    /**
     * Add an address to the book of $customer; `default` makes it the default address.
     *
     * @param ShopCustomer $customer
     * @param array        $data Input that passed addressValidator().
     * @return ShopCustomerAddress
     */
    public function addAddress(ShopCustomer $customer, array $data): ShopCustomerAddress
    {
        if (self::addressBookFull($customer)) {
            throw ValidationException::withMessages(['address' => gp247_language_render('customer.address_limit', ['max' => self::addressMax()])]);
        }
        $address = $customer->addresses()->save(
            new ShopCustomerAddress(gp247_text_plain(gp247_customer_address_mapping($data)['dataAddress']))
        );
        $this->applyDefault($customer, $address, $data);

        return $address;
    }

    /**
     * @return int Addresses one customer may keep.
     */
    public static function addressMax(): int
    {
        return max(1, (int) config('gp247-config.shop.customer_address_max', 50));
    }

    /**
     * @param ShopCustomer $customer
     * @return bool Whether no further address may be added.
     *
     * @aidlc-story US-CMP-customer-self-service-limits
     */
    public static function addressBookFull(ShopCustomer $customer): bool
    {
        return $customer->addresses()->count() >= self::addressMax();
    }

    /**
     * Update an address of $customer.
     *
     * @param ShopCustomer        $customer
     * @param ShopCustomerAddress $address Address already scoped to $customer.
     * @param array               $data    Input that passed addressValidator().
     * @return ShopCustomerAddress
     */
    public function updateAddress(ShopCustomer $customer, ShopCustomerAddress $address, array $data): ShopCustomerAddress
    {
        $address->update(gp247_text_plain(gp247_customer_address_mapping($data)['dataAddress']));
        $this->applyDefault($customer, $address, $data);

        return $address->fresh();
    }

    /**
     * Address $id of $customer, or null (another customer's id is "not found").
     *
     * @param ShopCustomer $customer
     * @param string       $id
     * @return ShopCustomerAddress|null
     */
    public function findAddress(ShopCustomer $customer, string $id): ?ShopCustomerAddress
    {
        return (new ShopCustomerAddress)->where('customer_id', $customer->id)->where('id', $id)->first();
    }

    /**
     * Delete an address of $customer.
     *
     * @param ShopCustomer        $customer
     * @param ShopCustomerAddress $address
     * @param bool                $keepDefault Refuse to delete the default address (API).
     * @return void
     * @throws ValidationException When $keepDefault and $address is the default one.
     */
    public function deleteAddress(ShopCustomer $customer, ShopCustomerAddress $address, bool $keepDefault = false): void
    {
        if ($keepDefault && (string) $customer->address_id === (string) $address->id) {
            throw ValidationException::withMessages([
                'address' => 'The default address cannot be deleted; set another address as default first',
            ]);
        }
        $address->delete();
    }

    /**
     * Profile input: the customer's own id for the e-mail unique rule, without the
     * protected keys and without the password (changed through changePassword() only).
     *
     * @param ShopCustomer $customer
     * @param array        $data
     * @return array
     */
    private function profileInput(ShopCustomer $customer, array $data): array
    {
        $data = $this->withoutProtected($data);
        unset($data['password'], $data['password_confirmation'], $data['email'], $data['group']);
        // WHY: gp247_customer_data_edit_mapping() builds the e-mail unique-ignore-self
        // rule from `id` and 500s without it.
        $data['id'] = $customer->id;

        return $data;
    }

    /**
     * $data without the keys a customer must not set on themselves.
     *
     * @param array $data
     * @return array
     */
    private function withoutProtected(array $data): array
    {
        return array_diff_key($data, array_flip(self::PROTECTED_KEYS));
    }

    /**
     * Add the captcha rule when the site enabled captcha for $page (as the web forms do).
     *
     * @param array  $data
     * @param array  $rules
     * @param string $page Captcha page key (register, forgot).
     * @return array{0: array, 1: array} Data and rules to validate.
     */
    private function withCaptcha(array $data, array $rules, string $page): array
    {
        $captcha = gp247_captcha_method();
        if ($captcha && in_array($page, gp247_captcha_page())) {
            $data['captcha_field'] = $data[$captcha->getField()] ?? '';
            $rules['captcha_field'] = ['required', 'string', new \GP247\Core\Rules\CaptchaRule];
        }
        return [$data, $rules];
    }

    /**
     * Captcha-aware validator for the "forgot password" request.
     *
     * @param array $data
     * @return ValidatorContract
     */
    public function forgotValidator(array $data): ValidatorContract
    {
        [$data, $rules] = $this->withCaptcha($data, ['email' => 'required|string|email'], 'forgot');

        return Validator::make($data, $rules);
    }

    /**
     * Make $address the default one of $customer when $data['default'] is truthy.
     *
     * @param ShopCustomer        $customer
     * @param ShopCustomerAddress $address
     * @param array               $data
     * @return void
     */
    private function applyDefault(ShopCustomer $customer, ShopCustomerAddress $address, array $data): void
    {
        if (!empty($data['default'])) {
            $customer->forceFill(['address_id' => $address->id])->save();
        }
    }
}
