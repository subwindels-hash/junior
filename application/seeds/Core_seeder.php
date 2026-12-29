<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Core seed — required for the app to boot in ANY environment (including production).
 *
 * Seeds: roles, permissions, role_permissions, price groups, currencies,
 * settings, feature flags, payment methods (disabled), email templates, default FAQs.
 * Contains no demo users, no fake orders, no license data.
 */
class Core_seeder extends Seeder {

    public function name() { return 'core'; }

    public function run() {
        $this->seed_roles_permissions();
        $this->seed_price_groups();
        $this->seed_currencies();
        $this->seed_settings();
        $this->seed_feature_flags();
        $this->seed_payment_methods();
        $this->seed_email_templates();
        $this->seed_faqs();
        $this->seed_vtu_catalogue();
        $this->seed_number_catalogue();
        $this->seed_identity_catalogue();
        $this->seed_giftcard_catalogue();
        $this->seed_marketplace_categories();
        $this->out('core seed complete');
    }

    /* ------------------------------------------------------------------ */

    public static function permission_catalog() {
        return array(
            'dashboard'  => array('reports.view'),
            'users'      => array('users.view','users.edit','users.impersonate','users.verify_bank','staff.manage','pricing.manage'),
            'services'   => array('services.view','services.manage','categories.manage'),
            'providers'  => array('providers.view','providers.manage','providers.sync'),
            'orders'     => array('orders.view','orders.edit','orders.refund','orders.cancel','orders.refill'),
            'vtu'        => array('vtu.view','vtu.manage','vtu.refund'),
            'numbers'    => array('numbers.view','numbers.manage','numbers.refund'),
            // identity.reveal is deliberately separate from identity.view:
            // seeing that a check happened and reading the person's details
            // are different levels of access (§22).
            'identity'   => array('identity.view','identity.manage','identity.refund','identity.reveal'),
            // giftcards.reveal is separate from giftcards.view for a sharper
            // reason than identity's: a gift card code is a bearer instrument,
            // so reading one is closer to opening the till than to reading a
            // record (§23).
            'giftcards'  => array('giftcards.view','giftcards.manage','giftcards.refund','giftcards.reveal'),
            // The platform is the only seller — there are no vendors at all:
            // marketplace.manage covers posting, pricing, featuring,
            // categorising and fulfilling the platform's own listings.
            // Fulfilment reveal and escrow resolution stay separate, sharper
            // grants.
            'marketplace'=> array('marketplace.view','marketplace.manage',
                                  'marketplace.moderate_listings','marketplace.resolve','marketplace.reveal'),
            'payments'   => array('payments.view','payments.manage','wallets.adjust'),
            'support'    => array('tickets.view','tickets.reply','tickets.manage'),
            // content.pages is separate from blog.manage on purpose: being
            // trusted to write a blog post is not the same as being trusted to
            // rewrite the Terms of Service.
            'content'    => array('blog.manage','faq.manage','announcements.manage','media.manage','content.pages'),
            // Money-adjacent: reviewing payouts and reversing earnings are
            // separate grants from ordinary affiliate reporting.
            'earnings'   => array('earnings.view','earnings.manage','payouts.review'),
            'affiliates' => array('affiliates.view','affiliates.manage'),
            'system'     => array('settings.manage','appearance.manage','audit.view','blacklist.manage','api.manage'),
            // Seeded into no role grid: SUPER_ADMIN passes by bypass, so
            // broadcasting to every customer is the super admin's call unless
            // the matrix explicitly grants it (§22: sharper grants, not wider).
            'notifications' => array('notifications.send'),
        );
    }

    public static function role_matrix() {
        return array(
            'SUPER_ADMIN' => '*',
            'ADMIN'       => array(
                // Administrators can enter an audited customer session from
                // the dashboard. STAFF has no account access by default and
                // gains this sharper permission only through an explicit grant.
                'reports.view','users.view','users.edit','users.impersonate','staff.manage','pricing.manage',
                'services.view','services.manage','categories.manage',
                'providers.view','providers.manage','providers.sync',
                'orders.view','orders.edit','orders.refund','orders.cancel','orders.refill',
                'vtu.view','vtu.manage','vtu.refund',
                'numbers.view','numbers.manage','numbers.refund',
                'identity.view','identity.manage','identity.refund','identity.reveal',
                'giftcards.view','giftcards.manage','giftcards.refund','giftcards.reveal',
                'marketplace.view','marketplace.manage','marketplace.moderate_listings',
                'marketplace.resolve','marketplace.reveal',
                'payments.view','payments.manage','wallets.adjust',
                'tickets.view','tickets.reply','tickets.manage',
                'blog.manage','faq.manage','announcements.manage','media.manage','content.pages',
                'affiliates.view','affiliates.manage',
                'earnings.view','earnings.manage','payouts.review',
                'settings.manage','appearance.manage','audit.view','blacklist.manage','api.manage',
            ),
            'STAFF'       => array(
                'reports.view','users.view','services.view','providers.view',
                'orders.view','orders.edit','orders.refill',
                'vtu.view','numbers.view',
                // Support can see that an identity check ran and how it went,
                // but not open the record. Reading a stranger's date of birth
                // is not needed to answer "did my check work?", and the
                // narrower default is the one worth shipping.
                'identity.view',
                // Support can chase a stuck gift card order and see whether it
                // was delivered, but not read the code. Answering "where is my
                // card?" does not require holding something spendable.
                'giftcards.view','giftcards.manage',
                // Staff may work the Marketplace catalogue queue, but cannot
                // reveal fulfilment or move escrow.
                'marketplace.view','marketplace.moderate_listings',
                'payments.view','tickets.view','tickets.reply','affiliates.view',
            ),
            'CUSTOMER'    => array(),
        );
    }

