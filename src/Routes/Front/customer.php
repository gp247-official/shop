<?php

use GP247\Shop\Controllers\ShopAccountController;
use GP247\Shop\Controllers\ShopPrivacyController;

$suffix = GP247_SUFFIX_URL;

$prefixCustomer = config('gp247-config.shop.route.GP247_PREFIX_MEMBER') ?? 'customer';
$customerController = gp247_namespace(ShopAccountController::class);
$privacyController = gp247_namespace(ShopPrivacyController::class);

Route::group(
    [
        'prefix' => $prefixCustomer,
        'middleware' => ['customer']
    ],
    function ($router) use ($suffix, $customerController, $privacyController) {
        $prefixCustomerOrderList    = config('gp247.cart.route.GP247_PREFIX_MEMBER_ORDER_LIST')??'order-list';
        $prefixCustomerOrderDetail  = config('gp247.cart.route.GP247_PREFIX_MEMBER_ORDER_DETAIL')??'order-detail';
        $prefixCustomerAddresList   = config('gp247.cart.route.GP247_PREFIX_MEMBER_ADDRESS_LIST')??'address-list';
        $prefixCustomerUpdateAddres = config('gp247.cart.route.GP247_PREFIX_MEMBER_UPDATE_ADDRESS')??'update-address';
        $prefixCustomerDeleteAddres = config('gp247.cart.route.GP247_PREFIX_MEMBER_DELETE_ADDRESS')??'delete-address';
        $prefixCustomerChangePwd    = config('gp247.cart.route.GP247_PREFIX_MEMBER_CHANGE_PWD')??'change-password';
        $prefixCustomerChangeInfo   = config('gp247.cart.route.GP247_PREFIX_MEMBER_CHANGE_INFO')??'change-infomation';


        $router->get('/', $customerController.'@index')
            ->name('customer.index');
        $router->get('/'.$prefixCustomerOrderList.$suffix, $customerController.'@orderList')
            ->name('customer.order_list');
        $router->get('/'.$prefixCustomerOrderDetail.'/{id}', $customerController.'@orderDetail')
            ->name('customer.order_detail');
        $router->get('/'.$prefixCustomerAddresList.$suffix, $customerController.'@addressList')
            ->name('customer.address_list');
        $router->get('/'.$prefixCustomerUpdateAddres.'/{id}', $customerController.'@updateAddress')
            ->name('customer.update_address');
        $router->post('/'.$prefixCustomerUpdateAddres.'/{id}', $customerController.'@postUpdateAddress')
            ->name('customer.post_update_address');
        $router->post('/'.$prefixCustomerDeleteAddres, $customerController.'@deleteAddress')
            ->name('customer.delete_address');
        $router->get('/'.$prefixCustomerChangePwd.$suffix, $customerController.'@changePassword')
            ->name('customer.change_password');
        $router->post('/change_password', $customerController.'@postChangePassword')
            ->middleware('throttle:gp247-web-account')
            ->name('customer.post_change_password');
        $router->get('/'.$prefixCustomerChangeInfo.$suffix, $customerController.'@changeInfomation')
            ->name('customer.change_infomation');
        $router->post('/change_infomation', $customerController.'@postChangeInfomation')
            ->name('customer.post_change_infomation');
        $router->get('/address_detail', $customerController.'@getAddress')
            ->name('customer.address_detail');

        // "My data": the customer downloads everything the shop holds about them (US-customer-privacy-self-export).
        $router->get('/privacy', $privacyController.'@index')
            ->name('customer.privacy');
        $router->post('/privacy/export', $privacyController.'@export')
            ->middleware('throttle:6,1')
            ->name('customer.privacy_export');
        $router->get('/privacy/export/status', $privacyController.'@status')
            ->name('customer.privacy_export_status');
        $router->post('/privacy/export/download', $privacyController.'@download')
            ->name('customer.privacy_export_download');
        // "Delete my account" (US-customer-privacy-self-delete).
        $router->post('/privacy/delete', $privacyController.'@delete')
            ->middleware('throttle:6,1')
            ->name('customer.privacy_delete');
        $router->post('/privacy/delete/cancel', $privacyController.'@cancelDelete')
            ->name('customer.privacy_delete_cancel');

        // The Email Verification Notice
        $router->get('/email/verify', $customerController.'@verification')
            ->name('customer.verify');
        $router->post('/email/verify', $customerController.'@resendVerification')
            ->middleware('throttle:gp247-web-account')
            ->name('customer.verify_resend');
    }
);

// WHY outside the `customer` group: the signed link must work without a web session,
// for customers who registered from an app (US-LW-email-verify-signed-link). The
// controller checks the signature, the id and the e-mail hash.
Route::group(['prefix' => $prefixCustomer], function ($router) use ($customerController) {
    $router->get('/email/verify/{id}/{token}', $customerController.'@verificationProcessData')
        ->name('customer.verify_process');
});
