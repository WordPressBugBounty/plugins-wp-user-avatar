<?php

namespace ProfilePress\Core\ShortcodeParser;

use ProfilePress\Core\Classes\FormRepository as FR;
use ProfilePress\Core\ShortcodeParser\Builder\FrontendProfileBuilder;

/**
 * Parse the individual profile shortcode of "Edit profile" builder
 */
class FrontendProfileTag
{
    public function __construct()
    {
        add_shortcode('profilepress-user-profile', array($this, 'user_profile_parser'));

        add_action('wp', array($this, 'set_up_detected_profile'));

        add_filter('pre_get_document_title', array($this, 'rewrite_profile_title'), 999999999, 1);
        add_filter('wp_title', array($this, 'rewrite_profile_title'), 999999999, 1);
    }

    public function set_up_detected_profile()
    {
        global $ppress_frontend_profile_user_obj;

        $who = get_query_var('who');

        $user = '';

        if (empty($who)) {
            if (is_user_logged_in()) {
                $user = wp_get_current_user();
            } else {

                if (strpos($_SERVER['REQUEST_URI'], '/' . ppress_get_profile_slug() . '/') !== false) {
                    nocache_headers();
                    wp_safe_redirect(home_url());
                    exit;
                }

                // "My Profile" page has no user to show to logged-out visitors; send them to log in.
                $profile_page_id = absint(ppress_settings_by_key('set_user_profile_shortcode'));

                if ($profile_page_id && is_page($profile_page_id)) {
                    nocache_headers();
                    wp_safe_redirect(ppress_login_url(get_permalink($profile_page_id)));
                    exit;
                }
            }
        } else {

            /**
             * Short-circuit resolving the user from the profile URL slug. Return a WP_User to use it.
             *
             * @param \WP_User|null $user
             * @param string $slug
             */
            $user = apply_filters('ppress_frontend_profile_user_from_slug', null, rawurldecode($who));

            if ( ! $user instanceof \WP_User) {

                $username_or_nicename = apply_filters('ppress_frontend_user_profile_username', rawurldecode($who));

                // attempt to check if the slug is a nice-name and then retrieve the username of the user.
                $check = ppress_is_slug_nice_name($username_or_nicename);

                if (is_string($check)) $username_or_nicename = $check;

                $user = get_user_by('login', $username_or_nicename);
            }

            if ( ! $user) {
                nocache_headers();
                wp_safe_redirect(home_url());
                exit;
            }
        }

        $user = apply_filters('ppress_frontend_profile_wp_user_object', $user);

        $ppress_frontend_profile_user_obj = $user;

        FrontendProfileBuilder::get_instance($user);
    }

    /**
     * Shortcode callback function to parse the shortcode.
     *
     * @param $atts
     *
     * @return string
     */
    public function user_profile_parser($atts)
    {
        global $ppress_frontend_profile_user_obj;

        if ( ! is_user_logged_in() && ppress_get_setting('disable_guests_can_view_profiles') == 'on') {
            return wpautop(sprintf(
                __('This content is available to members only. Please <a href="%1$s">login</a> or <a href="%2$s">register</a> to view this area.', 'wp-user-avatar'),
                ppress_login_url(),
                ppress_registration_url()
            ));
        }

        // Determine which user this shortcode instance will ultimately display, so the
        // "members can't view other profiles" check below is enforced against the actual
        // target user rather than the profile detected from the current URL/username.
        $requested_user_id = ! empty($atts['user-id'])
            ? absint($atts['user-id'])
            : (int) ppress_var_obj($ppress_frontend_profile_user_obj, 'ID');

        if (is_user_logged_in() && ppress_get_setting('disable_members_can_view_profiles') == 'on' && $requested_user_id !== get_current_user_id()) {
            return wpautop(esc_html__('You are not authorized to access this area.', 'wp-user-avatar'));
        }

        $id = absint($atts['id']);

        $user = '';

        if ( ! empty($atts['user-id'])) {

            $user = apply_filters('ppress_frontend_profile_wp_user_object', get_user_by('ID', $requested_user_id));

            $ppress_frontend_profile_user_obj = $user;

            // we are instantiating the class directly because it has already been called by set_up_detected_profile hooked into wp
            // action. If we had used the singleton instance method, it would have returned the previous instance.
            new FrontendProfileBuilder($user);
        }

        do_action('ppress_frond_end_profile_id', $id);

        $attribution_start = apply_filters('ppress_hide_attribution', '<!-- This WordPress front-end profile is built and powered by ProfilePress WordPress plugin - https://profilepress.com -->' . "\r\n");
        $attribution_end   = apply_filters('ppress_hide_attribution', "\r\n" . '<!-- / ProfilePress WordPress plugin. -->' . "\r\n");
        $css               = self::get_user_profile_css($id);

        // call the registration structure/design
        return apply_filters('ppress_front_end_profile', $attribution_start . $css . $this->get_user_profile_structure($id) . $attribution_end, $user, $id);
    }


