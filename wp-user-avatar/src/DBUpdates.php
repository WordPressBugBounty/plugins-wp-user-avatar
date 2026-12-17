<?php

namespace ProfilePress\Core;

use ProfilePress\Core\Classes\ExtensionManager;
use ProfilePress\Core\Membership\DigitalProducts\UploadHandler;
use ProfilePress\Core\RegisterActivation\CreateDBTables;
use ProfilePress\Libsodium\Licensing\Licensing;

class DBUpdates
{
    public static $instance;

    const DB_VER = 22;

    /** returned by an update routine that must run again later */
    const NOT_DONE = 'ppress_db_update_not_done';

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
                // a routine returning NOT_DONE isn't done (another request is running it, or it failed and waits to be
                // retried): stop before it, so it runs again on a later request.
                if (self::NOT_DONE === call_user_func(array($this, $update_method))) {
                    $current_db_ver--;
                    break;
                }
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
        \ProfilePress\Core\Membership\Repositories\OrderRepository::flush_cache();
    }

    /**
     * Adds the session_expiry index to the sessions table, used by the expired-session cleanup.
     */
    public function update_routine_19()
    {
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');

        dbDelta(CreateDBTables::sessions_table_sql());
    }

    /**
     * Indexes the orders table's subscription_id, and the order meta table, which had none: looking up a
     * subscription's orders, or an order's meta, read the whole table.
     */
    const INDEX_UPDATE_LOCK = 'ppress_db_update_20_lock';
    const INDEX_UPDATE_RETRY = 'ppress_db_update_20_retry_at';
    /** the last failed attempt: ['time' => int, 'errors' => [['sql' => string, 'error' => string], ...]] */
    const INDEX_UPDATE_ERROR = 'ppress_db_update_20_error';
    /** the admin notice about it (AdminNotices::db_index_update_failed()), shown again after each failed attempt */
    const INDEX_UPDATE_NOTICE = 'ppress-db-index-update-failed';

    /** @var array the indexes that couldn't be added in this request, see INDEX_UPDATE_ERROR */
    protected $index_errors = [];

    /**
     * Adds the orders and order meta indexes. On a large table an ALTER can take minutes and every admin request runs
     * the update until it's done, so only one request runs it at a time; and it only counts as done once the indexes
     * exist. If adding one fails, it's tried again a day later rather than on every request.
     *
     * @return true|string NOT_DONE while not done.
     */
    public function update_routine_20()
    {
        // autoloaded, so waiting for the retry costs no query.
        if ((int)get_option(self::INDEX_UPDATE_RETRY, 0) > time()) return self::NOT_DONE;

        if ( ! add_option(self::INDEX_UPDATE_LOCK, time(), '', 'no')) {
            // another request is adding them; a lock left by a request that died is taken over after an hour.
            if ((int)get_option(self::INDEX_UPDATE_LOCK) > time() - HOUR_IN_SECONDS) return self::NOT_DONE;
            update_option(self::INDEX_UPDATE_LOCK, time(), 'no');
        }

        $this->index_errors = [];

        try {
            $done = $this->add_index_if_missing(DBTables::orders_db_table(), 'subscription_id', 'subscription_id');
            $done = $this->add_index_if_missing(DBTables::order_meta_db_table(), 'ppress_order_id', 'ppress_order_id') && $done;
            $done = $this->add_index_if_missing(DBTables::order_meta_db_table(), 'meta_key', 'meta_key(191)') && $done;
        } finally {
            delete_option(self::INDEX_UPDATE_LOCK);
        }

        if ($done) {
            delete_option(self::INDEX_UPDATE_RETRY);
            delete_option(self::INDEX_UPDATE_ERROR);
        } else {
            update_option(self::INDEX_UPDATE_RETRY, time() + DAY_IN_SECONDS, 'yes');
            // later updates wait behind this one, so admins are told (see AdminNotices::db_index_update_failed()).
            update_option(self::INDEX_UPDATE_ERROR, ['time' => time(), 'errors' => $this->index_errors], 'no');
            // a dismissed notice shows again after each failed attempt.
            if (class_exists('\ProfilePressVendor\PAnD')) {
                \ProfilePressVendor\PAnD::set_admin_notice_cache(self::INDEX_UPDATE_NOTICE, 0);
            }
        }

        return $done ? true : self::NOT_DONE;
    }

    /**
     * Re-cleans LMS course reviews saved before Reviews::sanitize_content() stripped markup: they could hold markup
     * that the admin Comments screen turned into live elements (stored XSS). Writes straight to the table so no
     * comment hooks (e.g. rating recalculation) run, and only rows that change are written.
     */
    public function update_routine_21()
    {
        global $wpdb;

        $last_id = 0;

        do {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT comment_ID, comment_content FROM $wpdb->comments WHERE comment_type = %s AND comment_ID > %d ORDER BY comment_ID ASC LIMIT 500",
                \ProfilePress\Core\LMS\Community\Reviews::COMMENT_TYPE,
                $last_id
            ));

            foreach ($rows as $row) {
                $last_id = (int)$row->comment_ID;
                $clean   = \ProfilePress\Core\LMS\Community\Reviews::sanitize_content($row->comment_content);

                if ($clean === $row->comment_content) continue;

                $wpdb->update($wpdb->comments, ['comment_content' => $clean], ['comment_ID' => $last_id]);
                clean_comment_cache($last_id);
            }
        } while (count($rows) === 500);
    }

    /**
     * Elementor's element cache could hold the HTML of elements restricted with ProfilePress, as rendered for whoever
     * viewed them first, and served it to every visitor (see ElementorRestriction::is_dynamic_content()). Deletes it
     * so it's rebuilt with restricted elements rendered per visitor; Elementor rebuilds it on the next page view.
     */
    public function update_routine_22()
    {
        delete_post_meta_by_key('_elementor_element_cache');
    }

    /**
     * @param string $table
     * @param string $index index name
     * @param string $columns column list, e.g. "meta_key(191)"
     *
     * @return bool whether the index is there now (or the table doesn't exist yet).
     */
    protected function add_index_if_missing($table, $index, $columns)
    {
        global $wpdb;

        // the table may not exist yet on a fresh install; CreateDBTables adds the index there.
        // case-insensitive: with lower_case_table_names=1 the server reports the name in lower case.
        $found = (string)$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));

        if (0 !== strcasecmp($found, $table)) return true;

        $existing = $wpdb->get_results($wpdb->prepare("SHOW INDEX FROM `$table` WHERE Key_name = %s", $index));

        if ( ! empty($existing)) return true;

        $sql = "ALTER TABLE `$table` ADD INDEX `$index` ($columns)";

        // two admin requests running the update at once: the second ALTER fails with a harmless duplicate key name.
        $suppress = $wpdb->suppress_errors(true);
        $wpdb->query($sql);
        $error = (string)$wpdb->last_error;
        $wpdb->suppress_errors($suppress);

        if ('' === $error) return true;

        // any other failure (e.g. no permission to alter the table) is logged: the index is still missing.
        if (empty($wpdb->get_results($wpdb->prepare("SHOW INDEX FROM `$table` WHERE Key_name = %s", $index)))) {
            error_log(sprintf('ProfilePress: could not add the %s index to %s: %s', $index, $table, $error));

            $this->index_errors[] = ['sql' => $sql . ';', 'error' => $error];

            return false;
        }

        return true;
    }

    public static function get_instance()
    {
        if ( ! isset(self::$instance)) {
            self::$instance = new self();
        }

        return self::$instance;
    }
}