    private function seed_roles_permissions() {
        $descriptions = array(
            'SUPER_ADMIN' => 'Full unrestricted access (bypasses permission checks)',
            'ADMIN'       => 'Operational administrator',
            'STAFF'       => 'Support and order operations',
            'CUSTOMER'    => 'Panel customer / reseller',
        );
        $role_ids = array();
        foreach ($descriptions as $name => $desc) {
            $role_ids[$name] = $this->upsert('roles', array('name'=>$name), array('description'=>$desc,'is_system'=>1));
        }

        $perm_ids = array();
        foreach (self::permission_catalog() as $category => $keys) {
            foreach ($keys as $key) {
                $perm_ids[$key] = $this->upsert('permissions', array('perm_key'=>$key), array(
                    'category'    => $category,
                    'description' => ucfirst(str_replace(array('.','_'), array(' ', ' '), $key)),
                ));
            }
        }

        foreach (self::role_matrix() as $role => $keys) {
            if ($keys === '*') $keys = array_keys($perm_ids);
            foreach ($keys as $key) {
                if (!isset($perm_ids[$key])) continue;
                $this->insert_once('role_permissions', array(
                    'role_id'       => $role_ids[$role],
                    'permission_id' => $perm_ids[$key],
                ));
            }
        }
    }

    private function seed_price_groups() {
        $groups = array(
            array('Default',  'Standard retail pricing', 1),
            array('Silver',   'Volume tier 1',           0),
            array('Gold',     'Volume tier 2',           0),
            array('Reseller', 'API reseller pricing',    0),
        );
        foreach ($groups as $g) {
            $this->upsert('price_groups', array('name'=>$g[0]), array('description'=>$g[1], 'is_default'=>$g[2]));
        }
    }

    private function seed_currencies() {
        // Rates are "units of this currency per ₦1". NGN is the base, so it is
        // pinned at exactly 1 and every other rate is the reciprocal of its
        // naira price (₦1550 to the dollar => 0.00064516 USD per naira).
        $currencies = array(
            array('NGN','₦','Nigerian Naira',2,'1.00000000',1),
            array('USD','$','US Dollar',2,'0.00064516',0),
            array('EUR','€','Euro',2,'0.00059355',0),
            array('GBP','£','British Pound',2,'0.00050968',0),
            array('INR','₹','Indian Rupee',2,'0.05354839',0),
            array('BRL','R$','Brazilian Real',2,'0.00348387',0),
        );
        foreach ($currencies as $c) {
            $this->upsert('currencies', array('code'=>$c[0]), array(
                'symbol'=>$c[1], 'name'=>$c[2], 'decimal_precision'=>$c[3],
                'exchange_rate'=>$c[4], 'is_base'=>$c[5], 'is_active'=>1,
            ));
        }
    }

    /**
     * VTU networks and products (§9).
     *
     * Prices are placeholders an operator overrides from the admin panel; what
     * matters here is that the shape is right — airtime and electricity are
     * variable-amount rows (price NULL, bounds + discount), everything else is
     * fixed price. Seeded idempotently so re-running never duplicates.
     */
    public static function vtu_catalogue() {
        return array(
            // code, name, service_type, msisdn prefixes
            array('MTN',    'MTN',              'AIRTIME',     '0803,0806,0810,0813,0814,0816,0903,0906,0913,0916'),
            array('GLO',    'Glo',              'AIRTIME',     '0805,0807,0811,0815,0705,0905,0915'),
            array('AIRTEL', 'Airtel',           'AIRTIME',     '0802,0808,0812,0701,0708,0902,0907,0901,0912'),
            array('9MOBILE','9mobile',          'AIRTIME',     '0809,0817,0818,0908,0909'),
            array('MTN-DATA',    'MTN Data',    'DATA',        null),
            array('GLO-DATA',    'Glo Data',    'DATA',        null),
            array('AIRTEL-DATA', 'Airtel Data', 'DATA',        null),
            array('9MOBILE-DATA','9mobile Data','DATA',        null),
            // Smile sells its own data bundles; vendors that carry it (Bestdatanig
            // publishes SMILE_PLAN) had nowhere to import them before this row.
            array('SMILE-DATA',  'Smile Data',  'DATA',        null),
            array('DSTV',      'DSTV',              'CABLE',       null),
            array('GOTV',      'GOtv',              'CABLE',       null),
            array('STARTIMES', 'StarTimes',         'CABLE',       null),
            array('IKEDC',     'Ikeja Electric',    'ELECTRICITY', null),
            array('EKEDC',     'Eko Electric',      'ELECTRICITY', null),
            array('AEDC',      'Abuja Electric',    'ELECTRICITY', null),
            array('PHED',      'Port Harcourt Electric', 'ELECTRICITY', null),
            array('WAEC',      'WAEC',              'EXAM_PIN',    null),
            array('NECO',      'NECO',              'EXAM_PIN',    null),
            array('JAMB',      'JAMB',              'EXAM_PIN',    null),
            // Bestdatanig publishes NBAIS result-checker PINs next to WAEC/NECO;
            // with no network row the sync had nothing to import them into.
            array('NBAIS',     'NBAIS',             'EXAM_PIN',    null),
        );
    }