    /**
     * Get the registration structure from the database
     *
     * @param int $id
     *
     * @return string
     */
    public static function get_user_profile_structure($id)
    {
        return FrontendProfileBuilder::render_template(function () use ($id) {
            return self::render_user_profile_structure($id);
        });
    }

    /**
     * @param int $id
     *
     * @return string
     */
    protected static function render_user_profile_structure($id)
    {
        if (FR::is_drag_drop($id, FR::USER_PROFILE_TYPE)) {
            $form_instance = FR::dnd_class_instance($id, FR::USER_PROFILE_TYPE);
            if ( ! $form_instance) return esc_html__('Form class not found. Please check if this user profile actually exist in ProfilePress.', 'wp-user-avatar');
            $user_profile_structure = $form_instance->form_structure();
        } else {
            $user_profile_structure = FR::get_form_meta($id, FR::USER_PROFILE_TYPE, FR::FORM_STRUCTURE);
        }

        $user_profile_structure = ppress_neutralize_buffer_shortcodes($user_profile_structure);

        return do_shortcode($user_profile_structure);
    }


    /**
     * Get the CSS stylesheet for the ID registration
     *
     * @return mixed
     */
    public static function get_user_profile_css($id)
    {
        if (FR::is_drag_drop($id, FR::USER_PROFILE_TYPE)) {
            $form_instance = FR::dnd_class_instance($id, FR::USER_PROFILE_TYPE);
            if ( ! $form_instance) return '';
            $user_profile_css = $form_instance->minified_form_css();
        } else {
            $user_profile_css = ppress_strip_form_google_fonts(FR::get_form_meta($id, FR::USER_PROFILE_TYPE, FR::FORM_CSS), $id, FR::USER_PROFILE_TYPE);
        }

        return "<style type=\"text/css\">\r\n $user_profile_css \r\n</style>";
    }

    /** Rewrite the title of the profile */
    public function rewrite_profile_title($title)
    {
        global $post, $ppress_frontend_profile_user_obj;

        // if currently viewed page is the page with the front-end profile, rewrite the title accordingly.
        if ((isset($post->ID) && !empty(ppress_get_setting('set_user_profile_shortcode')) && $post->ID == ppress_get_setting('set_user_profile_shortcode'))
            || ppress_post_content_has_shortcode('profilepress-user-profile')
        ) {

            $user_object = $ppress_frontend_profile_user_obj;

            if (isset($user_object) && is_object($user_object)) {

                // if first and last name is set, use the combo as title
                if ( ! empty($user_object->first_name) && ! empty($user_object->last_name)) {
                    $title = "$user_object->first_name {$user_object->last_name}";
                } // if either first or last name is set, use either as title
                elseif ( ! empty($user_object->first_name) || ! empty($user_object->last_name)) {
                    $title = "$user_object->first_name {$user_object->last_name}";
                } // else use their username
                else {
                    $title = $user_object->user_login;
                }

                $title = apply_filters('ppress_profile_username_title', self::title_possessiveness($title), $title);
            }
        }

        return $title;
    }

    public static function title_possessiveness($string)
    {
        $string   = trim($string);
        $lastchar = substr($string, -1);

        $profile_string = esc_html__('Profile', 'wp-user-avatar');

        if ('s' == $lastchar) {
            $title = ucwords($string) . "' $profile_string";
        } else {
            $title = ucwords($string) . "'s $profile_string";
        }

        return $title;
    }

    public static function get_instance()
    {
        static $instance = false;

        if ( ! $instance) {
            $instance = new self;
        }

        return $instance;
    }
}