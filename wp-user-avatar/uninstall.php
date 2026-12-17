<?php
//if uninstall not called from WordPress exit
use ProfilePress\Core\Base;
use ProfilePress\Core\LMS\UserMeta;

if ( ! defined('WP_UNINSTALL_PLUGIN')) {
    exit();
}

// Load ProfilePress file
include_once(dirname(__FILE__) . '/wp-user-avatar.php');

function ppress_mo_uninstall_function()
{
    // the session cleanup cron has nothing to run once the plugin is gone, whether or not its data is kept.
    wp_clear_scheduled_hook('wp_ppress_session_garbage_collection');
    wp_clear_scheduled_hook('ppress_expire_subscriptions_job');
    // likewise the Passkeys add-on's daily activity-log purge.
    wp_clear_scheduled_hook('ppress_passkeys_purge_activity');

    if (ppress_get_setting('remove_plugin_data') == 'yes') {

        wp_clear_scheduled_hook('ppress_daily_recurring_job');

        delete_option('ppress_cpf_select_multi_selectable');
        delete_option(PPRESS_SETTINGS_DB_OPTION_NAME);
        delete_option(PPRESS_CONTACT_INFO_OPTION_NAME);
        delete_option(PPRESS_FORMS_DB_OPTION_NAME);
        delete_option(PPRESS_PAYMENT_METHODS_OPTION_NAME);
        delete_option(PPRESS_TAXES_OPTION_NAME);
        delete_option('ppress_checkout_fields');
        delete_option('ppress_login_redirect_rules');
        delete_option('ppress_extension_manager');
        delete_option('ppress_plugin_activated');
        delete_option('ppress_new_v4_install');
        delete_option('ppress_license_key');
        delete_option('ppress_license_status');
        delete_option('ppress_db_ver');
        delete_option('ppress_db_update_20_lock');
        delete_option('ppress_db_update_20_retry_at');
        delete_option('ppress_db_update_20_error');
        delete_option('ppress_install_date');
        delete_option('ppress_skip_courses_intro_notice');
        delete_option('ppress_dismiss_leave_review_forever');
        delete_site_option('pand-' . md5('ppress-create-plugin-pages-notice'));
        delete_site_option('pand-' . md5('ppress-review-plugin-notice'));
        delete_site_option('pand-' . md5('ppress-db-index-update-failed'));
        delete_site_option('pand-' . md5('pp-registration-disabled-notice'));
        delete_site_option('pand-' . md5('wp_user_avatar_now_ppress_notice'));
        delete_site_option('pand-' . md5('ppress_dismissed_uploads_directory_is_unprotected'));

        // Admin dashboard access control
        delete_option('ppress_abdc_options');

        // wp user avatar
        delete_option('avatar_default_wp_user_avatar');
        delete_option('wp_user_avatar_disable_gravatar');
        delete_option('wp_user_avatar_load_scripts');
        delete_option('wp_user_avatar_resize_crop');
        delete_option('wp_user_avatar_resize_h');
        delete_option('wp_user_avatar_resize_upload');
        delete_option('wp_user_avatar_resize_w');
        delete_option('wp_user_cover_upload_size_limit');
        delete_option('wp_user_avatar_upload_size_limit');
        delete_option('wp_user_avatar_default_avatar_updated');
        delete_option('wp_user_avatar_media_updated');
        delete_option('wp_user_avatar_users_updated');
        delete_option('wpua_has_gravatar');
        delete_option('ppress_is_from_wp_user_avatar');
        // Delete post meta
        delete_post_meta_by_key('_wp_attachment_wp_user_avatar');
        // Reset all default avatars to Mystery Man
        update_option('avatar_default', 'mystery');

        global $wpdb;

        // Remove any transients we've left behind
        $wpdb->query("DELETE FROM $wpdb->options WHERE option_name LIKE '\_transient\_pp%'");
        $wpdb->query("DELETE FROM $wpdb->options WHERE option_name LIKE '\_site\_transient\_pp%'");
        $wpdb->query("DELETE FROM $wpdb->options WHERE option_name LIKE '\_transient\_timeout\_pp%'");
        $wpdb->query("DELETE FROM $wpdb->options WHERE option_name LIKE '\_site\_transient\_timeout\_pp%'");

        $drop_tables   = [];
        $drop_tables[] = Base::form_db_table();
        $drop_tables[] = Base::form_meta_db_table();
        $drop_tables[] = Base::meta_data_db_table();
        $drop_tables[] = Base::subscription_plans_db_table();
        $drop_tables[] = Base::customers_db_table();
        $drop_tables[] = Base::orders_db_table();
        $drop_tables[] = Base::order_meta_db_table();
        $drop_tables[] = Base::subscriptions_db_table();
        $drop_tables[] = Base::coupons_db_table();
        $drop_tables[] = Base::lms_enrollments_db_table();
        $drop_tables[] = Base::lms_progress_db_table();
        $drop_tables[] = $wpdb->prefix . 'ppress_sessions';
        // Advanced Courses add-on (ExtensionManager::ADVANCED_COURSES): assignments. Premium add-ons aren't loaded while this
        // plugin is uninstalled, so their data is removed here.
        $drop_tables[] = $wpdb->prefix . 'ppress_lms_assignment_submissions';

        delete_option('ppress_lms_rewrite_signature');
        delete_option('ppress_lms_default_slugs');
        delete_option('ppress_lms_assignments_db_version');
        // Advanced Courses add-on: written quiz answers.
        $drop_tables[] = $wpdb->prefix . 'ppress_lms_quiz_reviews';
        delete_option('ppress_lms_written_answers_db_version');
        // Advanced Courses add-on: the Course Instructor role.
        remove_role('ppress_lms_instructor');
        // per-student course data in user meta, this site's keys only (see LMS\UserMeta): quiz attempts, video positions,
        // certificates, renewals, student previews, and the Advanced Courses add-on's completion actions.
        foreach (['_ppress_lms_quiz_', '_ppress_lms_video_', '_ppress_lms_certificate_', '_ppress_lms_renewed_', '_ppress_lms_completion_ran_', '_ppress_lms_enrolled_by_'] as $meta_prefix) {
            $wpdb->query($wpdb->prepare("DELETE FROM $wpdb->usermeta WHERE meta_key LIKE %s", $wpdb->esc_like(UserMeta::key($meta_prefix)) . '%'));
        }
        foreach (['_ppress_lms_student_preview', '_ppress_lms_completion_log', '_ppress_lms_completion_held'] as $meta_key) {
            delete_metadata('user', 0, UserMeta::key($meta_key), '', true);
        }

        // Team Memberships add-on (ExtensionManager::TEAM_MEMBERSHIPS). Premium add-ons aren't loaded while this plugin
        // is uninstalled, so their data is removed here.
        $drop_tables[] = $wpdb->prefix . 'ppress_teams';
        $drop_tables[] = $wpdb->prefix . 'ppress_team_members';
        delete_option('ppress_team_memberships_db_version');
        delete_metadata('user', 0, UserMeta::key('_ppress_team_roles'), '', true);

        // Passkeys add-on (ExtensionManager::PASSKEYS): each site's passkeys and their activity log, and this site's user
        // meta (keys start with _ppress_passkey, with the site's prefix on multisite; see LMS\UserMeta).
        // Its settings live in the main settings option, deleted above.
        $drop_tables[] = $wpdb->prefix . 'ppress_passkeys';
        $drop_tables[] = $wpdb->prefix . 'ppress_passkey_activity';
        delete_option('ppress_passkeys_db_version');
        // multisite: the network's list of sites with these tables.
        delete_site_option('ppress_passkeys_sites');
        $wpdb->query($wpdb->prepare("DELETE FROM $wpdb->usermeta WHERE meta_key LIKE %s", $wpdb->esc_like(UserMeta::key('_ppress_passkey')) . '%'));
        // its sign-in challenges and rate limits (transients that expire within minutes, unless no cron or visitor
        // clears them).
        $wpdb->query($wpdb->prepare(
            "DELETE FROM $wpdb->options WHERE option_name LIKE %s OR option_name LIKE %s",
            $wpdb->esc_like('_transient_ppress_pk_') . '%',
            $wpdb->esc_like('_transient_timeout_ppress_pk_') . '%'
        ));

        // each add-on's own clean-up, one file per add-on in uninstall/ (see ppress_mo_uninstall_files()).
        foreach (ppress_mo_uninstall_files('') as $ppress_uninstall_file) {
            include $ppress_uninstall_file;
        }

        $drop_tables = apply_filters('ppress_drop_database_tables', $drop_tables);

        foreach ($drop_tables as $table) {
            $wpdb->query("DROP TABLE IF EXISTS $table");
        }

        flush_rewrite_rules();

        // Clear any cached data that has been removed.
        wp_cache_flush();
    }
}

