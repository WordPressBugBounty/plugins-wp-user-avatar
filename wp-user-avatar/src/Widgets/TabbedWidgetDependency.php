<?php

namespace ProfilePress\Core\Widgets;

use ProfilePress\Core\Classes\LoginAuth;
use ProfilePress\Core\Classes\PasswordReset;
use ProfilePress\Core\Classes\RegistrationAuth;
use ProfilePress\Core\ShortcodeParser\FormProcessor;

class TabbedWidgetDependency
{
    /**
     * 'success' when the last password reset or registration message returned was a success, 'error' otherwise.
     * The messages are plain text, so the widget reads this to give its notice role="status" or role="alert".
     *
     * @var string
     */
    public static $last_status_type = 'error';

    /**
     * Wrapper function for login authentication
     *
     * @param $username         string      login username
     * @param $password         string      login password
     *
     * @return string
     */
    static function login($username, $password)
    {
        if ( ! ppress_verify_form_signature(0, 'tabbed', $_POST['ppress_form_sig'] ?? '')) {
            return ppress_invalid_form_submission_message();
        }

        $login_status = ! empty($_POST['ppress_2fa_request']) ?
            // the second step: the member's 2FA code, for the sign-in that waited for it.
            LoginAuth::login_2fa_step(LoginAuth::STEP_LOGIN_FORM) :
            LoginAuth::login_auth($username, $password, 'true', 0, '', LoginAuth::STEP_LOGIN_FORM);

        $twofa_step = LoginAuth::login_step_of($login_status);

        if ($twofa_step) {
            // frontend.js shows the step in place of the widget's login form.
            $twofa_step['target'] = ['type' => 'tabbed', 'id' => 0];
            FormProcessor::set_global_state('login_2fa_step', $twofa_step);
        } elseif ($login_status->get_error_code() == 'pp2fa_auth_code_invalid') {
            $GLOBALS['pp_form_processor_tab_widget_is_2fa'] = true;
        }

        if (isset($login_status)) return $login_status->get_error_message();

        return esc_html__('Unable to log in. Please try again', 'wp-user-avatar');

    }

    /**
     * Process password reset
     *
     * @param $user_login
     *
     * @return bool|string
     */
    static function retrieve_password_process($user_login)
    {
        self::$last_status_type = 'error';

        if (isset($_POST['tabbed_reset_passkey'])) {
            /** @var \WP_Error|string $password_reset */
            $password_reset = PasswordReset::rate_limited_retrieve_password($user_login);

            if ( ! is_wp_error($password_reset)) {
                self::$last_status_type = 'success';

                return apply_filters('ppress_password_reset_success_text', esc_html__('Check your email for further instructions.', 'wp-user-avatar'));
            }

            if (is_wp_error($password_reset)) {
                return $password_reset->get_error_message();
            }

            return esc_html__('Unexpected error, please try again', 'wp-user-avatar');
        }
    }

    /**
     * Register the user - tabbed widget
     *
     * @param string $username
     * @param string $password
     * @param string $email
     *
     * @return \WP_Error|string
     */
    public static function registration($username, $password, $email)
    {
        self::$last_status_type = 'error';

        if (apply_filters('ppress_disable_tab_widget_registration', false)) return '';

        // The tab widget must have been rendered somewhere on the site for this registration path to be usable.
        // It registers with form ID 0, so no per-form validators (invite codes, CAPTCHA) apply. Without the check,
        // posting is-pp-tab-widget=true to pp_ajax_signup bypassed them even on sites that never use the widget.
        // See ppress_form_signature().
        if ( ! ppress_verify_form_signature(0, 'tabbed', $_POST['ppress_form_sig'] ?? '')) {
            return ppress_invalid_form_submission_message();
        }

        add_action('ppress_after_registration', function ($form_id, $user_data, $user_id) {
            // update is being used because RegistrationAuth::register_new_user will set it to 0.
            update_user_meta($user_id, '_pp_signup_via', 'tab_widget');
        }, 10, 3);

        $reg_errors = self::validate_tab_registration($username, $password, $email);

        //if there is an error, return the error message
        if (is_wp_error($reg_errors) && ($reg_errors->get_error_code())) {
            return $reg_errors->get_error_message();
        }

        $data = array(
            'reg_username' => sanitize_user($username, true),
            'reg_email'    => sanitize_email($email),
            'reg_password' => $password
        );

        $notice = RegistrationAuth::register_new_user($data);

        // RegistrationAuth marks its success message with role="status".
        if (is_string($notice) && strpos($notice, 'role="status"') !== false) {
            self::$last_status_type = 'success';
        }

        // remove and return the div wrapped success or error message.
        preg_match('/<div class=".+">(.+)<\/div>/', $notice, $matches);

        return isset($matches[1]) ? $matches[1] : $notice;

    }

    /**
     * @param $username
     * @param $password
     * @param $email
     *
     * @return mixed
     */
    public static function validate_tab_registration($username, $password, $email)
    {
        $reg_errors = new \WP_Error;

        if (empty($username) || empty($password) || empty($email)) {
            $reg_errors->add('field', esc_html__('Required form field is missing', 'wp-user-avatar'));
        }

        if ( ! is_email($email)) {
            $reg_errors->add('email_invalid', 'Email is not valid');
        }

        return apply_filters('validate_profilepress_tab_widget', $reg_errors, $username, $password, $email);
    }
}
