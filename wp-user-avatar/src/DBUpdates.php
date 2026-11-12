<?php

namespace ProfilePress\Core;

use ProfilePress\Core\Classes\ExtensionManager;
use ProfilePress\Core\Membership\DigitalProducts\UploadHandler;
use ProfilePress\Core\RegisterActivation\CreateDBTables;
use ProfilePress\Libsodium\Licensing\Licensing;

class DBUpdates
{
    public static $instance;

    const DB_VER = 18;

    public function init_options()
    {
        add_option('ppress_db_ver', 0);
    }

    public function maybe_update()
    {
        $this->init_options();

        if (get_option('ppress_db_ver', 0) >= self::DB_VER) {
            return;
        }

        // update plugin
        $this->update();
    }

    public function update()
    {
        // no PHP timeout for running updates
        set_time_limit(0);

        // this is the current database schema version number
        $current_db_ver = get_option('ppress_db_ver', 0);

        // this is the target version that we need to reach
        $target_db_ver = self::DB_VER;

        // run update routines one by one until the current version number
        // reaches the target version number
        while ($current_db_ver < $target_db_ver) {
            // increment the current db_ver by one
            $current_db_ver++;

            // each db version will require a separate update function
            $update_method = "update_routine_{$current_db_ver}";

            if (method_exists($this, $update_method)) {
                call_user_func(array($this, $update_method));
            }
        }

        // update the option in the database, so that this process can always
        // pick up where it left off
        update_option('ppress_db_ver', $current_db_ver);
    }

    public function update_routine_1()
    {
        $a                           = get_option(ExtensionManager::DB_OPTION_NAME, []);
        $a[ExtensionManager::PAYPAL] = 'true';
        update_option(ExtensionManager::DB_OPTION_NAME, $a);
    }

    public function update_routine_2()
    {
        global $wpdb;

        $table1 = DBTables::orders_db_table();
        $table2 = DBTables::subscriptions_db_table();
        $table3 = DBTables::customers_db_table();

        $wpdb->query("ALTER TABLE $table1 CHANGE date_created date_created datetime NOT NULL;");
        $wpdb->query("ALTER TABLE $table2 CHANGE created_date created_date datetime NOT NULL;");
        $wpdb->query("ALTER TABLE $table3 CHANGE date_created date_created datetime NOT NULL;");
    }

    public function update_routine_3()
    {
        global $wpdb;

        $table  = DBTables::coupons_db_table();
        $table2 = DBTables::subscription_plans_db_table();

        $wpdb->query("ALTER TABLE $table CHANGE type coupon_type varchar(50) NULL;");
        $wpdb->query("ALTER TABLE $table2 ADD COLUMN order_note text NULL AFTER description;");
    }

    public function update_routine_4()
    {
        global $wpdb;

        $table = DBTables::subscription_plans_db_table();

        $wpdb->query("ALTER TABLE $table ADD COLUMN user_role varchar(50) NULL AFTER description;");
    }

    public function update_routine_5()
    {
        UploadHandler::get_instance()->create_protection_files(true);

        flush_rewrite_rules();

        if (class_exists('\ProfilePress\Libsodium\Licensing\Licensing')) {

            $response = Licensing::get_instance()->license_control_instance()->check_license();

            if (is_wp_error($response)) return false;

            if ( ! empty($response->license)) {
                if ($response->license == 'valid') {
                    update_option('ppress_license_status', 'valid');
                    update_option('ppress_license_expired_status', 'false');
                } else {
                    if (in_array($response->license, ['expired', 'disabled'])) {
                        update_option('ppress_license_expired_status', 'true');
                    }
                    update_option('ppress_license_status', 'invalid');
                }
            }
        }
    }

    public function update_routine_6()
    {
        $a                           = get_option(ExtensionManager::DB_OPTION_NAME);
        $a[ExtensionManager::MOLLIE] = 'true';
        update_option(ExtensionManager::DB_OPTION_NAME, $a);
    }

    public function update_routine_7()
    {
        // updates run on plugins_loaded; translating before init triggers _load_textdomain_just_in_time notice.
        $callback = function () {
            ppress_update_settings('wordpresscom_button_label', esc_html__('Sign in with WordPress.com', 'wp-user-avatar'));
            ppress_update_settings('yahoo_button_label', esc_html__('Sign in with Yahoo', 'wp-user-avatar'));
            ppress_update_settings('microsoft_button_label', esc_html__('Sign in with Microsoft', 'wp-user-avatar'));
            ppress_update_settings('amazon_button_label', esc_html__('Sign in with Amazon', 'wp-user-avatar'));
        };

        did_action('init') ? $callback() : add_action('init', $callback);
    }