/**
 * The add-ons' clean-up files. Premium add-ons aren't loaded while this plugin is uninstalled, so each one's data is
 * removed by its own file here, and add-ons don't all edit this one.
 *
 * - uninstall/*.php runs inside ppress_mo_uninstall_function(), once for each site that removes its data, with $wpdb
 *   and $drop_tables (add the add-on's tables to it) in scope.
 * - uninstall/shared/*.php runs once at the end, for data a network's sites share, such as user meta that isn't per
 *   site. It has $wpdb, $cleaned_site_ids (null on a single site; on multisite, the IDs of the sites that removed their
 *   data) and $site_ids (null on a single site; on multisite, every site's ID). It only runs if some site removed its
 *   data.
 *
 * A file can run more than once, so it must not declare functions or classes, and it can `return` to stop early. Files
 * run in name order.
 *
 * @param string $folder '' or 'shared/'.
 *
 * @return string[]
 */
function ppress_mo_uninstall_files($folder)
{
    return glob(__DIR__ . '/uninstall/' . $folder . '*.php') ?: [];
}

/**
 * @param int[]|null $cleaned_site_ids
 * @param int[]|null $site_ids
 */
function ppress_mo_uninstall_shared_data($cleaned_site_ids, $site_ids)
{
    global $wpdb;

    foreach (ppress_mo_uninstall_files('shared/') as $ppress_uninstall_file) {
        include $ppress_uninstall_file;
    }

    wp_cache_flush();
}

if ( ! is_multisite()) {
    // read before the settings are deleted.
    $ppress_removes_data = ppress_get_setting('remove_plugin_data') == 'yes';
    ppress_mo_uninstall_function();
    if ($ppress_removes_data) ppress_mo_uninstall_shared_data(null, null);
} else {

    if ( ! wp_is_large_network()) {
        $site_ids = array_map('intval', get_sites(['fields' => 'ids', 'number' => 0]));

        $ppress_cleaned_site_ids = [];

        foreach ($site_ids as $site_id) {
            switch_to_blog($site_id);
            if (ppress_get_setting('remove_plugin_data') == 'yes') $ppress_cleaned_site_ids[] = $site_id;
            ppress_mo_uninstall_function();
            restore_current_blog();
        }

        if ( ! empty($ppress_cleaned_site_ids)) ppress_mo_uninstall_shared_data($ppress_cleaned_site_ids, $site_ids);
    }
}