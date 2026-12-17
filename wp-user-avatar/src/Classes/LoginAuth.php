<?php

namespace ProfilePress\Core\Classes;

use WP_Error;

/**
 * Authorise login and redirect to the appropriate page
 *
 * currently used only by the tabbed widget.
 */
class LoginAuth
{
    private static $redirect, $secure_cookie, $user, $username, $password, $login_form_id;

    /** @var null|\WP_Error set when wp_signon() fails */
    private static $login_failed_error;

    // where a sign-in can ask a member with 2FA for their code in a second step. See login_step_context().
    const STEP_LOGIN_FORM = 'login_form';
    const STEP_CHECKOUT = 'checkout';

    /** @var null|array the running sign-in, for a second step. */
    private static $login_step;

    /**
     * Authenticate login
     *
     * @param string $username
     * @param string $password
     * @param string $remember_login
     * @param null|int $login_form_id
     * @param string $redirect
     * @param string $context where the sign-in is, if it can ask for a 2FA code in a second step (self::STEP_*).
     *
     * @return mixed|string|void|WP_Error|\WP_User
     */
    public static function login_auth($username, $password, $remember_login = 'true', $login_form_id = 0, $redirect = '', $context = '')
    {
        do_action('ppress_before_login_validation', $username, $password, $login_form_id);

        $rate_limited = RateLimiter::check(RateLimiter::LOGIN, $username);
        if (is_wp_error($rate_limited)) return $rate_limited;

        /* start filter Hook */
        $login_errors = new WP_Error();

        // call validate reg from function
        $login_form_errors = apply_filters('ppress_login_validation', $login_errors, $login_form_id);

        if (is_wp_error($login_form_errors) && $login_form_errors->get_error_code() != '') {
            return $login_form_errors;
        }

        /* End Filter Hook */

        $creds                  = array();
        $creds['user_login']    = $username;
        $creds['user_password'] = $password;

        if (empty($remember_login) || $remember_login == 'true') {
            $creds['remember'] = true;
        }

        $secure_cookie = '';
        // If the user wants ssl but the session is not ssl, force a secure cookie.
        if ( ! force_ssl_admin()) {
            if ($user = get_user_by('login', $username)) {
                if (get_user_option('use_ssl', $user->ID)) {
                    $secure_cookie = true;
                    force_ssl_admin(true);
                }
            }
        }

        if (defined('FORCE_SSL_ADMIN') && FORCE_SSL_ADMIN === true) {
            $secure_cookie = true;
        }

        add_filter('wp_redirect', [__CLASS__, 'wp_redirect_intercept'], 999999999, 2);
        // plugins that redirect inside wp_login_failed callbacks break the ajax login form. This also stops
        // security plugins counting these failures, which is why RateLimiter counts them instead.
        remove_all_actions('wp_login_failed');

        self::$login_failed_error = null;
        add_action('wp_login_failed', [__CLASS__, 'record_login_failure'], -999999999, 2);
        add_action('wp_login', [__CLASS__, 'record_login_success'], -999999999);

        self::$redirect      = $redirect;
        self::$secure_cookie = $secure_cookie;
        self::$username      = $username;
        self::$password      = $password;
        self::$login_form_id = $login_form_id;

        self::$login_step = '' === $context ? null : [
            'context'     => $context,
            'login'       => $username,
            'remember'    => ! empty($creds['remember']),
            'redirect'    => $redirect,
            'form_id'     => absint($login_form_id),
            'redirect_to' => isset($_REQUEST['redirect_to']) ? wp_validate_redirect($_REQUEST['redirect_to']) : '',
            'referrer'    => esc_url_raw(ppress_var($_POST, 'login_referrer_page', '')),
        ];

        try {
            $user = wp_signon($creds, $secure_cookie);
        } finally {
            self::$login_step = null;
        }

        if (is_wp_error($user) && ($user->get_error_code())) {
            return $user;
        }

        self::$user = $user;

        $login_redirection = self::after_do_login();

        // if ajax, return the url to redirect to
        if (wp_doing_ajax()) return $login_redirection;

        nocache_headers();

        wp_safe_redirect($login_redirection);
        exit;
    }