    private function seed_vtu_catalogue() {
        $sort = 0;
        $ids = array();
        foreach (self::vtu_catalogue() as $n) {
            $ids[$n[0]] = $this->upsert('vtu_networks', array('code' => $n[0]), array(
                'public_id'       => marvy_public_id(),
                'name'            => $n[1],
                'service_type'    => $n[2],
                'msisdn_prefixes' => $n[3],
                'is_active'       => 1,
                'sorting'         => $sort++,
            ));
        }

        // Variable-amount products: one per airtime network and per disco.
        foreach (self::vtu_catalogue() as $n) {
            if (!in_array($n[2], array('AIRTIME', 'ELECTRICITY'), TRUE)) continue;
            $is_airtime = $n[2] === 'AIRTIME';
            $this->upsert('vtu_products', array(
                'network_id'   => $ids[$n[0]],
                'service_type' => $n[2],
                'code'         => $n[0].'-'.$n[2],
            ), array(
                'public_id'        => marvy_public_id(),
                'name'             => $n[1].' '.($is_airtime ? 'Airtime' : 'Units'),
                'discount_percent' => $is_airtime ? '2.0000' : '1.0000',
                'min_amount'       => $is_airtime ? '50.00000000' : '500.00000000',
                'max_amount'       => $is_airtime ? '50000.00000000' : '100000.00000000',
                'is_active'        => 1,
            ));
        }

        // Fixed-price products: data bundles, cable packages, exam PINs.
        // Without these the Bundle/Package/PIN-type dropdowns render empty
        // on a fresh install — a network row alone is not buyable. Codes
        // equal the uppercased provider variation code, so a later provider
        // sync updates these rows in place instead of creating duplicates.
        // Priced at face value (zero margin), the same rule the catalogue
        // sync applies to a vendor's amount; an admin sets the real margin.
        foreach (self::vtu_fixed_products() as $p) {
            $this->upsert('vtu_products', array(
                'network_id'   => $ids[$p[0]],
                'service_type' => $p[1],
                'code'         => $p[2],
            ), array(
                'public_id'     => marvy_public_id(),
                'provider_code' => $p[3],
                'name'          => $p[4],
                'validity'      => $p[5],
                'face_value'    => $p[6],
                'price'         => $p[6],
                'provider_cost' => $p[6],
                'is_active'     => 1,
                'sorting'       => $sort++,
            ));
        }

        // Extended StandardVTU catalogue (all seeded inactive so operators
        // confirm vendor pricing and enable each service deliberately).
        foreach (self::standardvtu_networks() as $n) {
            $ids[$n[0]] = $this->upsert('vtu_networks', array('code' => $n[0]), array(
                'public_id'       => marvy_public_id(),
                'name'            => $n[1],
                'service_type'    => $n[2],
                'msisdn_prefixes' => $n[3],
                'is_active'       => in_array($n[0], self::vendor_catalogue_networks(), TRUE) ? 1 : 0,
                'sorting'         => $sort++,
            ));
        }

        foreach (self::standardvtu_products() as $p) {
            $this->upsert('vtu_products', array(
                'network_id'   => $ids[$p['network']],
                'service_type' => $p['service_type'],
                'code'         => $p['code'],
            ), array(
                'public_id'        => marvy_public_id(),
                'provider_code'    => $p['provider_code'] ?? null,
                'name'             => $p['name'],
                'validity'         => $p['validity'] ?? null,
                'face_value'       => $p['face_value'] ?? null,
                'price'            => $p['price'] ?? null,
                'provider_cost'    => $p['provider_cost'] ?? null,
                'discount_percent' => $p['discount_percent'] ?? '0.0000',
                'min_amount'       => $p['min_amount'] ?? null,
                'max_amount'       => $p['max_amount'] ?? null,
                'is_active'        => 0,
                'sorting'          => $sort++,
            ));
        }
    }

    /**
     * Extended networks a fixed-price vendor actually publishes, so they are
     * switched on instead of seeded off.
     *
     * A provider sync only asks for the price list of a network that is on:
     * NABTEB result-checker PINs are on Bestdatanig's price list, and with the
     * network seeded off those PINs could never arrive. Its products are still
     * seeded inactive and priced at cost, so nothing is sellable until an
     * operator reviews it. Everything else in the extended list stays off
     * until someone confirms the vendor that carries it.
     */
    public static function vendor_catalogue_networks() {
        return array('NABTEB');
    }

    /**
     * Additional VTU networks for StandardVTU's extended services and
     * missing discos/exam body (IBEDC, KEDCO, NABTEB). Seeded inactive.
     */
    public static function standardvtu_networks() {
        return array(
            // Missing existing-type networks
            array('IBEDC',        'Ibadan Electric',       'ELECTRICITY',  null),
            array('KEDCO',        'Kano Electric',         'ELECTRICITY',  null),
            array('JED',          'Jos Electric',          'ELECTRICITY',  null),
            array('BEDC',         'Benin Electric',        'ELECTRICITY',  null),
            array('KAEDCO',       'Kaduna Electric',       'ELECTRICITY',  null),
            array('NABTEB',       'NABTEB',                'EXAM_PIN',     null),
            // Recharge card PINs
            array('MTN-RPIN',     'MTN Recharge PIN',      'RECHARGE_PIN', null),
            array('GLO-RPIN',     'Glo Recharge PIN',      'RECHARGE_PIN', null),
            array('AIRTEL-RPIN',  'Airtel Recharge PIN',   'RECHARGE_PIN', null),
            array('9MOBILE-RPIN', '9mobile Recharge PIN',  'RECHARGE_PIN', null),
            // Data PINs / vouchers
            array('MTN-DPIN',     'MTN Data PIN',          'DATA_PIN',     null),
            array('GLO-DPIN',     'Glo Data PIN',          'DATA_PIN',     null),
            array('AIRTEL-DPIN',  'Airtel Data PIN',       'DATA_PIN',     null),
            array('9MOBILE-DPIN', '9mobile Data PIN',      'DATA_PIN',     null),
            // Bulk SMS
            array('BULK-SMS',     'Bulk SMS',              'BULK_SMS',     null),
            // Social media marketing via VTU
            array('SVT-IG',       'Instagram (SMM)',       'SMM',          null),
            array('SVT-FB',       'Facebook (SMM)',        'SMM',          null),
            array('SVT-YT',       'YouTube (SMM)',         'SMM',          null),
            array('SVT-TT',       'TikTok (SMM)',          'SMM',          null),
            // Betting wallet funding
            array('BET9JA',       'Bet9ja',                'BETTING',      null),
            array('SPORTYBET',    'SportyBet',             'BETTING',      null),
            array('1XBET',        '1xBet',                 'BETTING',      null),
            array('BETWAY',       'Betway',                'BETTING',      null),
            // Virtual cards
            array('VCARD-USD',    'USD Virtual Card',      'VIRTUAL_CARD', null),
            array('VCARD-NGN',    'NGN Virtual Card',      'VIRTUAL_CARD', null),
        );
    }

