<?php

namespace ProfilePress\Core\LMS;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Per-student course data kept in user meta (quiz attempts, video positions, certificates, renewals) belongs to one
 * site. On multisite, users and their meta are shared by every site while course and lesson IDs aren't, so keys get
 * the site's table prefix there, like user options. On a single site the key is unchanged.
 */
class UserMeta
{
    public static function key($key)
    {
        if ( ! is_multisite()) return $key;

        global $wpdb;

        return $wpdb->get_blog_prefix() . $key;
    }

    public static function get($user_id, $key, $single = true)
    {
        return get_user_meta($user_id, self::key($key), $single);
    }

    public static function add($user_id, $key, $value, $unique = false)
    {
        return add_user_meta($user_id, self::key($key), $value, $unique);
    }

    public static function update($user_id, $key, $value)
    {
        return update_user_meta($user_id, self::key($key), $value);
    }

    public static function delete($user_id, $key)
    {
        return delete_user_meta($user_id, self::key($key));
    }
}