    public function update_routine_8()
    {
        $a                            = get_option(ExtensionManager::DB_OPTION_NAME);
        $a[ExtensionManager::RECEIPT] = 'true';
        update_option(ExtensionManager::DB_OPTION_NAME, $a);
    }

    public function update_routine_9()
    {
        global $wpdb;

        $table = DBTables::coupons_db_table();

        $wpdb->query("ALTER TABLE $table ADD COLUMN is_onetime_use enum('true','false') NOT NULL DEFAULT 'false' AFTER coupon_type;");
    }

    public function update_routine_10()
    {
        global $wpdb;

        $table = DBTables::profile_fields_db_table();

        if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table))) {
            // Table exists, proceed with altering the table
            $wpdb->query("ALTER TABLE $table CHANGE options options longtext NULL;");
        }
    }

    public function update_routine_11()
    {
        $linkedin_api_version = ppress_get_setting('linkedin_api_version', '');

        if (empty($linkedin_api_version)) {
            ppress_update_settings('linkedin_api_version', 'deprecated');
        }
    }

    public function update_routine_12()
    {
        global $wpdb;

        $table = DBTables::passwordless_login_db_table();

        // because this db updated might trigger if pro plugin isn't active, i had to also ensure the schema change below
        // was added to the CREATE table definition in the pro plugin folder/archive to ensure the update is always present
        // this will take care of for when a site already has pro and lite plugins active
        if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table))) {
            $wpdb->query("ALTER TABLE $table CHANGE id id bigint(20) unsigned NOT NULL AUTO_INCREMENT;");
            $wpdb->query("ALTER TABLE $table CHANGE user_id user_id bigint(20) unsigned NOT NULL;");
        }
    }

    public function update_routine_13()
    {
        $db = get_option(ExtensionManager::DB_OPTION_NAME, []);

        if (in_array('true', [ppress_var($db, 'join_buddypress_groups'), ppress_var($db, 'buddypress_sync')])) {
            $db['buddypress'] = 'true';
            update_option(ExtensionManager::DB_OPTION_NAME, $db);
        }
    }

    public function update_routine_14()
    {
        $recaptcha_site_key = ppress_settings_by_key('recaptcha_site_key');

        if ( ! empty($recaptcha_site_key)) {
            ppress_update_settings('recaptcha_api_platform', 'classic');
        }
    }

    public function update_routine_15()
    {
        // registers the new My Account "login-activity" endpoint. Deferred because updates run before rewrite rules and endpoints are set up.
        add_action('init', 'flush_rewrite_rules', 99999);
    }

    /**
     * SubscriptionEntity::update_meta() used to insert a duplicate row when the stored value was empty or "0", and
     * get_meta() kept returning the oldest row. Keep only the newest row per subscription and meta key.
     */
    public function update_routine_16()
    {
        global $wpdb;

        $table = Base::meta_data_db_table();

        $wpdb->query(
            "DELETE older FROM $table older
            INNER JOIN $table newer ON older.flag = newer.flag AND older.meta_key = newer.meta_key AND older.id < newer.id
            WHERE older.flag LIKE 'sbmeta\\_%'"
        );
    }

    /**
     * Creates the LMS (course builder) tables and registers the course/lesson permalinks.
     */
    public function update_routine_17()
    {
        CreateDBTables::membership_db_make();

        add_action('init', 'flush_rewrite_rules', 99999);
    }

    /**
     * Relinks orders that lost their subscription: ppress_subscribe_user_to_plan() (Orders → Add Order, the
     * WooCommerce integration) saved them with subscription_id 0 since 4.18, until OrderEntity::save() stopped saving
     * cached copies over them. Without the link, the subscription had no completed orders and couldn't change plans.
     *
     * Each such order is its subscription's parent order, for the same customer.
     */
    public function update_routine_18()
    {
        global $wpdb;

        $orders        = DBTables::orders_db_table();
        $subscriptions = DBTables::subscriptions_db_table();

        $pairs = $wpdb->get_results(
            "SELECT o.id AS order_id, MIN(s.id) AS subscription_id
            FROM $orders o
            INNER JOIN $subscriptions s ON s.parent_order_id = o.id AND s.customer_id = o.customer_id
            WHERE o.subscription_id = 0
            GROUP BY o.id"
        );

        foreach ((array)$pairs as $pair) {
            $wpdb->update(
                $orders,
                ['subscription_id' => (int)$pair->subscription_id],
                ['id' => (int)$pair->order_id, 'subscription_id' => 0],
                ['%d'],
                ['%d', '%d']
            );
        }

        // orders cached earlier in this request still have the old value.
        ppress_cache_transform_flush('order_factory_');
    }

    public static function get_instance()
    {
        if ( ! isset(self::$instance)) {
            self::$instance = new self();
        }

        return self::$instance;
    }
}