    /**
     * Starter product rows for StandardVTU's extended services and missing
     * discos/NABTEB. Every row is seeded inactive so admins price and enable
     * deliberately under Admin -> Catalogue.
     */
    public static function standardvtu_products() {
        $rows = array(
            array('network' => 'IBEDC', 'service_type' => 'ELECTRICITY', 'code' => 'IBEDC-ELECTRICITY',
                  'name' => 'Ibadan Electric Units', 'discount_percent' => '1.0000',
                  'min_amount' => '500.00000000', 'max_amount' => '100000.00000000'),
            array('network' => 'KEDCO', 'service_type' => 'ELECTRICITY', 'code' => 'KEDCO-ELECTRICITY',
                  'name' => 'Kano Electric Units', 'discount_percent' => '1.0000',
                  'min_amount' => '500.00000000', 'max_amount' => '100000.00000000'),
            array('network' => 'JED', 'service_type' => 'ELECTRICITY', 'code' => 'JED-ELECTRICITY',
                  'name' => 'Jos Electric Units', 'discount_percent' => '1.0000',
                  'min_amount' => '500.00000000', 'max_amount' => '100000.00000000'),
            array('network' => 'BEDC', 'service_type' => 'ELECTRICITY', 'code' => 'BEDC-ELECTRICITY',
                  'name' => 'Benin Electric Units', 'discount_percent' => '1.0000',
                  'min_amount' => '500.00000000', 'max_amount' => '100000.00000000'),
            array('network' => 'KAEDCO', 'service_type' => 'ELECTRICITY', 'code' => 'KAEDCO-ELECTRICITY',
                  'name' => 'Kaduna Electric Units', 'discount_percent' => '1.0000',
                  'min_amount' => '500.00000000', 'max_amount' => '100000.00000000'),
            array('network' => 'NABTEB', 'service_type' => 'EXAM_PIN', 'code' => 'NABTEB-PIN',
                  'provider_code' => 'nabteb', 'name' => 'NABTEB Result Checker PIN',
                  'face_value' => '2000.00000000', 'price' => '2000.00000000', 'provider_cost' => '2000.00000000'),
        );

        foreach (array('MTN-RPIN' => 'MTN', 'GLO-RPIN' => 'Glo', 'AIRTEL-RPIN' => 'Airtel', '9MOBILE-RPIN' => '9mobile') as $net => $label) {
            foreach (array(50, 100, 200, 300, 500, 1000) as $face) {
                $money = number_format($face, 8, '.', '');
                $rows[] = array(
                    'network'       => $net,
                    'service_type'  => 'RECHARGE_PIN',
                    'code'          => $net.'-'.$face,
                    'provider_code' => (string)$face,
                    'name'          => $label.' ₦'.$face.' Recharge PIN',
                    'face_value'    => $money,
                    'price'         => $money,
                    'provider_cost' => $money,
                );
            }
        }

        $dpin_starters = array(
            array('MTN-DPIN',     'MTN-DPIN-1GB',     'mtn-1gb',     'MTN 1GB Data PIN',     '700.00000000'),
            array('GLO-DPIN',     'GLO-DPIN-1GB',     'glo-1gb',     'Glo 1GB Data PIN',     '550.00000000'),
            array('AIRTEL-DPIN',  'AIRTEL-DPIN-1GB',  'airtel-1gb',  'Airtel 1GB Data PIN',  '650.00000000'),
            array('9MOBILE-DPIN', '9MOBILE-DPIN-1GB', '9mobile-1gb', '9mobile 1GB Data PIN', '600.00000000'),
        );
        foreach ($dpin_starters as $d) {
            $rows[] = array(
                'network'       => $d[0],
                'service_type'  => 'DATA_PIN',
                'code'          => $d[1],
                'provider_code' => $d[2],
                'name'          => $d[3],
                'validity'      => '30 days',
                'face_value'    => $d[4],
                'price'         => $d[4],
                'provider_cost' => $d[4],
            );
        }

        $rows[] = array(
            'network'       => 'BULK-SMS',
            'service_type'  => 'BULK_SMS',
            'code'          => 'BULK-SMS-STD',
            'provider_code' => 'bulk_sms',
            'name'          => 'Bulk SMS (per page / recipient)',
            'price'         => '6.00000000',
            'provider_cost' => null,
        );

        foreach (array('SVT-IG' => 'Instagram', 'SVT-FB' => 'Facebook', 'SVT-YT' => 'YouTube', 'SVT-TT' => 'TikTok') as $net => $label) {
            foreach (array('followers' => 'Followers', 'likes' => 'Likes', 'views' => 'Views', 'subscribers' => 'Subscribers') as $svc => $svc_label) {
                $rows[] = array(
                    'network'       => $net,
                    'service_type'  => 'SMM',
                    'code'          => $net.'-'.strtoupper($svc),
                    'provider_code' => $svc,
                    'name'          => $label.' '.$svc_label.' (per 1,000)',
                    'price'         => '1000.00000000',
                    'provider_cost' => null,
                );
            }
        }

        foreach (array('BET9JA' => 'Bet9ja', 'SPORTYBET' => 'SportyBet', '1XBET' => '1xBet', 'BETWAY' => 'Betway') as $net => $label) {
            $rows[] = array(
                'network'       => $net,
                'service_type'  => 'BETTING',
                'code'          => $net.'-FUND',
                'provider_code' => strtolower($net),
                'name'          => $label.' Wallet Funding',
                'price'         => '100.00000000',
                'provider_cost' => '0.00000000',
                'min_amount'    => '100.00000000',
                'max_amount'    => '100000.00000000',
            );
        }

        foreach (array(
            array('VCARD-USD', 'VCARD-USD-NEW', 'virtual', 'USD Virtual Card Issuance'),
            array('VCARD-NGN', 'VCARD-NGN-NEW', 'naira',   'NGN Virtual Card Issuance'),
        ) as $vc) {
            $rows[] = array(
                'network'       => $vc[0],
                'service_type'  => 'VIRTUAL_CARD',
                'code'          => $vc[1],
                'provider_code' => $vc[2],
                'name'          => $vc[3],
                'price'         => '1000.00000000',
                'provider_cost' => '0.00000000',
                'min_amount'    => '2000.00000000',
                'max_amount'    => '200000.00000000',
            );
        }

        return $rows;
    }