    /**
     * The password sign-in running now, while wp_signon() checks it. The 2FA add-on keeps this when it asks a member
     * for their code in a second step, and hands it back to login_2fa_step(). Never the password.
     *
     * @return null|array context, login (what was typed as the username), remember, redirect, form_id, redirect_to,
     *                    referrer. Null outside login_auth(), or when its caller can't show a second step.
     */
    public static function login_step_context()
    {
        return self::$login_step;
    }

    /**
     * The second step of a sign-in: the member's 2FA code, sent with $_POST['ppress_2fa_request'] and
     * $_POST['ppress_2fa_code']. The 2FA add-on checks it (the ppress_login_2fa_step filter); this signs the member in
     * and returns where to go, like login_auth().
     *
     * @param string $context self::STEP_*
     *
     * @return string|WP_Error the redirect URL (AJAX), or a WP_Error. A WP_Error with 'ppress_2fa_step' in its data
     *                         asks for the code again.
     */
    public static function login_2fa_step($context)
    {
        /**
         * Checks the code. Returns the sign-in that waited for it, as login_step_context() gave it, with 'user'
         * (WP_User) added; or a WP_Error.
         */
        $step = apply_filters(
            'ppress_login_2fa_step',
            new WP_Error('pp2fa_step_expired', esc_html__('Your sign-in timed out. Please enter your password again.', 'wp-user-avatar')),
            $context
        );

        if (is_wp_error($step)) return $step;

        if ( ! is_array($step) || ! isset($step['user']) || ! $step['user'] instanceof \WP_User) {
            return new WP_Error('pp2fa_step_expired', esc_html__('Your sign-in timed out. Please enter your password again.', 'wp-user-avatar'));
        }

        $user = $step['user'];

        $secure_cookie = (defined('FORCE_SSL_ADMIN') && FORCE_SSL_ADMIN === true) || get_user_option('use_ssl', $user->ID) ? true : '';

        self::$redirect      = (string)ppress_var($step, 'redirect', '');
        self::$secure_cookie = $secure_cookie;
        self::$user          = $user;
        self::$username      = (string)ppress_var($step, 'login', $user->user_login);
        self::$password      = '';
        self::$login_form_id = absint(ppress_var($step, 'form_id', 0));

        // read by after_do_login(), as they were sent with the password.
        $_POST['login_referrer_page'] = (string)ppress_var($step, 'referrer', '');
        if ('' !== (string)ppress_var($step, 'redirect_to', '')) {
            $_REQUEST['redirect_to'] = $step['redirect_to'];
        } else {
            unset($_REQUEST['redirect_to']);
        }

        add_filter('wp_redirect', [__CLASS__, 'wp_redirect_intercept'], 999999999, 2);
        self::$login_failed_error = null;

        if ('' === $secure_cookie) $secure_cookie = is_ssl();
        $remember = ! empty($step['remember']);

        /** This filter is documented in wp-includes/user.php */
        $secure_cookie = apply_filters('secure_signon_cookie', $secure_cookie, ['user_login' => $user->user_login, 'user_password' => '', 'remember' => $remember]);

        wp_set_auth_cookie($user->ID, $remember, $secure_cookie);
        wp_set_current_user($user->ID);

        RateLimiter::clear(RateLimiter::LOGIN, self::$username);

        /** This action is documented in wp-includes/user.php */
        do_action('wp_login', $user->user_login, $user);

        $login_redirection = self::after_do_login();

        if (wp_doing_ajax()) return $login_redirection;

        nocache_headers();

        wp_safe_redirect($login_redirection);
        exit;
    }

