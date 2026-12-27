<?php

namespace GP247\Shop\Models;

use GP247\Shop\Models\ShopCustomerAddress;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Auth;
use GP247\Core\Models\AdminCustomFieldDetail;
use Laravel\Sanctum\HasApiTokens;

class ShopCustomer extends Authenticatable
{
    use \GP247\Core\Models\ModelTrait;
    use \GP247\Core\Models\UuidTrait;
    use \GP247\Core\Models\SocialAccountTrait;
    use Notifiable, HasApiTokens;

    
    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $table = GP247_DB_PREFIX.'shop_customer';
    protected $guarded = [];
    protected $connection = GP247_DB_CONNECTION;
    /** @var array<string, string> address_meta holds the codes of the address (written by AddressService only). */
    protected $casts = ['address_meta' => 'array'];
    private static $profile = null;
    /**
     * The attributes that should be hidden for arrays.
     *
     * @var array
     */
    protected $hidden = [
        'password', 'remember_token',
    ];
    protected $appends = [
        'name',
    ];
    public function orders()
    {
        return $this->hasMany(ShopOrder::class, 'customer_id', 'id');
    }

    public function addresses()
    {
        return $this->hasMany(ShopCustomerAddress::class, 'customer_id', 'id');
    }

    /**
     * Send email reset password
     * @param  [type] $token [description]
     * @return [type]        [description]
     */
    public function sendPasswordResetNotification($token)
    {
        $emailReset = $this->getEmailForPasswordReset();
        return gp247_customer_sendmail_reset_notification($token, $emailReset);
    }

    /*
    Full name
     */
    public function getNameAttribute()
    {
        return $this->first_name . ' ' . $this->last_name;
    }



    protected static function boot()
    {
        parent::boot();
        // before delete() method call this
        static::deleting(
            function ($customer) {
                
                //Delete custom field
                // Custom field type key is canonically Model::getTable() (prefixed),
                // not the unprefixed 'shop_customer' literal — keep this cleanup query
                // aligned so detail rows are actually matched and removed on delete.
                (new \GP247\Core\Models\AdminCustomFieldDetail)
                ->join(GP247_DB_PREFIX.'admin_custom_field', GP247_DB_PREFIX.'admin_custom_field.id', GP247_DB_PREFIX.'admin_custom_field_detail.custom_field_id')
                ->where(GP247_DB_PREFIX.'admin_custom_field_detail.rel_id', $customer->id)
                ->where(GP247_DB_PREFIX.'admin_custom_field.type', $customer->getTable())
                ->delete();
            }
        );

        //Uuid
        static::creating(function ($model) {
            \GP247\Shop\Models\Concerns\CountryDefault::none($model);
            if (empty($model->{$model->getKeyName()})) {
                $model->{$model->getKeyName()} = gp247_generate_id('CUS');
            }
        });

        // WHY at the model: a customer password changes on the account page, through
        // "forgot password" (web + API), on the admin Customers screen and possibly in a
        // plugin — one hook signs the customer out of every REST API client on all of them
        // (US-LW-password-change-revokes-api-sessions). The API password change spares its
        // own session through ApiSessions::keeping(); method_exists keeps this shop working
        // on a core that predates it (it then revokes everything).
        static::updating(fn ($customer) => \GP247\Core\Support\PasswordSession::changing($customer));
        static::updated(function ($customer) {
            if ($customer->wasChanged('password')) {
                \GP247\Core\Support\PasswordSession::changed('customer', 'customer_password', $customer);
                $sessions = \GP247\Core\Api\Support\ApiSessions::class;
                $sessions::revokeAll($customer, method_exists($sessions, 'keptTokenId') ? $sessions::keptTokenId() : null);
            }
            \GP247\Shop\Services\ShopEvents::customerUpdated($customer);
        });
        // Sign-ups on the storefront, the API, the admin screen or a plugin (ADR api-admin-write_model-hook-event-emission).
        static::created(fn ($customer) => \GP247\Shop\Services\ShopEvents::customerCreated($customer));
    }


    /**
     * Update info customer
     * @param  [array] $dataUpdate
     * @param  [int] $id
     */
    public static function updateInfo($dataUpdate, $id)
    {
        $dataClean = gp247_text_plain($dataUpdate);

        $fields = $dataClean['fields'] ?? [];
        unset($dataClean['fields']);

        $user = self::find($id);
        $user->update($dataClean);

        // Insert custom fields. WHY $user->getTable(): the `type` key must match the
        // read/display path (which derives it from Model::getTable(), prefixed); a bare
        // 'shop_customer' literal diverges from the prefixed key and never round-trips.
        gp247_custom_field_update($fields, $user->id, $user->getTable());

        return $user;
    }

    /**
     * Create new customer
     * @return [type] [description]
     */
    public static function createCustomer(array $dataInsert)
    {
        $dataClean = gp247_text_plain($dataInsert);

        $fields = $dataClean['fields'] ?? [];
        unset($dataClean['fields']);

        $dataAddress = gp247_customer_address_mapping($dataClean)['dataAddress'];
        
        $user = self::create($dataClean);
        $address = $user->addresses()->save(new ShopCustomerAddress($dataAddress));
        $user->address_id = $address->id;
        $user->save();

        // Insert custom fields (see updateInfo(): key on the prefixed getTable()).
        gp247_custom_field_update($fields, $user->id, $user->getTable());

        // Process event customer created
        gp247_event_customer_created($user);
        
        return $user;
    }

    /**
     * Get address default of user
     *
     * @return  [collect]
     */
    public function getAddressDefault()
    {
        return (new ShopCustomerAddress)->where('customer_id', $this->id)
            ->where('id', $this->address_id)
            ->first();
    }

    public function profile()
    {
        if (self::$profile === null) {
            self::$profile = customer()->user();
        }
        return self::$profile;
    }

    /**
     * Check customer has Check if the user is verified
     *
     * @return boolean
     */
    public function isVerified()
    {
        return ! is_null($this->email_verified_at);
    }

    /**
     * Check customer need verify email
     *
     * @return boolean
     */
    public function hasVerifiedEmail()
    {
        if (empty($this->email)) {
            return false;
        }
        return !$this->isVerified() && gp247_config('customer_verify');
    }
    /**
     * Send the email verification notification.
     *
     * @return void
     */
    public function sendEmailVerify()
    {
        if ($this->hasVerifiedEmail()) {
            return gp247_customer_sendmail_verify($this->email, $this->id);
        }
        return false;
    }
}