    /**
     * Fixed-price VTU products seeded so every network in vtu_catalogue()
     * has at least one buyable row: network code, service_type, our code,
     * provider variation code, name, validity, face value (= price, NGN).
     */
    public static function vtu_fixed_products() {
        return array(
            array('MTN-DATA',     'DATA',     'MTN-500MB',       'mtn-500mb',       'MTN 500MB / 30 days',     '30 days', '350.00000000'),
            array('MTN-DATA',     'DATA',     'MTN-1GB',         'mtn-1gb',         'MTN 1GB / 30 days',       '30 days', '700.00000000'),
            array('GLO-DATA',     'DATA',     'GLO-1GB',         'glo-1gb',         'Glo 1GB / 30 days',       '30 days', '550.00000000'),
            array('AIRTEL-DATA',  'DATA',     'AIRTEL-1GB',      'airtel-1gb',      'Airtel 1GB / 30 days',    '30 days', '650.00000000'),
            array('9MOBILE-DATA', 'DATA',     '9MOBILE-1GB',     '9mobile-1gb',     '9mobile 1GB / 30 days',   '30 days', '600.00000000'),
            array('DSTV',         'CABLE',    'DSTV-PADI',       'dstv-padi',       'DStv Padi',               '1 month', '2150.00000000'),
            array('DSTV',         'CABLE',    'DSTV-COMPACT',    'dstv-compact',    'DStv Compact',            '1 month', '7900.00000000'),
            array('GOTV',         'CABLE',    'GOTV-SMALLIE',    'gotv-smallie',    'GOtv Smallie',            '1 month', '1100.00000000'),
            array('STARTIMES',    'CABLE',    'STARTIMES-BASIC', 'startimes-basic', 'StarTimes Basic',         '1 month', '1500.00000000'),
            array('WAEC',         'EXAM_PIN', 'WAEC-PIN',        'waec-pin',        'WAEC Result Checker PIN', null,      '3500.00000000'),
            array('NECO',         'EXAM_PIN', 'NECO-PIN',        'neco-pin',        'NECO Result Checker PIN', null,      '2000.00000000'),
            array('JAMB',         'EXAM_PIN', 'JAMB-PIN',        'jamb-pin',        'JAMB Registration PIN',   null,      '4500.00000000'),
        );
    }

    /**
     * Virtual-number countries and services (§10, §11).
     *
     * Reference data only. Deliberately no `number_products`: a product needs
     * a price, and the price depends on what a vendor charges, which nobody
     * knows until a vendor is connected and synced. Seeding a priced product
     * would either invent a margin or ship something buyable for nothing —
     * the catalogue sync creates those rows, inactive, for an admin to price.
     */
    public static function number_countries() {
        return array(
            // code, name, dial prefix, flag
            array('NG', 'Nigeria',        '+234', '🇳🇬'),
            array('GH', 'Ghana',          '+233', '🇬🇭'),
            array('KE', 'Kenya',          '+254', '🇰🇪'),
            array('ZA', 'South Africa',   '+27',  '🇿🇦'),
            array('GB', 'United Kingdom', '+44',  '🇬🇧'),
            array('US', 'United States',  '+1',   '🇺🇸'),
            array('IN', 'India',          '+91',  '🇮🇳'),
        );
    }

    public static function number_services() {
        return array(
            array('WHATSAPP',  'WhatsApp'),
            array('TELEGRAM',  'Telegram'),
            array('FACEBOOK',  'Facebook'),
            array('INSTAGRAM', 'Instagram'),
            array('GOOGLE',    'Google'),
            array('TWITTER',   'X (Twitter)'),
            array('TIKTOK',    'TikTok'),
            array('DISCORD',   'Discord'),
            array('UBER',      'Uber'),
            array('AMAZON',    'Amazon'),
            array('OTHER',     'Any other service'),
        );
    }

    private function seed_number_catalogue() {
        $sort = 0;
        foreach (self::number_countries() as $c) {
            $this->upsert('number_countries', array('code' => $c[0]), array(
                'public_id'   => marvy_public_id(),
                'name'        => $c[1],
                'dial_prefix' => $c[2],
                'flag_emoji'  => $c[3],
                'is_active'   => 1,
                'sorting'     => $sort++,
            ));
        }

        $sort = 0;
        foreach (self::number_services() as $s) {
            $this->upsert('number_services', array('code' => $s[0]), array(
                'public_id' => marvy_public_id(),
                'name'      => $s[1],
                'is_active' => 1,
                'sorting'   => $sort++,
            ));
        }
    }

    /**
     * What identity lookups the panel sells (§22).
     *
     * Prices are left NULL on purpose. Every other reference table in the
     * panel seeds a working price, but a KYC lookup has a real per-query cost
     * that depends on the contract you signed with the vendor, and a guessed
     * default here would either sell below cost or look like a considered
     * number. The products seed inactive-with-no-price; Identity_product_model
     * ::active() hides unpriced rows, so the storefront stays empty until an
     * operator sets a price they have actually agreed. Same rule as a
     * catalogue sync, which also never invents a price.
     */
    public static function identity_products() {
        return array(
            // code, name, id_type, lookup_field, provider_code, description
            array('NIN_BASIC', 'NIN verification', 'NIN', 'IDENTIFIER', 'kyc/nin',
                  'Confirm a National Identification Number and return the registered name, date of birth and gender.'),
            // provider_code is relative to Dojah's documented API root
            // (/api/v1) — the adapter joins it. BVN's documented lookup is
            // /kyc/bvn/full; phone lookups are /kyc/phone_number/basic for
            // every id type (docs.dojah.io, API reference).
            array('BVN_BASIC', 'BVN verification', 'BVN', 'IDENTIFIER', 'kyc/bvn/full',
                  'Confirm a Bank Verification Number against the NIBSS record.'),
            array('NIN_PHONE', 'Identity by phone number', 'NIN', 'PHONE', 'kyc/phone_number/basic',
                  'Find the identity registered to a Nigerian phone number.'),
        );
    }

