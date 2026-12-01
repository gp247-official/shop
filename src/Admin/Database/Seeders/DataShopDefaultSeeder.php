<?php

namespace GP247\Shop\Admin\Database\Seeders;

use Illuminate\Database\Seeder;
use GP247\Core\Models\AdminConfig;
use GP247\Core\Models\AdminStore;
use GP247\Shop\Support\CustomerPasswordPolicy;
use GP247\Front\Models\FrontLink;
use GP247\Front\Models\FrontLayoutBlock;


class DataShopDefaultSeeder extends Seeder
{

    /**
     * Run the database seeds.
     *
     * @return void
     */
    public function run()
    {
        $storeId = empty(session('lastStoreId')) ? GP247_STORE_ID_ROOT : session('lastStoreId');

        $store = AdminStore::find($storeId);

        if (!$store) {
            gp247_report(msg: 'Store # ' . $storeId . ' not found in command DataShopDefaultSeeder');
            return;
        }


        $dataConfig = $this->dataConfigShop($storeId);
        AdminConfig::insertOrIgnore($dataConfig);
        // Customer password policy (site-wide) on the core Password policy screen; a fresh
        // install starts at 8–64 (US-admin-shell-password-policy-single-source).
        AdminConfig::insertOrIgnore(CustomerPasswordPolicy::configRows(
            CustomerPasswordPolicy::DEFAULT_MIN,
            CustomerPasswordPolicy::DEFAULT_MAX
        ));
        
        $links = [
            [
                'name' => 'front.all_product',
                'url' => 'route_front::product.all',
                'target' => '_self', 
                'group' => 'menu', // menu main
                'sort' => 2,
                'status' => 1,
            ],

        ];
        foreach ($links as $link) {
            $frontLink = FrontLink::create([
                'id' => (string)\Illuminate\Support\Str::orderedUuid(),
                // WHY: 1-1 ownership — the link owns its store via the scalar store_id column.
                'store_id' => $storeId,
                'name' => $link['name'],
                'url' => $link['url'],
                'target' => $link['target'],
                'group' => $link['group'],
                'sort' => $link['sort'],
                'status' => $link['status'],
                'module' => 'gp247/shop',
            ]);

            // Store ownership is set on the link row (store_id) above.
        }

        // Add new layout block — only the ones this store/template does not show yet: the
        // GP247Front template seeds its own "Product home" block, and a second copy showed the
        // section twice and ran its list query twice (US-storefront-catalog-listing-scales).
        FrontLayoutBlock::insert(array_values(array_filter([
            [
                'id'       => (string)\Illuminate\Support\Str::orderedUuid(),
                'name'     => 'Product Home (Shop Package)',
                'position' => 'bottom',
                'page'     => 'front_home',
                'text'     => 'shop_product_home',
                'type'     => 'view',
                'sort'     => 10,
                'status'   => 1,
                'template' => $store->template,
                'store_id' => $storeId,
            ],
            [
                'id'       => (string)\Illuminate\Support\Str::orderedUuid(),
                'name'     => 'Product Last View (Shop Package)',
                'position' => 'left',
                'page'     => 'shop_product_detail,shop_product_list,shop_search',
                'text'     => 'shop_product_last_view',
                'type'     => 'view',
                'sort'     => 20,
                'status'   => 1,
                'template' => $store->template,
                'store_id' => $storeId,
            ]
        ], fn (array $block) => !$this->layoutBlockExists($block))));
    

    }

        
    /**
     * ADMIN_NAME / ADMIN_TITLE of the shop config group, named after the declared product.
     *
     * @param string $method  InstallDefaults method (`adminName` or `adminTitle`).
     * @param string $default Value kept when no product is declared or core predates the setting.
     * @return string
     *
     * @aidlc-unit installer-deploy
     * @aidlc-story US-DEP-install-default-product-name
     * @aidlc-adr installer-deploy_install-default-product-name
     */
    protected function installAdminName(string $method, string $default): string
    {
        // WHY class_exists: shop may run on a core released before InstallDefaults existed.
        $defaults = \GP247\Core\Support\InstallDefaults::class;

        return class_exists($defaults) ? $defaults::$method($default) : $default;
    }

    /**
     * Whether the store already shows this block (same view, page and template, in any
     * position), whoever seeded it.
     *
     * @param array<string, mixed> $block Layout block row about to be inserted.
     * @return bool
     *
     * @aidlc-unit storefront
     * @aidlc-story US-storefront-catalog-listing-scales
     * @aidlc-adr storefront_catalog-listing-query
     */
    protected function layoutBlockExists(array $block): bool
    {
        return FrontLayoutBlock::where('store_id', $block['store_id'])
            ->where('template', $block['template'])
            ->where('page', $block['page'])
            ->where('text', $block['text'])
            ->exists();
    }