    /**
     * @param WP_Error $error
     *
     * @return null|array the second step a login error asks for (the 2FA add-on's data for the page), if any.
     */
    public static function login_step_of($error)
    {
        if ( ! is_wp_error($error)) return null;

        $data = $error->get_error_data();

        return is_array($data) && ! empty($data['ppress_2fa_step']) && is_array($data['ppress_2fa_step']) ? $data['ppress_2fa_step'] : null;
    }

    public static function after_do_login()
    {
        $redirect      = self::$redirect;
        $secure_cookie = self::$secure_cookie;
        $user          = self::$user;
        $username      = self::$username;
        $password      = self::$password;
        $login_form_id = self::$login_form_id;

        if ( ! self::$user) {
            $user = get_user_by('login', $username);
            if ( ! $user) {
                $user = get_user_by('email', $username);
            }
        }

        do_action('ppress_before_login_redirect', $username, $password, $login_form_id);

        // culled from wp-login.php file.
        if ( ! empty($redirect)) {

            $previous_page = ppress_var($_POST, 'login_referrer_page', '');

            if ($redirect == 'previous_page' && ! empty($previous_page)) {
                $redirect = esc_url_raw($previous_page);
            }

            // Redirect to https if user wants ssl
            if ($secure_cookie && false !== strpos($redirect, 'wp-admin')) {
                $redirect = preg_replace('|^http://|', 'https://', $redirect);
            }

        } else {
            $redirect = ppress_login_redirect();
        }

        $requested_redirect_to = isset($_REQUEST['redirect_to']) ? wp_validate_redirect($_REQUEST['redirect_to']) : '';

        $login_redirection = apply_filters('login_redirect', $redirect, $requested_redirect_to, $user);

        /** Setup a custom location of the builder */
        $login_redirection = wp_validate_redirect(
            apply_filters('ppress_login_redirect', $login_redirection, $login_form_id, $user)
        );

        remove_filter('wp_redirect', [__CLASS__, 'wp_redirect_intercept'], 999999999);

        return $login_redirection;
    }

    /**
     * Runs before any other wp_login_failed callback so wp_redirect_intercept() knows the login failed.
     *
     * @param string $username
     * @param null|\WP_Error $error
     */
    public static function record_login_failure($username, $error = null)
    {
        // the right password, for a member with 2FA who is now asked for their code. Not a failure.
        if (is_wp_error($error) && 'pp2fa_code_required' === $error->get_error_code()) return;

        RateLimiter::hit(RateLimiter::LOGIN, $username);

        self::$login_failed_error = is_wp_error($error) ? $error : new \WP_Error('authentication_failed', esc_html__('Invalid username or password.', 'wp-user-avatar'));
    }

    /**
     * Runs before any other wp_login callback, as those may redirect and exit.
     *
     * @param string $user_login
     */
    public static function record_login_success($user_login)
    {
        RateLimiter::clear(RateLimiter::LOGIN, self::$username);
    }

    /**
     * @param string $location
     * @param int $status
     *
     * @return string
     */
    public static function wp_redirect_intercept($location = '', $status = 302)
    {
        // a wp_login_failed callback is redirecting after a failed login. Don't treat it as a successful login.
        if (is_wp_error(self::$login_failed_error)) {

            if (wp_doing_ajax()) {
                wp_send_json([
                    'success' => false,
                    'code'    => self::$login_failed_error->get_error_code(),
                    'message' => '<div class="' . esc_attr(apply_filters('ppress_login_error_css_class', 'profilepress-login-status', self::$login_form_id)) . '" role="alert">' . self::$login_failed_error->get_error_message() . '</div>'
                ]);
            }

            return $location;
        }

        $login_redirection = self::after_do_login();

        // if ajax, return the url to redirect to
        if (wp_doing_ajax()) {
            wp_send_json(['success' => true, 'redirect' => $login_redirection]);
        }

        nocache_headers();

        wp_safe_redirect($login_redirection);
        exit;
    }
}