    private function seed_identity_catalogue() {
        $sort = 0;
        foreach (self::identity_products() as $p) {
            $this->upsert('identity_products', array('code' => $p[0]), array(
                'public_id'     => marvy_public_id(),
                'name'          => $p[1],
                'id_type'       => $p[2],
                'lookup_field'  => $p[3],
                'provider_code' => $p[4],
                'description'   => $p[5],
                'is_active'     => 0,
                'sorting'       => $sort++,
            ));
        }
    }

    /**
     * Gift card brands (§23).
     *
     * Brands only. Deliberately no `giftcard_products`, for the same reason
     * there are no seeded `number_products`: a denomination needs a price, and
     * the price depends on the FX rate and the discount a vendor gives you,
     * which nobody knows until a vendor is connected and synced. Seeding a
     * priced $25 Amazon card would either invent a margin or — because the
     * naira/dollar rate moves — ship something sold well below cost.
     *
     * The brands are worth seeding because they are stable, they carry the
     * redeem instructions, and they give the catalogue sync something to
     * attach imported denominations to rather than inventing brand names from
     * vendor product strings.
     */
    public static function giftcard_brands() {
        return array(
            // code, name, redeem instructions
            array('AMAZON', 'Amazon',
                  'Go to amazon.com/redeem and enter the claim code to add it to your Amazon balance.'),
            array('APPLE', 'App Store & iTunes',
                  'Go to apple.com/redeem, or open the App Store, tap your profile and choose Redeem Gift Card.'),
            array('GOOGLE_PLAY', 'Google Play',
                  'Open the Google Play Store, tap your profile, choose Payments & subscriptions, then Redeem code.'),
            array('STEAM', 'Steam',
                  'Open Steam, choose Games then Redeem a Steam Wallet Code, and enter the code.'),
            array('NETFLIX', 'Netflix',
                  'Go to netflix.com/redeem and enter the code to add it to your Netflix account.'),
            array('SPOTIFY', 'Spotify',
                  'Go to spotify.com/redeem and enter the code to add Premium time to your account.'),
            array('XBOX', 'Xbox',
                  'Sign in at redeem.microsoft.com and enter the 25-character code.'),
            array('PLAYSTATION', 'PlayStation Store',
                  'Sign in to PlayStation Store, choose Redeem Codes, and enter the 12-digit code.'),
        );
    }

    private function seed_giftcard_catalogue() {
        $sort = 0;
        foreach (self::giftcard_brands() as $b) {
            $this->upsert('giftcard_brands', array('code' => $b[0]), array(
                'public_id'           => marvy_public_id(),
                'name'                => $b[1],
                'redeem_instructions' => $b[2],
                'is_active'           => 1,
                'sorting'             => $sort++,
            ));
        }
    }

    public static function default_settings() {
        return array(
            // general
            array('site_name','Windels Social Panel','general',1),
            array('site_tagline','Your trusted partner for Airtime, Data, Bills, Gift Cards & Crypto','general',1),
            array('support_email','admin@windelssocialpanel.com','general',1),
            array('maintenance_mode',FALSE,'general',1),
            // homepage / appearance
            array('active_homepage','AURORA','homepage',1),
            array('brand_primary_color','#1877f2','branding',1),
            array('brand_logo_url',NULL,'branding',1),
            array('brand_favicon_url',NULL,'branding',1),
            array('default_theme','system','branding',1),
            // Social channels — the footer buttons. The platform home pages
            // are the shipped defaults: every button renders and none is a
            // dead link until the operator points them at the panel's real
            // profiles (Admin → Settings → Social channels). Clearing a value
            // hides that channel's button.
            array('social_facebook_url','https://www.facebook.com/','social',1),
            array('social_instagram_url','https://www.instagram.com/','social',1),
            array('social_whatsapp_url','https://www.whatsapp.com/','social',1),
            array('social_x_url','https://x.com/','social',1),
            array('social_linkedin_url','https://www.linkedin.com/','social',1),
            array('social_telegram_url','https://t.me/','social',1),
            array('social_youtube_url','https://www.youtube.com/','social',1),
            // tracking / analytics
            array('facebook_pixel_id','','tracking',0),
            // currency
            array('base_currency','NGN','currency',1),
            array('currency_display','symbol','currency',1),
            // orders
            array('min_deposit','500.00000000','payments',1),
            array('max_deposit','5000000.00000000','payments',1),
            array('order_auto_submit',TRUE,'orders',0),
            array('partial_refund_enabled',TRUE,'orders',0),
            array('refill_window_days','30','orders',0),
            array('service_stuck_minutes','60','orders',0),
            array('service_abandon_hours','24','orders',0),
            array('refill_abandon_hours','168','orders',0),
            // security
            array('registration_enabled',TRUE,'security',1),
            // First login on a fresh cPanel import must reach /dashboard and
            // /admin without an inbox or an authenticator app. Operators turn
            // these back on from Admin → Settings after they have signed in.
            array('email_verification_required',FALSE,'security',0),
            // Reap registrations that never confirmed their address. Off on a
            // fresh install: deletion is irreversible, so the operator opts in
            // from Admin → Settings once they require verification.
            array('unverified_account_purge_enabled',FALSE,'security',0),
            array('unverified_account_purge_days',5,'security',0),
            array('admin_mfa_required',FALSE,'security',0),
            // Every transaction PIN — new or already set — is replaced with a
            // fresh random one after this many hours (CronWorkers::pin_rotation).
            array('pin_auto_rotation_enabled',TRUE,'security',0),
            array('pin_rotation_hours',24,'security',0),
            // New accounts start with a working PIN instead of meeting the
            // PIN screen only when their first wallet action is refused.
            array('pin_issue_at_signup',TRUE,'security',0),
            array('api_enabled',TRUE,'security',1),
            // affiliate
            array('referral_commission_percent','5.0000','affiliate',1),
            array('referral_commission_scope','LIFETIME','affiliate',1),
            array('referral_hold_hours',24,'affiliate',0),
            array('referral_min_payout','100.00000000','affiliate',0),
            // identity / KYC (§22). Retention is a setting rather than a
            // constant because the right number is a legal answer, not an
            // engineering one, and it differs by jurisdiction.
            array('identity_retention_days',30,'identity',0),
            // gift cards (§23). The sender name printed on the vendor's
            // receipt: it is what the recipient sees the card came from, so it
            // is a branding decision rather than a constant.
            array('giftcard_sender_name','Windels Social Panel','giftcards',0),
            // Marketplace policy is snapshotted onto each order at purchase,
            // so later policy edits never rewrite an existing escrow split.
            array('marketplace_auto_release_hours',72,'marketplace',0),
        );
    }