    public function dataConfigShop($storeId) {
        $dataConfig = [
            ['group' => 'gp247_cart','code' => 'admin_config','key' => 'ADMIN_NAME','value' => $this->installAdminName('adminName', 'GP247 System'),'sort' => '0','detail' => 'admin.env.ADMIN_NAME','store_id' => $storeId],
            ['group' => 'gp247_cart','code' => 'admin_config','key' => 'ADMIN_TITLE','value' => $this->installAdminName('adminTitle', 'GP247 Admin'),'sort' => '0','detail' => 'admin.env.ADMIN_TITLE','store_id' => $storeId],
            ['group' => 'gp247_cart','code' => 'admin_config','key' => 'hidden_copyright_footer','value' => '0','sort' => '0','detail' => 'admin.env.hidden_copyright_footer','store_id' => $storeId],
            ['group' => 'gp247_cart','code' => 'admin_config','key' => 'hidden_copyright_footer_admin','value' => '0','sort' => '0','detail' => 'admin.env.hidden_copyright_footer_admin','store_id' => $storeId],
            ['group' => 'gp247_cart','code' => 'display_config','key' => 'product_top','value' => '20','sort' => '0','detail' => 'store.display.product_top','store_id' => $storeId],
            ['group' => 'gp247_cart','code' => 'display_config','key' => 'product_list','value' => '20','sort' => '0','detail' => 'store.display.list_product','store_id' => $storeId],
            ['group' => 'gp247_cart','code' => 'display_config','key' => 'product_relation','value' => '5','sort' => '0','detail' => 'store.display.relation_product','store_id' => $storeId],
            ['group' => 'gp247_cart','code' => 'display_config','key' => 'product_viewed','value' => '5','sort' => '0','detail' => 'store.display.viewed_product','store_id' => $storeId],
            ['group' => 'gp247_cart','code' => 'display_config','key' => 'item_list','value' => '20','sort' => '0','detail' => 'store.display.item_list','store_id' => $storeId],
            ['group' => 'gp247_cart','code' => 'display_config','key' => 'item_top','value' => '20','sort' => '0','detail' => 'store.display.item_top','store_id' => $storeId],
            ['group' => 'gp247_cart','code' => 'captcha_config','key' => 'captcha_mode','value' => '0','sort' => '20','detail' => 'admin.captcha.captcha_mode','store_id' => $storeId],
            ['group' => 'gp247_cart','code' => 'captcha_config','key' => 'captcha_page','value' => '[]','sort' => '10','detail' => 'admin.captcha.captcha_page','store_id' => $storeId],
            ['group' => 'gp247_cart','code' => 'captcha_config','key' => 'captcha_method','value' => '','sort' => '0','detail' => 'admin.captcha.captcha_method','store_id' => $storeId],
            ['group' => 'gp247_cart','code' => 'config_layout','key' => 'link_account','value' => '1','sort' => '0','detail' => 'admin.config_layout.link_account','store_id' => $storeId],
            ['group' => 'gp247_cart','code' => 'config_layout','key' => 'link_language','value' => '1','sort' => '0','detail' => 'admin.config_layout.link_language','store_id' => $storeId],
            ['group' => 'gp247_cart','code' => 'config_layout','key' => 'link_currency','value' => '1','sort' => '0','detail' => 'admin.config_layout.link_currency','store_id' => $storeId],
            ['group' => 'gp247_cart','code' => 'config_layout','key' => 'link_cart','value' => '1','sort' => '0','detail' => 'admin.config_layout.link_cart','store_id' => $storeId],

            ['group' => 'gp247_cart','code' => 'sendmail_config','key' => 'welcome_customer','value' => '0','sort' => '1','detail' => 'admin.sendmail_config.welcome_customer','store_id' => $storeId],
            ['group' => 'gp247_cart','code' => 'sendmail_config','key' => 'order_success_to_admin','value' => '0','sort' => '2','detail' => 'admin.sendmail_config.order_success_to_admin','store_id' => $storeId],
            ['group' => 'gp247_cart','code' => 'sendmail_config','key' => 'order_success_to_customer','value' => '0','sort' => '3','detail' => 'admin.sendmail_config.order_success_to_cutomer','store_id' => $storeId],
            // WHY: contact_to_admin / contact_to_customer are seeded by gp247/front (code
            // contact_config) — the contact form lives there (US-SADM-sendmail-contact-handover).


        ];
        return $dataConfig;
    }

}
