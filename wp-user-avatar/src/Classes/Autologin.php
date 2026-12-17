<?php

namespace ProfilePress\Core\Classes;

use ProfilePress\Libsodium\LoginGuard;

class Autologin
{
    /**
     * Initialize class
     *
     * @param int $user_id
     * @param string $login_id
     * @param string $redirect
     *
     * @return  void|mixed
     */
    public static function initialize($user_id, $login_id = '', $redirect = '')
    {
        if ( ! ppress_user_id_exist($user_id)) return;

        if (apply_filters('ppress_auto_login_before_signup_redirection', true)) {
            do_action('ppress_before_auto_login', $login_id, $user_id);

            $set_login_cookie = apply_filters('ppress_auto_login_set_cookie', true);

            if ($set_login_cookie) {

                $can_login = class_exists(LoginGuard::class)
                    ? LoginGuard::can_user_login($user_id, 'registration_autologin')
                    : true;

                if (!is_wp_error($can_login)) {

                    $secure_cookie = '';
                    // If the user wants ssl but the session is not ssl, force a secure cookie.
                    if (!force_ssl_admin()) {
                        if (get_user_option('use_ssl', $user_id)) {
                            $secure_cookie = true;
                            force_ssl_admin(true);
                        }
                    }

                    wp_set_auth_cookie($user_id, true, $secure_cookie);
                    wp_set_current_user($user_id);
                }
            }

            do_action('ppress_before_auto_login_redirect', $login_id, $user_id);
        }

        if ( ! empty($redirect)) {

            $previous_page = ppress_var($_POST, 'login_referrer_page', ppress_var($_POST, 'signup_referrer_page'));

            if ($redirect == 'previous_page' && ! empty($previous_page)) {
                $redirect = esc_url_raw($previous_page);
            }

            $login_redirect = $redirect;

        } else {
            $login_redirect = apply_filters('ppress_login_redirect', ppress_login_redirect(), $login_id, get_userdata($user_id));
        }

        /** Setup a custom location for "auto login after registration" */
        $login_redirection = apply_filters('ppress_auto_login_redirection', $login_redirect, $login_id, $user_id);

        // the redirect can come from a shortcode attribute anyone who can write a post sets, and the ajax response sends
        // it to window.location, which wp_safe_redirect() never sees: allow only local or allowed hosts, no javascript:.
        $login_redirection = wp_validate_redirect(esc_url_raw($login_redirection), home_url()) ?: wp_validate_redirect(ppress_login_redirect(), home_url());

        if (wp_doing_ajax()) {
            // we are returning array to uniquely identify redirect.
            return [$login_redirection];
        }

        nocache_headers();

        wp_safe_redirect($login_redirection);
        exit;
    }

}