    private function seed_settings() {
        foreach (self::default_settings() as $s) {
            list($key, $value, $category, $public) = $s;
            $this->insert_once('settings', array('setting_key'=>$key), array(
                'setting_value' => json_encode(array('value'=>$value)),
                'category'      => $category,
                'is_public'     => $public,
            ));
        }
    }

    /** Default shelves for the platform storefront; staff manage them in admin. */
    private function seed_marketplace_categories() {
        $defaults = array(
            array('Digital goods',   'DIGITAL_GOODS', 0),
            array('Gaming',          'GAMING',        1),
            array('Accounts',        'ACCOUNTS',      2),
            array('Software & keys', 'SOFTWARE_KEYS', 3),
        );
        foreach ($defaults as $d) {
            list($name, $slug, $sort) = $d;
            $this->insert_once('marketplace_categories', array('slug'=>$slug), array(
                'public_id'  => marvy_public_id(),
                'name'       => $name,
                'status'     => 'ACTIVE',
                'sort_order' => $sort,
                'created_at' => $this->now(),
                'updated_at' => $this->now(),
            ));
        }
    }

    private function seed_feature_flags() {
        $flags = array(
            array('demo_mode', FALSE, 'Read-only demo data + blocked mutations (APP_ENV=demo)'),
            array('dripfeed', TRUE, 'Drip-feed orders'),
            array('subscriptions', TRUE, 'Subscription orders'),
            array('mass_order', TRUE, 'Mass order form'),
            array('reseller_api', TRUE, '/api/v1 reseller API'),
            array('affiliate_program', TRUE, 'Referral commissions'),
            array('marketplace', TRUE, 'Moderated customer marketplace and escrow'),
            array('tickets', TRUE, 'Support ticket system'),
            array('blog', TRUE, 'Public blog'),
        );
        foreach ($flags as $f) {
            $this->insert_once('feature_flags', array('flag_key'=>$f[0]), array(
                'enabled'     => $f[1] ? 1 : 0,
                'description' => $f[2],
            ));
        }
    }

    private function seed_payment_methods() {
        // All gateways disabled by default — credentials come from env, never the repo (§81/§62).
        $methods = array(
            array('manual','Manual / Bank Transfer','MANUAL',1,10),
            array('stripe','Stripe','STRIPE',0,20),
            array('paypal','PayPal','PAYPAL',0,30),
            array('paystack','Paystack','PAYSTACK',0,40),
            array('flutterwave','Flutterwave','FLUTTERWAVE',0,50),
            array('razorpay','Razorpay','RAZORPAY',0,60),
            array('coinpayments','CoinPayments','COINPAYMENTS',0,70),
            // Bitcoin via Blockonomics. Inactive until an operator supplies an
            // API key and callback secret; the adapter refuses to initiate
            // without them, so activating it early cannot take a payment it
            // has no way to confirm.
            array('blockonomics','Bitcoin (BTC)','BLOCKONOMICS',0,15),
            // Nigerian bank transfer via Fundsvera. Inactive until the operator
            // supplies API keys; the adapter refuses to initiate without them.
            array('fundsvera','Bank Transfer','FUNDSVERA',0,12),
        );
        foreach ($methods as $m) {
            $this->insert_once('payment_methods', array('code'=>$m[0]), array(
                'public_id'  => $this->pid(),
                'name'       => $m[1],
                'type'       => $m[2],
                'is_active'  => $m[3],
                'sorting'    => $m[4],
                'min_amount' => '500.00000000',
                'max_amount' => '5000000.00000000',
                'currencies' => json_encode(array('NGN')),
            ));
        }
    }

    private function seed_email_templates() {
        // readable_text() lives on MailService; the seeder runs from the CLI
        // where libraries are not autoloaded.
        if (!class_exists('MailService', false)) {
            require_once APPPATH.'libraries/MailService.php';
        }
        $templates = array(
            array('auth.verify_email', 'Verify your {{site_name}} account',
                '<p>Hi {{username}},</p>'
                .'<p>Welcome to {{site_name}}. Please confirm your email address to unlock your dashboard:</p>'
                .'<p><a href="{{verify_url}}">Verify my email address</a></p>'
                .'<p>Verification is required before you can add funds, place orders or use any part of your account.</p>'
                .'<p><strong>Important:</strong> accounts that are not verified within {{deletion_days}} days of '
                .'registration are deleted automatically. If the link above has expired, sign in and request a new one.</p>'
                .'<p>If you did not create this account you can ignore this message.</p>',
                array('site_name','username','verify_url','deletion_days')),
            array('auth.password_reset', 'Reset your {{site_name}} password',
                '<p>Hi {{username}},</p><p>Use the link below to set a new password. It expires in 60 minutes.</p><p><a href="{{reset_url}}">Reset password</a></p>',
                array('site_name','username','reset_url')),
            array('order.completed', 'Order {{order_id}} completed',
                '<p>Your order <strong>{{order_id}}</strong> for {{service_name}} is complete.</p><p>Quantity: {{quantity}} · Charge: {{charge}}</p>',
                array('order_id','service_name','quantity','charge')),
            array('order.partial', 'Order {{order_id}} partially delivered',
                '<p>Order <strong>{{order_id}}</strong> was partially delivered. {{remains}} units were not delivered and {{refund_amount}} has been refunded to your wallet.</p>',
                array('order_id','remains','refund_amount')),
            array('payment.credited', 'Wallet credited: {{amount}}',
                '<p>We received your payment of {{amount}}. Your new balance is {{balance}}.</p>',
                array('amount','balance')),
            array('ticket.replied', 'Support ticket {{ticket_id}} updated',
                '<p>Our team replied to your ticket <strong>{{subject}}</strong>.</p><p><a href="{{ticket_url}}">View ticket</a></p>',
                array('ticket_id','subject','ticket_url')),
            // Digital-product delivery (shop listings with a file attached).
            // Points at My Downloads rather than embedding a download token:
            // tokens expire and email forwards, but the page re-issues a
            // fresh signed link on demand.
            array('shop.digital_ready', 'Your download is ready: {{product}}',
                '<p>Hi {{username}},</p><p>Your purchase <strong>{{product}}</strong> (order {{order_id}}) is ready.</p><p><a href="{{downloads_url}}">Download it from My Downloads</a> — you can issue a fresh download link there at any time.</p>',
                array('username','product','order_id','downloads_url')),
            // Reply starters for the contact inbox (Admin → Messages). The
            // operator edits them here and picks them when answering a
            // visitor; {{reply}} is where the typed answer lands.
            array('contact.reply_general', 'Re: {{subject}}',
                '<p>Hi {{name}},</p><p>Thanks for contacting {{site_name}} — here is where that stands.</p><p>{{reply}}</p><p>If anything above is unclear, just answer this email.</p>',
                array('name','subject','site_name','reply')),
            array('contact.reply_order', 'Re: {{subject}} — your order',
                '<p>Hi {{name}},</p><p>Thanks for the details about your order.</p><p>{{reply}}</p><p>You can follow the order from Dashboard → Orders; include the order ID (the short code starting with a hash) if you write back.</p>',
                array('name','subject','site_name','reply')),
            array('contact.reply_billing', 'Re: {{subject}} — your payment',
                '<p>Hi {{name}},</p><p>Thanks for reaching out about your payment.</p><p>{{reply}}</p><p>Payments are credited to your wallet balance as soon as they are verified — you can watch the balance from Dashboard → Wallet.</p>',
                array('name','subject','site_name','reply')),
        );
        // Emails added after the first release ship inside MailService so an
        // existing install can send them without re-seeding; a fresh install
        // gets them here as editable rows.
        foreach (MailService::builtin_templates() as $key => $t) {
            $templates[] = array($key, $t[0], $t[1], $t[2]);
        }
        foreach ($templates as $t) {
            $this->insert_once('email_templates', array('template_key'=>$t[0]), array(
                'subject'   => $t[1],
                'body_html' => $t[2],
                // Link-preserving flatten. A bare strip_tags() keeps the
                // anchor TEXT and drops the href, so the plain-text part of
                // the password-reset mail said "Reset password" with no URL
                // anywhere in it — unusable for any recipient whose client
                // renders the text alternative.
                'body_text' => MailService::readable_text($t[2]),
                'variables' => json_encode($t[3]),
                'is_active' => 1,
            ));
        }
    }

    private function seed_faqs() {
        $faqs = array(
            array('How fast are orders delivered?', 'Most services start within minutes. Each service card shows its average start time; drip-feed orders follow the interval you choose. The panel does not guarantee a completion time.', 'orders', 10),
            array('How do I add funds?', 'Open Dashboard → Add Funds, pick a payment method the operator has enabled, and follow checkout. Your wallet is credited after the payment is verified.', 'payments', 20),
            array('What is a partial order?', 'If a provider delivers only part of the quantity, the order is marked PARTIAL and the undelivered portion is refunded to your wallet when partial refunds are enabled.', 'orders', 30),
            array('Do you offer an API for resellers?', 'Yes. Create an API key in Dashboard → API and call /api/v1 with the X-Api-Key header. Full docs are at /api/docs.', 'api', 40),
            array('Can I get a refill?', 'Services marked "Refill" support refill requests from the order detail page within the refill window.', 'orders', 50),
            array('What is Windels Social Panel?', 'A prepaid reseller platform for SMM services, Nigerian VTU, virtual numbers, identity lookups, gift cards and a platform-owned marketplace.', 'general', 5),
            array('Can I withdraw wallet funds?', 'The wallet is a spending balance for purchases on this panel.', 'payments', 25),
            array('How do I contact support?', 'Signed-in customers should open a ticket. Visitors can use the contact form. Include the public order ID.', 'support', 60),
            array('Is the site assistant a cloud AI?', 'No. It is an embedded operational engine. It does not call a third-party AI API and cannot place orders for you.', 'general', 70),
            array('Where do staff sign in?', 'Use /admin/login. Customer accounts are refused after the password check.', 'general', 80),
        );
        foreach ($faqs as $f) {
            $this->insert_once('faqs', array('question'=>$f[0]), array(
                'answer'=>$f[1], 'category'=>$f[2], 'sorting'=>$f[3], 'is_active'=>1,
            ));
        }
    }
}
