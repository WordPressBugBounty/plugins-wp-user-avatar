<?php

use ProfilePress\Core\Admin\SettingsPages\MailOptin;
use ProfilePress\Core\Base;
use ProfilePress\Core\Classes\ExtensionManager as EM;
use ProfilePress\Core\Classes\FormRepository as FR;
use ProfilePress\Core\Classes\PROFILEPRESS_sql;
use ProfilePress\Core\Classes\SendEmail;
use ProfilePress\Core\Membership\CheckoutFields;
use ProfilePress\Core\Membership\Models\Plan\PlanEntity;
use ProfilePress\Core\ShortcodeParser\Builder\FrontendProfileBuilder;

/** Plugin DB settings data */
function ppress_db_data()
{
    return get_option(PPRESS_SETTINGS_DB_OPTION_NAME, []);
}

function ppress_update_settings($key, $value)
{
    $data       = ppress_db_data();
    $data[$key] = $value;
    update_option(PPRESS_SETTINGS_DB_OPTION_NAME, $data);
}

/**
 * Array of WooCommerce billing fields.
 *
 * @return array
 */
function ppress_woocommerce_billing_fields()
{
    return array(
            'billing_first_name',
            'billing_last_name',
            'billing_company',
            'billing_address_1',
            'billing_address_2',
            'billing_city',
            'billing_postcode',
            'billing_country',
            'billing_state',
            'billing_phone',
            'billing_email'
    );
}

/**
 * Array of WooCommerce billing fields.
 *
 * @return array
 */
function ppress_woocommerce_shipping_fields()
{
    return array(
            'shipping_first_name',
            'shipping_last_name',
            'shipping_company',
            'shipping_address_1',
            'shipping_address_2',
            'shipping_city',
            'shipping_postcode',
            'shipping_country',
            'shipping_state'
    );
}

/**
 * Array of WooCommerce billing and shipping fields.
 *
 * @return array
 */
function ppress_woocommerce_billing_shipping_fields()
{
    return array_merge(ppress_woocommerce_billing_fields(), ppress_woocommerce_shipping_fields());
}

/**
 * @param string $key
 * @param bool $default
 * @param bool $is_empty set to true to return the default if value is empty
 *
 * @return mixed
 */
function ppress_settings_by_key($key = '', $default = false, $is_empty = false)
{
    $data = ppress_db_data();

    if ($is_empty === true) {
        return isset($data[$key]) && ( ! empty($data[$key]) || ppress_is_boolean($data[$key])) ? $data[$key] : $default;
    }

    return $data[$key] ?? $default;
}

function ppress_get_setting($key = '', $default = false, $is_empty = false)
{
    return ppress_settings_by_key($key, $default, $is_empty);
}

/**
 * Send email.
 *
 * @param string|array $to
 * @param $subject
 * @param $message
 *
 * @return bool|WP_Error
 */
function ppress_send_email($to, $subject, $message)
{
    return (new SendEmail($to, $subject, $message))->send();
}

function ppress_welcome_msg_content_default()
{
    return <<<HTML
<h1>Welcome {{first_name}}!</h1>
<p>We are so happy to have you. Below is your login credential:</p>
<p>Username: {{username}}</p>
<p>Password: the password you registered with.</p>

<div style="padding: 10px 0 50px 0; text-align: center;">
    <a style="background: #555555; color: #fff; padding: 12px 30px; text-decoration: none; border-radius: 3px; letter-spacing: 0.3px;" href="{{login_link}}">Click here to login</a>
</div>
<p>If you have any problems, do not hesitate to contact us.</p>
HTML;
}

function ppress_new_user_admin_notification_message_default()
{
    return <<<HTML
<p>New user registration on your site {{site_title}}.</p>
<p>Username: {{username}}</p>
<p>Email address: {{user_email}}</p>
HTML;
}

function ppress_login_notification_subject_default()
{
    return sprintf(esc_html__('[%s] New login to your account', 'wp-user-avatar'), ppress_site_title());
}

function ppress_login_notification_content_default()
{
    return <<<HTML
<p>Hi {{display_name}},</p>
<p>We noticed a new login to your {{site_title}} account.</p>
<ul>
    <li>Date: {{login_date}}</li>
    <li>Time: {{login_time}}</li>
    <li>Device: {{device}}</li>
    <li>IP Address: {{ip_address}}</li>
</ul>
<p>If this was you, there's nothing for you to do. However, if you did not log in, please <a href="{{password_reset_link}}">reset your password</a> immediately to secure your account.</p>
<p>Remember to stay safe:</p>
<ul>
    <li>Never share your password or personal details with anyone.</li>
    <li>Use a strong, unique password for your account.</li>
</ul>
<p>Regards,<br>The {{site_title}} Team</p>
HTML;
}

/**
 * Human-readable browser and operating system from a user agent string, e.g. "Chrome on macOS".
 *
 * @param string $user_agent
 *
 * @return string
 */
function ppress_user_agent_label($user_agent)
{
    $browsers = [
        'Edg/'           => 'Edge',
        'OPR/'           => 'Opera',
        'SamsungBrowser' => 'Samsung Internet',
        'Firefox/'       => 'Firefox',
        'FxiOS'          => 'Firefox',
        'CriOS'          => 'Chrome',
        'Chrome/'        => 'Chrome',
        'Safari/'        => 'Safari',
    ];

    $platforms = [
        'iPhone'     => 'iOS',
        'iPad'       => 'iPadOS',
        'Android'    => 'Android',
        'CrOS'       => 'ChromeOS',
        'Windows'    => 'Windows',
        'Macintosh'  => 'macOS',
        'Linux'      => 'Linux',
    ];

    $browser  = '';
    $platform = '';

    foreach ($browsers as $needle => $name) {
        if (strpos($user_agent, $needle) !== false) {
            $browser = $name;
            break;
        }
    }

    foreach ($platforms as $needle => $name) {
        if (strpos($user_agent, $needle) !== false) {
            $platform = $name;
            break;
        }
    }

    if ($browser && $platform) {
        /* translators: 1: browser name, 2: operating system name */
        $label = sprintf(esc_html__('%1$s on %2$s', 'wp-user-avatar'), $browser, $platform);
    } elseif ($browser || $platform) {
        $label = $browser ?: $platform;
    } else {
        $label = esc_html__('Unknown device', 'wp-user-avatar');
    }

    return apply_filters('ppress_user_agent_label', $label, $user_agent);
}

function ppress_passwordless_login_message_default()
{
    return <<<MESSAGE
<p>Hi {{username}}, we have generated a one-time login link for you.</p>
<div style="padding: 10px 0 50px 0; text-align: center;">
    <a style="background: #555555; color: #fff; padding: 12px 30px; text-decoration: none; border-radius: 3px; letter-spacing: 0.3px;" href="{{passwordless_link}}">Click here to login</a>
</div>
MESSAGE;
}

function ppress_user_moderation_msg_default($type)
{
    $pending = <<<MESSAGE
<p>Hi {{first_name}} {{last_name}}, your account is pending approval.</p>
<p>You will receive an email once your account is approved.</p>
<p>Regards.</p>
MESSAGE;

    $approved = <<<MESSAGE
<p>Hi {{first_name}} {{last_name}}, your account has been approved.</p>

<p>Regards.</p>
MESSAGE;

    $rejected = <<<MESSAGE
<p>Hi {{first_name}} {{last_name}}, your account has been rejected.</p>

<p>Regards.</p>
MESSAGE;

    $blocked = <<<MESSAGE
<p>Hi {{first_name}} {{last_name}}, your account has been blocked.</p>

<p>Regards.</p>
MESSAGE;

    $unblocked = <<<MESSAGE
<p>Hi {{first_name}} {{last_name}}, your account with username "{{username}}" has been unblocked.</p>

<p>Regards.</p>
MESSAGE;

    $admin_notification = <<<MESSAGE
<p>A new user is awaiting your approval on your site.</p>
<p>Username: {{username}}</p>
<p>E-mail: {{email}}</p>
<p>Click to approve: {{approval_url}}</p>
<p>Click to reject: {{rejection_url}}</p>
MESSAGE;

    return ${$type};
}

function ppress_password_reset_content_default()
{
    return <<<HTML
<p>Someone requested to reset the password for the following account:</p>
<p>Username: {{username}}</p>
<p>If this was a mistake, just ignore this email and nothing will happen.</p>
<p>To reset your password, click the button below.</p>
<div style="padding: 10px 0 50px 0; text-align: center;">
    <a style="background: #555555; color: #fff; padding: 12px 30px; text-decoration: none; border-radius: 3px; letter-spacing: 0.3px;" href="{{password_reset_link}}"> Reset Password</a>
</div>
HTML;
}

/**
 * Return the url to redirect to after login authentication
 *
 * @return bool|string
 */
function ppress_login_redirect()
{
    if ( ! empty($_REQUEST['redirect_to'])) {
        $redirect = rawurldecode($_REQUEST['redirect_to']);
    } else {
        $login_redirect            = ppress_get_setting('set_login_redirect');
        $custom_url_login_redirect = ppress_get_setting('custom_url_login_redirect');
        $referrer_url              = ppress_var($_POST, 'login_referrer_page', ppress_var($_POST, 'signup_referrer_page'));

        if ( ! empty($custom_url_login_redirect)) {
            $redirect = $custom_url_login_redirect;
        } elseif ($login_redirect == 'dashboard') {
            $redirect = network_site_url('/wp-admin');
        } elseif ($login_redirect == 'my_account') {
            $redirect = ppress_my_account_url();
        } elseif ($login_redirect == 'previous_page' && ! empty($referrer_url)) {
            $reset_url = untrailingslashit(ppress_password_reset_url());
            $redirect  = strstr($referrer_url, $reset_url) ? ppress_my_account_url() : $referrer_url;
        } elseif ('current_page' == $login_redirect) {
            // in ajax mode, pp_current_url is set so we can do client-side redirection to current page after login.
            // no way to get current url in social login hence, look it up from $_GET['pp_current_url']
            if ( ! empty($_GET['pp_current_url'])) {
                $redirect = rawurldecode($_GET['pp_current_url']);
            } elseif ( ! empty($_POST['pp_current_url'])) {
                $redirect = rawurldecode($_POST['pp_current_url']);
            } else {
                $redirect = ppress_get_current_url_raw();
            }
        } elseif ( ! empty($login_redirect) && is_numeric($login_redirect)) {
            $redirect = get_permalink($login_redirect);
        } else {
            $redirect = admin_url();
        }
    }

    return wp_validate_redirect(apply_filters('ppress_core_login_redirect', $redirect));
}

/**
 * Return the url to redirect to after successful reset / change of password.
 *
 * @return bool|string
 */
function ppress_password_reset_redirect()
{
    $password_reset_redirect            = ppress_get_setting('set_password_reset_redirect');
    $custom_url_password_reset_redirect = ppress_get_setting('custom_url_password_reset_redirect');

    if ( ! empty($custom_url_password_reset_redirect)) {
        $redirect = $custom_url_password_reset_redirect;
    } elseif ( ! empty($password_reset_redirect)) {
        $redirect = get_permalink($password_reset_redirect);
        if ($password_reset_redirect == 'no_redirect') {
            $redirect = ppress_password_reset_url() . '?password=changed';
        }
    } else {
        $redirect = ppress_password_reset_url() . '?password=changed';
    }

    return apply_filters('ppress_do_password_reset_redirect', esc_url_raw($redirect));
}

/**
 * Return the url to frontend myprofile page.
 *
 * @return bool|string
 */
function ppress_profile_url()
{
    $url = admin_url('profile.php');

    $page_id = ppress_get_setting('set_user_profile_shortcode');

    if ( ! empty($page_id)) {
        $url = get_permalink($page_id);
    }

    return apply_filters('ppress_profile_url', $url);
}

/**
 * @param $username_or_id
 *
 * @return string
 */
function ppress_get_frontend_profile_url($username_or_id)
{
    if (is_numeric($username_or_id)) {
        $username_or_id = ppress_get_username_by_id($username_or_id);
    }

    /**
     * Filter the user identifier used in the frontend profile URL. Defaults to the username.
     *
     * @param string $slug
     * @param string $username
     */
    $slug = apply_filters('ppress_frontend_profile_url_slug', $username_or_id, $username_or_id);

    return apply_filters(
            'ppress_frontend_profile_url',
            home_url(ppress_get_profile_slug() . '/' . rawurlencode($slug)),
            $username_or_id
    );
}

/**
 * Return ProfilePress edit profile page URL or WP default profile URL as fallback
 *
 * @return bool|string
 */
function ppress_edit_profile_url()
{
    return apply_filters('ppress_edit_profile_url', ppress_my_account_url());
}

function ppress_my_account_url()
{
    $url = get_edit_profile_url();

    $page_id = ppress_settings_by_key('edit_user_profile_url');

    if ( ! empty($page_id) && get_post_status($page_id)) {
        $url = get_permalink($page_id);
    }

    return apply_filters('ppress_my_account_url', $url);
}

/**
 * Return ProfilePress password reset url.
 *
 * @return string
 */
function ppress_password_reset_url()
{
    $url = wp_lostpassword_url();

    $page_id = ppress_get_setting('set_lost_password_url');

    if ( ! empty($page_id) && get_post_status($page_id)) {
        $url = get_permalink($page_id);
    }

    return apply_filters('ppress_password_reset_url', $url);
}


/**
 * Get ProfilePress login page URL or WP default login url if it isn't set.
 *
 * @param $redirect
 *
 * @return string
 */
function ppress_login_url($redirect = '')
{
    $login_url = wp_login_url();

    $login_page_id = ppress_get_setting('set_login_url');

    if ( ! empty($login_page_id) && get_post_status($login_page_id)) {
        $login_url = get_permalink($login_page_id);
    }

    if ( ! empty($redirect)) {
        $login_url = add_query_arg('redirect_to', rawurlencode(wp_validate_redirect($redirect)), $login_url);
    }

    return apply_filters('ppress_login_url', $login_url);
}

/**
 * Get ProfilePress registration page URL or WP default registration url if it isn't set.
 *
 * @param string $redirect where to send the new user after signing up, when auto-login after registration is on.
 */
function ppress_registration_url($redirect = '')
{
    $page_id = ppress_get_setting('set_registration_url');

    if ( ! empty($page_id) && get_post_status($page_id)) {
        $reg_url = get_permalink($page_id);
    } else {
        $reg_url = wp_registration_url();
    }

    if ( ! empty($redirect)) {
        $reg_url = add_query_arg('redirect_to', rawurlencode(wp_validate_redirect($redirect)), $reg_url);
    }

    return apply_filters('ppress_registration_url', $reg_url);
}

/**
 * Return the URL of the currently view page.
 *
 * @return string
 */
function ppress_get_current_url()
{
    global $wp;

    return home_url(add_query_arg(array(), $wp->request));
}


/**
 * Return currently viewed page url without query string.
 *
 * @return string
 */
function ppress_get_current_url_raw()
{
    $protocol = 'http://';

    if ((isset($_SERVER['HTTPS']) && ($_SERVER['HTTPS'] == 'on' || $_SERVER['HTTPS'] == 1))
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] == 'https')
    ) {
        $protocol = 'https://';
    }

    // Percent-encode square brackets so the value can never seed shortcode syntax for a later
    // do_shortcode() (e.g. on the block render path). See ppress_get_current_url_query_string().
    return str_replace(['[', ']'], ['%5B', '%5D'], esc_url_raw($protocol . $_SERVER['HTTP_HOST'] . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)));
}

/**
 * Return currently viewed page url with query string.
 *
 * @return string
 */
function ppress_get_current_url_query_string()
{
    $protocol = 'http://';

    if ((isset($_SERVER['HTTPS']) && ($_SERVER['HTTPS'] == 'on' || $_SERVER['HTTPS'] == 1))
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] == 'https')
    ) {
        $protocol = 'https://';
    }

    $url = $protocol . $_SERVER['HTTP_HOST'];

    $url .= $_SERVER['REQUEST_URI'];

    // Percent-encode square brackets so the value can never be parsed as shortcode syntax
    // by a later do_shortcode() (e.g. on the block render path). esc_url_raw() normally
    // does this, but it can be defeated by host-duplication tricks, so enforce it here.
    // %5B/%5D are valid in a URL and decode back to [ ] for redirect/login-URL callers.
    return str_replace(['[', ']'], ['%5B', '%5D'], esc_url_raw($url));
}

/**
 * @return string blog URL without scheme
 */
function ppress_site_url_without_scheme()
{
    $parsed_url = parse_url(home_url());

    return $parsed_url['host'];
}

/**
 * Append an option to a select dropdown
 *
 * @param string $option option to add
 * @param string $select select dropdown
 *
 * @return string
 */
function ppress_append_option_to_select($option, $select)
{
    $regex = "/<select ([^<]*)>/";

    preg_match($regex, $select, $matches);
    $select_attr = ppress_var($matches, 1);

    $a = preg_split($regex, $select);

    $join = '<select ' . $select_attr . '>' . "\r\n";
    $join .= $option . ppress_var($a, 1, '');

    return $join;
}

/**
 * Blog name or domain name if name doesn't exist
 *
 * @return string
 */
function ppress_site_title()
{
    $blog_name = get_option('blogname');

    return ! empty($blog_name) ? wp_specialchars_decode($blog_name, ENT_QUOTES) : str_replace(
            array(
                    'http://',
                    'https://',
            ),
            '',
            site_url()
    );
}


/**
 * Check if an admin settings page is ProfilePress'
 *
 * @return bool
 */
function ppress_is_admin_page()
{
    $pp_builder_pages = [
            PPRESS_SETTINGS_SLUG,
            PPRESS_MEMBERSHIP_ORDERS_SETTINGS_SLUG,
            PPRESS_MEMBERSHIP_SUBSCRIPTIONS_SETTINGS_SLUG,
            PPRESS_MEMBERSHIP_PLANS_SETTINGS_SLUG,
            PPRESS_MEMBERSHIP_CUSTOMERS_SETTINGS_SLUG,
            PPRESS_FORMS_SETTINGS_SLUG,
            PPRESS_MEMBER_DIRECTORIES_SLUG,
            PPRESS_CONTENT_PROTECTION_SETTINGS_SLUG,
            PPRESS_EXTENSIONS_SETTINGS_SLUG,
            PPRESS_DASHBOARD_SETTINGS_SLUG,
            PPRESS_LMS_COURSES_SETTINGS_SLUG,
            MailOptin::SLUG
    ];

    return (isset($_GET['page']) && in_array($_GET['page'], $pp_builder_pages)) ||
           isset($_GET['tab']) && $_GET['tab'] == 'ppress_extensions';
}


/**
 * Return admin email
 *
 * @return string
 */
function ppress_admin_email()
{
    return get_option('admin_email');
}

/**
 * Checks whether the given user ID exists.
 *
 * @param string $user_id ID of user
 *
 * @return null|int The user's ID on success, and null on failure.
 */
function ppress_user_id_exist($user_id)
{
    if ($user = get_user_by('id', $user_id)) {
        return $user->ID;
    }

    return null;
}

/**
 * Get a user's username by their ID
 *
 * @param int $user_id
 *
 * @return bool|string
 */
function ppress_get_username_by_id($user_id)
{
    return ppress_var_obj(get_user_by('id', $user_id), 'user_login');
}

/**
 * front-end profile slug.
 *
 * @return string
 */
function ppress_get_profile_slug()
{
    return apply_filters('ppress_profile_slug', ppress_get_setting('set_user_profile_slug', 'profile', true));
}

/**
 * Filter form field attributes for unofficial attributes.
 *
 * @param array $atts supplied shortcode attributes
 *
 * @return mixed
 *
 */
function ppress_other_field_atts($atts)
{
    if ( ! is_array($atts)) return $atts;

    $official_atts = array(
            'name',
            'class',
            'id',
            'value',
            'title',
            'required',
            'placeholder',
            'key',
            'field_key',
            'limit',
            'options',
            'checkbox_text',
            'processing_label'
    );

    $other_atts = array();

    foreach ($atts as $key => $value) {
        if ( ! in_array($key, $official_atts) && strpos($key, 'on') !== 0) {
            $other_atts[esc_attr($key)] = esc_attr($value);
        }
    }

    $other_atts_html = '';

    if (is_array($other_atts) && ! empty($other_atts)) {

        foreach ($other_atts as $key => $value) {

            if ( ! empty($value)) {
                $other_atts_html .= sprintf('%s="%s" ', esc_attr($key), esc_attr($value));
            }
        }
    }

    return $other_atts_html;
}


/**
 * Create an index.php file to prevent directory browsing.
 *
 * @param string $location folder path to create the file in.
 */
function ppress_create_index_file($location)
{
    $content = "You are not allowed here!";
    $fp      = fopen($location . "/index.php", "wb");
    if ($fp) {
        fwrite($fp, $content);
        fclose($fp);
    }
}

/**
 * Get front-end do password reset form url.
 *
 * @param string $user_login
 * @param string $key
 *
 * @return string
 */
function ppress_get_do_password_reset_url($user_login, $key)
{
    $url = network_site_url("wp-login.php?action=rp&key=$key&login=" . rawurlencode($user_login), 'login');

    $page_id = ppress_get_setting('set_lost_password_url');

    if (apply_filters('ppress_front_end_do_password_reset', true) && ! empty($page_id)) {

        $url = add_query_arg(
                array(
                        'key'   => $key,
                        'login' => rawurlencode($user_login)
                ),
                ppress_password_reset_url()
        );
    }

    return $url;
}

/**
 * Return true if a field key exist/is multi selectable dropdown.
 *
 * @param $field_key
 *
 * @return bool
 */
function ppress_is_select_field_multi_selectable($field_key)
{
    $data = get_option('ppress_cpf_select_multi_selectable', array());

    return array_key_exists($field_key, $data);
}


/**
 * Return username/username of a user using the user's nicename to do the DB search.
 *
 * @param string $slug
 *
 * @return bool|null|string
 */
function ppress_is_slug_nice_name($slug)
{
    global $wpdb;

    $response = $wpdb->get_var(
            $wpdb->prepare(
                    "SELECT user_login FROM {$wpdb->prefix}users WHERE user_nicename = '%s'",
                    array($slug)
            )
    );

    // if response isn't null, the username/user_login is returned.
    return is_null($response) ? false : $response;
}

/**
 * Return array of editable roles.
 *
 * @param $remove_admin
 *
 * @return mixed
 */
function ppress_get_editable_roles($remove_admin = true)
{
    $all_roles = wp_roles()->roles;

    if (true == $remove_admin) {
        unset($all_roles['administrator']);
    }

    return $all_roles;
}

function ppress_wp_roles_key_value($remove_admin = true)
{
    $wp_roles = ppress_get_editable_roles($remove_admin);

    return array_reduce(array_keys($wp_roles), function ($carry, $item) use ($wp_roles) {
        $carry[$item] = $wp_roles[$item]['name'];

        return $carry;
    }, []);
}

function ppress_wp_new_user_notification($user_id, $deprecated = null, $notify = '')
{
    if (null !== $deprecated) {
        _deprecated_argument(__FUNCTION__, '4.3.1');
    }

    // Accepts only 'user', 'admin' , 'both' or default '' as $notify.
    if ( ! in_array($notify, array('user', 'admin', 'both', ''), true)) {
        return;
    }

    $new_user_notification = apply_filters('ppress_new_user_notification', 'enable');

    if ('enable' != $new_user_notification) return;

    $user = get_userdata($user_id);

    // The blogname option is escaped with esc_html() on the way into the database in sanitize_option().
    // We want to reverse this for the plain text arena of emails.
    $blogname = wp_specialchars_decode(get_option('blogname'), ENT_QUOTES);

    /**
     * Filters whether the admin is notified of a new user registration.
     *
     * @param bool $send Whether to send the email. Default true.
     * @param WP_User $user User object for new user.
     *
     * @since 6.1.0
     *
     */
    $send_notification_to_admin = apply_filters('wp_send_new_user_notification_to_admin', true, $user);

    if ('user' !== $notify && true === $send_notification_to_admin) {

        if (ppress_get_setting('new_user_admin_email_email_enabled', 'on') == 'on') {

            $message = ppress_get_setting('new_user_admin_email_email_content', ppress_new_user_admin_notification_message_default(), true);

            $title = ppress_get_setting('new_user_admin_email_email_subject', sprintf(__('[%s] New User Registration'), $blogname), true);

            $search = array(
                    '{{username}}',
                    '{{user_email}}',
                    '{{email}}',
                    '{{site_title}}',
                    '{{first_name}}',
                    '{{last_name}}'
            );

            $replace = array(
                    $user->user_login,
                    $user->user_email,
                    $user->user_email,
                    $blogname,
                    $user->first_name,
                    $user->last_name
            );

            // the new member chose their name and fields: their values are filled in once, never read as placeholders.
            // The stored template is decoded before they go in, so their escaped values stay escaped.
            $message = apply_filters(
                    'ppress_signup_admin_email_message',
                    ppress_replace_placeholders(htmlspecialchars_decode($message), $search, $replace, $user),
                    $user
            );

            $title = apply_filters(
                    'ppress_signup_admin_email_subject',
                    ppress_replace_placeholders($title, $search, $replace, $user),
                    $user
            );

            $admin_email = apply_filters('ppress_signup_notification_admin_email', ppress_get_admin_notification_emails());

            ppress_send_email($admin_email, $title, $message);
        }
    }

    /**
     * Filters whether the user is notified of their new user registration.
     *
     * @param bool $send Whether to send the email. Default true.
     * @param WP_User $user User object for new user.
     *
     * @since 6.1.0
     *
     */
    $send_notification_to_user = apply_filters('wp_send_new_user_notification_to_user', true, $user);

    // `$deprecated` was pre-4.3 `$plaintext_pass`. An empty `$plaintext_pass` didn't sent a user notification.
    if ('admin' === $notify || true !== $send_notification_to_user || (empty($deprecated) && empty($notify))) {
        return;
    }

    $key = get_password_reset_key($user);
    if (is_wp_error($key)) {
        return;
    }

    $switched_locale = switch_to_locale(get_user_locale($user));

    /* translators: %s: User login. */
    $message = sprintf(__('Username: %s'), $user->user_login) . "\r\n\r\n";
    $message .= __('To set your password, visit the following address:') . "\r\n\r\n";
    $message .= network_site_url("wp-login.php?action=rp&key=$key&login=" . rawurlencode($user->user_login), 'login') . "\r\n\r\n";

    $message .= wp_login_url() . "\r\n";

    $wp_new_user_notification_email = array(
            'to'      => $user->user_email,
        /* translators: Login details notification email subject. %s: Site title. */
            'subject' => __('[%s] Login Details'),
            'message' => $message,
            'headers' => '',
    );

    /**
     * Filters the contents of the new user notification email sent to the new user.
     *
     * @param array $wp_new_user_notification_email {
     *     Used to build wp_mail().
     *
     * @type string $to The intended recipient - New user email address.
     * @type string $subject The subject of the email.
     * @type string $message The body of the email.
     * @type string $headers The headers of the email.
     * }
     *
     * @param WP_User $user User object for new user.
     * @param string $blogname The site title.
     *
     * @since 4.9.0
     *
     */
    $wp_new_user_notification_email = apply_filters('wp_new_user_notification_email', $wp_new_user_notification_email, $user, $blogname);

    wp_mail(
            $wp_new_user_notification_email['to'],
            wp_specialchars_decode(sprintf($wp_new_user_notification_email['subject'], $blogname)),
            $wp_new_user_notification_email['message'],
            $wp_new_user_notification_email['headers']
    );

    if ($switched_locale) {
        restore_previous_locale();
    }
}

if ( ! function_exists('wp_new_user_notification')) :
    /**
     * Email login credentials to a newly-registered user.
     *
     * A new user registration notification is also sent to admin email.
     *
     * @param int $user_id User ID.
     * @param null $deprecated Not used (argument deprecated).
     * @param string $notify Optional. Type of notification that should happen. Accepts 'admin' or an empty
     *                           string (admin only), 'user', or 'both' (admin and user). Default empty.
     *
     * @since 4.6.0 The `$notify` parameter accepts 'user' for sending notification only to the user created.
     *
     * @global wpdb $wpdb WordPress database object for queries.
     * @global PasswordHash $wp_hasher Portable PHP password hashing framework instance.
     *
     * @since 2.0.0
     * @since 4.3.0 The `$plaintext_pass` parameter was changed to `$notify`.
     * @since 4.3.1 The `$plaintext_pass` parameter was deprecated. `$notify` added as a third parameter.
     */
    function wp_new_user_notification($user_id, $deprecated = null, $notify = '')
    {
        return ppress_wp_new_user_notification($user_id, $deprecated, $notify);
    }
endif;

/**
 * Does registration form has username requirement disabled?
 *
 * @param int $form_id
 * @param bool $is_melange
 *
 * @return bool
 */
function ppress_is_signup_form_username_disabled($form_id, $is_melange = false)
{
    $result = FR::get_form_meta($form_id, FR::REGISTRATION_TYPE, FR::DISABLE_USERNAME_REQUIREMENT);

    if ($is_melange === true) {
        $result = FR::get_form_meta($form_id, FR::MELANGE_TYPE, FR::DISABLE_USERNAME_REQUIREMENT);
    }

    if (is_string($result)) {
        $result = $result == 'true' ? true : false;
    }

    return $result;
}

/**
 * Generate url to reset user's password.
 *
 * @param string $user_login
 *
 * @return string
 */
function ppress_generate_password_reset_url($user_login)
{
    $user = get_user_by('login', $user_login);

    $key = get_password_reset_key($user);

    if (is_wp_error($key)) {
        ppress_log_error($key->get_error_message());

        return '';
    }

    return ppress_get_do_password_reset_url($user_login, $key);
}

function ppress_nonce_action_string()
{
    return 'pp_plugin_nonce';
}

/**
 * Return array of countries.
 *
 * @param string $country_code
 *
 * @return mixed|string
 */
function ppress_array_of_world_countries($country_code = '')
{
    $list = apply_filters('ppress_countries_list', include(PROFILEPRESS_SRC . 'Functions/data/countries.php'));

    if ( ! empty($country_code)) {
        return ppress_var($list, $country_code);
    }

    return $list;
}

/**
 * @param $country
 *
 * @return mixed
 */
function ppress_array_of_world_states($country = '')
{
    $states = apply_filters('ppress_countries_states_list', include(PROFILEPRESS_SRC . 'Functions/data/states.php'));

    if ( ! empty($country)) {
        return ppress_var($states, $country, []);
    }

    return $states;
}

function ppress_get_country_title($country)
{
    if ( ! empty($country)) {

        $val = ppress_array_of_world_countries($country);

        if ( ! empty($val)) return $val;
    }

    return $country;
}

function ppress_get_country_state_title($state, $country)
{
    return ppress_var(ppress_array_of_world_states($country), $state, $state, true);
}

function ppress_create_nonce()
{
    return wp_create_nonce(ppress_nonce_action_string());
}

function ppress_nonce_field()
{
    return wp_nonce_field(ppress_nonce_action_string(), '_wpnonce', true, false);
}

function ppress_verify_nonce()
{
    return check_admin_referer(ppress_nonce_action_string());
}

function ppress_verify_ajax_nonce()
{
    return check_ajax_referer(ppress_nonce_action_string());
}

/**
 * Returns a more compact md5 hashing.
 *
 * @param $string
 *
 * @return false|string
 */
function ppress_md5($string)
{
    return substr(base_convert(md5($string), 16, 32), 0, 12);
}

/**
 * Returns an HTML id that has not been handed out yet in this request.
 *
 * The first call with a given id returns it unchanged, so existing ids (and any CSS that targets them) keep working.
 * Later calls get a numeric suffix, which keeps ids unique when the same form is rendered twice on a page.
 *
 * @param string $id
 *
 * @return string
 */
function ppress_unique_html_id($id)
{
    static $used = [];

    $id = (string)$id;

    if ( ! isset($used[$id])) {
        $used[$id] = 1;

        return $id;
    }

    do {
        $candidate = $id . '-' . (++$used[$id]);
    } while (isset($used[$candidate]));

    $used[$candidate] = 1;

    return $candidate;
}

/**
 * Whether ProfilePress forms may load web fonts from fonts.googleapis.com.
 *
 * Off by default: loading fonts from Google sends visitors' IP addresses to a third party (a GDPR concern) and slows
 * the page. Sites that want the old behaviour can return true from the `ppress_form_load_google_fonts` filter.
 * The older `ppress_disable_google_fonts` filter still switches them off.
 *
 * @param int|string $form_id
 * @param string $form_type
 *
 * @return bool
 */
function ppress_form_load_google_fonts($form_id = 0, $form_type = '')
{
    if (apply_filters('ppress_disable_google_fonts', false)) return false;

    return (bool)apply_filters('ppress_form_load_google_fonts', false, $form_id, $form_type);
}

/**
 * Removes `@import` rules that load fonts.googleapis.com from a form's saved CSS, unless Google Fonts are allowed.
 *
 * Only applies to the shortcode-builder themes shipped with core, whose CSS is copied into the database when a form
 * is created; a form built from a Premium Theme keeps its CSS as it is.
 *
 * @param string $css
 * @param int|string $form_id
 * @param string $form_type
 *
 * @return string
 */
function ppress_strip_form_google_fonts($css, $form_id, $form_type)
{
    if ( ! is_string($css) || stripos($css, 'fonts.googleapis.com') === false) return $css;

    if (ppress_form_load_google_fonts($form_id, $form_type)) return $css;

    $core_themes = apply_filters('ppress_core_shortcode_themes_with_google_fonts', ['Fzbuk', 'Lucid', 'Daisy', 'Dixon']);

    $form_class = \ProfilePress\Core\Classes\FormRepository::get_form_meta($form_id, $form_type, \ProfilePress\Core\Classes\FormRepository::FORM_CLASS);

    if ( ! in_array($form_class, $core_themes, true)) return $css;

    return preg_replace('/@import\s+url\(\s*[\'"]?https?:\/\/fonts\.googleapis\.com[^)]*\)\s*;?/i', '', $css);
}

/**
 * Generate unique ID
 *
 * @param int $length
 *
 * @return string
 */
function ppress_generate_unique_id($length = 10)
{
    $characters       = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $charactersLength = strlen($characters);
    $randomString     = '';
    for ($i = 0; $i < $length; $i++) {
        $randomString .= $characters[random_int(0, $charactersLength - 1)];
    }

    return ppress_md5(time() . $randomString);
}

function ppress_minify_css($buffer)
{
    $buffer = preg_replace('!/\*[^*]*\*+([^/][^*]*\*+)*/!', '', $buffer);
    $buffer = str_replace(': ', ':', $buffer);

    return str_replace(array("\r\n", "\r", "\n", "\t", '  ', '    ', '    '), '', $buffer);
}

function ppress_minify_js($code)
{
    // make it into one long line
    $code = str_replace(array("\n", "\r"), '', $code);
    // replace all multiple spaces by one space
    $code = preg_replace('!\s+!', ' ', $code);

    // replace some unneeded spaces, modify as needed
    return str_replace(array(' {', ' }', '{ ', '; '), array('{', '}', '{', ';'), $code);
}

function ppress_minify_html($html)
{
    $lines = explode(PHP_EOL, $html);
    array_walk($lines, function (&$line) {
        $line = trim($line);
    });

    $lines = array_filter($lines, function ($line) {
        return $line !== '';
    });

    return implode(PHP_EOL, $lines);
}

function ppress_get_ip_address()
{
    $user_ip = '127.0.0.1';

    $keys = array(
            'HTTP_CLIENT_IP',
            'HTTP_X_FORWARDED_FOR',
            'HTTP_X_FORWARDED',
            'HTTP_X_CLUSTER_CLIENT_IP',
            'HTTP_FORWARDED_FOR',
            'HTTP_FORWARDED',
            'REMOTE_ADDR',
    );

    foreach ($keys as $key) {
        // Bail if the key doesn't exists.
        if ( ! isset($_SERVER[$key])) {
            continue;
        }

        if ($key == 'HTTP_X_FORWARDED_FOR' && ! empty($_SERVER[$key])) {
            //to check ip is pass from proxy
            // can include more than 1 ip, first is the public one
            $_SERVER[$key] = explode(',', $_SERVER[$key]);
            $_SERVER[$key] = $_SERVER[$key][0];
        }

        // Bail if the IP is not valid.
        if ( ! filter_var(wp_unslash(trim($_SERVER[$key])), FILTER_VALIDATE_IP)) {
            continue;
        }

        $user_ip = str_replace('::1', '127.0.0.1', $_SERVER[$key]);
    }

    return apply_filters('ppress_get_ip', $user_ip);
}

/**
 * Admin email address to receive admin notification.
 *
 * @return mixed
 */
function ppress_get_admin_notification_emails()
{
    return ppress_get_setting('admin_email_addresses', ppress_admin_email(), true);
}

/**
 * @return WP_Filesystem_Base|false
 */
function ppress_file_system()
{
    global $wp_filesystem;

    require_once ABSPATH . 'wp-admin/includes/file.php';

    // If for some reason the include doesn't work as expected just return false.
    if ( ! function_exists('\WP_Filesystem')) {
        return false;
    }

    $writable = WP_Filesystem(false, '', true);

    // We consider the directory as writable if it uses the direct transport,
    // otherwise credentials would be needed.
    return ($writable && 'direct' === $wp_filesystem->method) ? $wp_filesystem : false;
}

function ppress_get_file($file)
{
    $content = '';

    $fs = ppress_file_system();

    if ($fs && $fs->exists($file)) {
        $content = $fs->get_contents($file);
    }

    return $content;
}

function ppress_get_error_log($type = 'debug')
{
    $file_token = get_option('ppress_debug_log_token');

    $log_file = PPRESS_ERROR_LOG_FOLDER . "{$type}-{$file_token}.log";

    $file_contents = '';

    if (file_exists($log_file)) {
        $file_contents = @file_get_contents($log_file);
    }

    return $file_contents;
}

function ppress_log_error($message, $type = 'debug')
{
    if (is_array($message) || is_object($message)) $message = wp_json_encode($message);

    $log_folder = PPRESS_ERROR_LOG_FOLDER;

    // does bugs folder exist? if NO, create it.
    if ( ! file_exists($log_folder)) {
        mkdir($log_folder, 0755, true);
    }

    if ( ! file_exists(PPRESS_ERROR_LOG_FOLDER . '/index.php')) {
        ppress_create_index_file(PPRESS_ERROR_LOG_FOLDER);
    }

    //
    $fs = ppress_file_system();

    $file_token = get_option('ppress_debug_log_token');
    if (false === $file_token) {
        // the log is served from its folder under this name: not time-based like uniqid().
        $file_token = bin2hex(random_bytes(16));
        update_option('ppress_debug_log_token', $file_token);
    }

    $filename = "{$type}-{$file_token}.log"; // ex. debug-5c2f6a9b9b5a3.log.
    $file     = $log_folder . $filename;
    $old_file = $log_folder . "{$type}.log";

    // If old file exists, move it.
    if ($fs && $fs->exists($old_file)) {
        $old_content = ppress_get_file($old_file);
        $fs->put_contents($file, $old_content, FS_CHMOD_FILE);

        // Move old file to new location.
        $fs->move($old_file, $file);

        if ($fs->exists($old_file)) {
            $fs->delete($old_file);
        }
    }
    //

    $message = current_time('mysql') . ' - ' . $message . "\r\n\r\n";

    error_log($message, 3, "{$log_folder}{$filename}");
}

function ppress_clear_error_log($type = 'debug')
{
    $file_token = get_option('ppress_debug_log_token');
    @unlink(PPRESS_ERROR_LOG_FOLDER . "{$type}-{$file_token}.log");
    @unlink(PPRESS_ERROR_LOG_FOLDER . $type . '.log');
}

function ppressPOST_var($key, $default = false, $empty = false, $bucket = false)
{
    $bucket = ! $bucket ? $_POST : $bucket;

    if ($empty) {
        return ! empty($bucket[$key]) ? $bucket[$key] : $default;
    }

    return isset($bucket[$key]) ? $bucket[$key] : $default;
}

function ppressGET_var($key, $default = false, $empty = false)
{
    $bucket = $_GET;

    if ($empty) {
        return ! empty($bucket[$key]) ? $bucket[$key] : $default;
    }

    return $bucket[$key] ?? $default;
}

function ppress_var($bucket, $key, $default = false, $empty = false)
{
    if ($empty) {
        return isset($bucket[$key]) && ( ! empty($bucket[$key]) || ppress_is_boolean($bucket[$key]) || is_numeric($bucket[$key])) ? $bucket[$key] : $default;
    }

    return $bucket[$key] ?? $default;
}

function ppress_var_obj($bucket, $key, $default = false, $empty = false)
{
    if ($empty) {
        return isset($bucket->$key) && ( ! empty($bucket->$key) || ppress_is_boolean($bucket->$key)) ? $bucket->$key : $default;
    }

    return $bucket->$key ?? $default;
}

/**
 * Normalize unamed shortcode
 *
 * @param array $atts
 *
 * @return mixed
 */
function ppress_normalize_attributes($atts)
{
    if (is_array($atts)) {
        foreach ($atts as $key => $value) {
            if (is_int($key)) {
                $atts[$value] = true;
                unset($atts[$key]);
            }
        }
    }

    return $atts;
}

function ppress_dnd_field_key_description()
{
    return esc_html__('It must be unique for each field, not a reserve text, in lowercase letters only with an underscore ( _ ) separating words e.g job_title', 'wp-user-avatar');
}

function ppress_reserved_field_keys()
{
    return [
            'ID',
            'id',
            'user_pass',
            'user_login',
            'user_nicename',
            'user_url',
            'user_email',
            'display_name',
            'nickname',
            'first_name',
            'last_name',
            'description',
            'rich_editing',
            'syntax_highlighting',
            'comment_shortcuts',
            'admin_color',
            'use_ssl',
            'user_registered',
            'user_activation_key',
            'spam',
            'show_admin_bar_front',
            'role',
            'locale',
            'deleted',
            'user_level',
            'user_status',
            'user_description'
    ];
}

function ppress_is_boolean($maybe_bool)
{
    if (is_bool($maybe_bool)) {
        return true;
    }

    if (is_string($maybe_bool)) {
        $maybe_bool = strtolower($maybe_bool);

        $valid_boolean_values = array(
                'false',
                'true',
                '0',
                '1',
        );

        return in_array($maybe_bool, $valid_boolean_values, true);
    }

    if (is_int($maybe_bool)) {
        return in_array($maybe_bool, array(0, 1), true);
    }

    return false;
}

function ppress_is_valid_data($value)
{
    return ppress_is_boolean($value) || is_int($value) || ! empty($value);
}

function ppress_filter_empty_array($values)
{
    if ( ! is_array($values)) return $values;

    return array_filter($values, function ($value) {
        return ppress_is_boolean($value) || is_int($value) || ! empty($value);
    });
}

/**
 * Check if HTTP status code is successful.
 *
 * @param int $code
 *
 * @return bool
 */
function ppress_is_http_code_success($code)
{
    $code = absint($code);

    return $code >= 200 && $code <= 299;
}

/**
 * Converts date/time which should be in UTC to timestamp.
 *
 * strtotime uses the default timezone set in PHP which may or may not be UTC.
 *
 * @param $time
 *
 * @return false|int
 */
function ppress_strtotime_utc($time)
{
    return strtotime($time . ' UTC');
}

function ppress_array_flatten($array)
{
    if ( ! is_array($array)) {
        return false;
    }
    $result = array();
    foreach ($array as $key => $value) {
        if (is_array($value)) {
            // we are not doing array_merge here because we wanna keep array keys.
            // PS: The + operator is not an addition, it's a union. If the keys don't overlap then all is good.
            $result = $result + ppress_array_flatten($value);
        } else {
            $result[$key] = $value;
        }
    }

    return $result;
}

/**
 * Sanitizes a string key.
 *
 * Keys are used as internal identifiers. Lowercase alphanumeric characters and underscores are allowed.
 *
 * @param string $key String key
 *
 * @return string Sanitized key
 */
function ppress_sanitize_key($key)
{
    return str_replace('-', '_', sanitize_key($key));
}

function ppress_woocommerce_field_transform($cf_key, $cf_value)
{
    if (class_exists('WooCommerce')) {

        if (in_array($cf_key, ppress_woocommerce_billing_fields())) {
            $cf_value = sprintf(esc_html__('%s (WooCommerce Billing Address)', 'wp-user-avatar'), $cf_value);
        }

        if (in_array($cf_key, ppress_woocommerce_shipping_fields())) {
            $cf_value = sprintf(esc_html__('%s (WooCommerce Shipping Address)', 'wp-user-avatar'), $cf_value);
        }
    }

    return $cf_value;
}

function ppress_custom_fields_key_value_pair($remove_default = false)
{
    $defined_custom_fields = [];

    if ($remove_default === false) {
        $defined_custom_fields[''] = esc_html__('Select...', 'wp-user-avatar');
    }

    foreach (CheckoutFields::standard_billing_fields() as $key => $field) {
        $defined_custom_fields[$key] = $field['label'];
    }

    if (EM::is_premium()) {
        $db_custom_fields = PROFILEPRESS_sql::get_profile_custom_fields();
        $db_contact_infos = PROFILEPRESS_sql::get_contact_info_fields();

        if ( ! empty($db_contact_infos)) {
            foreach ($db_contact_infos as $key => $value) {
                $defined_custom_fields[$key] = $value;
            }
        }

        if ( ! empty($db_custom_fields)) {
            foreach ($db_custom_fields as $db_custom_field) {
                $field_key                         = $db_custom_field['field_key'];
                $defined_custom_fields[$field_key] = ppress_woocommerce_field_transform($field_key, $db_custom_field['label_name']);
            }
        }
    }

    return $defined_custom_fields;
}

function ppress_standard_fields_key_value_pair($remove_default = false)
{
    $fields = [];
    if ($remove_default === false) {
        $fields[''] = esc_html__('Select...', 'wp-user-avatar');
    }

    return array_merge($fields, [
            'first_last_names'  => esc_html__('First and Last Names', 'wp-user-avatar'),
            'last_first_names'  => esc_html__('Last and First Names', 'wp-user-avatar'),
            'username'          => esc_html__('Username', 'wp-user-avatar'),
            'first-name'        => esc_html__('First Name', 'wp-user-avatar'),
            'last-name'         => esc_html__('Last Name', 'wp-user-avatar'),
            'nickname'          => esc_html__('Nickname', 'wp-user-avatar'),
            'display-name'      => esc_html__('Display Name', 'wp-user-avatar'),
            'email'             => esc_html__('Email Address', 'wp-user-avatar'),
            'bio'               => esc_html__('Biography', 'wp-user-avatar'),
            'registration_date' => esc_html__('Registration Date', 'wp-user-avatar'),
    ]);
}

function ppress_standard_custom_fields_key_value_pair($remove_default = false)
{
    $fields = [];

    if ($remove_default === false) {
        $fields[''] = esc_html__('Select...', 'wp-user-avatar');
    }

    $fields[esc_html__('Standard Fields', 'wp-user-avatar')] = ppress_standard_fields_key_value_pair(true);

    if (EM::is_enabled(EM::CUSTOM_FIELDS)) {
        $fields[esc_html__('Custom Fields', 'wp-user-avatar')] = ppress_custom_fields_key_value_pair(true);
    }

    return $fields;
}

/**
 * @param int|bool $user_id
 *
 * @return bool
 */
function ppress_user_has_cover_image($user_id = false)
{
    $user_id = ! $user_id ? get_current_user_id() : $user_id;

    $cover = get_user_meta($user_id, 'pp_profile_cover_image', true);

    return ! empty($cover);
}


/**
 * @param int|bool $user_id
 *
 * @return string|bool
 */
function ppress_get_cover_image_url($user_id = false)
{
    $user_id = ! $user_id ? get_current_user_id() : $user_id;

    $slug = get_user_meta($user_id, 'pp_profile_cover_image', true);

    $url = ! empty($slug) ? PPRESS_COVER_IMAGE_UPLOAD_URL . "$slug" : get_option('wp_user_cover_default_image_url');

    return esc_url_raw($url);
}

function ppress_is_my_own_profile()
{
    global $ppress_frontend_profile_user_obj;

    return is_user_logged_in() && absint(ppress_var_obj($ppress_frontend_profile_user_obj, 'ID')) === get_current_user_id();
}

function ppress_is_my_account_page()
{
    return ppress_post_content_has_shortcode('profilepress-my-account');
}

function ppress_social_network_fields()
{
    return apply_filters('ppress_core_contact_info_fields', [
            Base::cif_facebook  => 'Facebook',
            Base::cif_twitter   => 'X/Twitter',
            Base::cif_linkedin  => 'LinkedIn',
            Base::cif_vk        => 'VK',
            Base::cif_youtube   => 'YouTube',
            Base::cif_instagram => 'Instagram',
            Base::cif_github    => 'GitHub',
            Base::cif_pinterest => 'Pinterest',
            Base::cif_bluesky   => 'Bluesky',
            Base::cif_threads   => 'Threads',
    ]);
}

function ppress_social_login_networks()
{
    return apply_filters('ppress_social_login_networks', [
            'facebook'     => 'Facebook',
            'twitter'      => 'X/Twitter',
            'google'       => 'Google',
            'linkedin'     => 'LinkedIn',
            'microsoft'    => 'Microsoft',
            'yahoo'        => 'Yahoo',
            'amazon'       => 'Amazon',
            'github'       => 'GitHub',
            'wordpresscom' => 'WordPress.com',
            'vk'           => 'VK.com'
    ]);
}

function ppress_mb_function($function_names, $args)
{
    $mb_function_name = $function_names[0];
    $function_name    = $function_names[1];
    if (function_exists($mb_function_name)) {
        $function_name = $mb_function_name;
    }

    return call_user_func_array($function_name, $args);
}

function ppress_recursive_trim($item)
{
    if (is_array($item)) {

        $sanitized_data = [];
        foreach ($item as $key => $value) {
            $sanitized_data[$key] = ppress_recursive_trim($value);
        }

        return $sanitized_data;
    }

    return trim($item);
}

function ppress_check_type_and_ext($file, $accepted_mime_types = [], $accepted_file_ext = [])
{

    if (empty($file_name)) {
        $file_name = $file['name'];
    }

    $tmp_name = $file['tmp_name'];

    $wp_filetype = wp_check_filetype_and_ext($tmp_name, $file_name);

    $ext             = $wp_filetype['ext'];
    $type            = $wp_filetype['type'];
    $proper_filename = $wp_filetype['proper_filename'];

    // When a proper_filename value exists, it could be a security issue if it's different than the original file name.
    if ($proper_filename && strtolower($proper_filename) !== strtolower($file_name)) {
        return new WP_Error('invalid_file', esc_html__('There was an problem while verifying your file.', 'wp-user-avatar'));
    }

    // If either $ext or $type are empty, WordPress doesn't like this file and we should bail.
    if ( ! $ext) {
        return new WP_Error('illegal_extension', esc_html__('Sorry, this file extension is not permitted for security reasons.', 'wp-user-avatar'));
    }

    if ( ! $type) {
        return new WP_Error('illegal_type', esc_html__('Sorry, this file type is not permitted for security reasons.', 'wp-user-avatar'));
    }

    if ( ! empty($accepted_mime_types) && ! in_array($type, $accepted_mime_types)) {
        return new WP_Error('illegal_type', esc_html__('Error: The file you uploaded is not accepted on our website.', 'wp-user-avatar'));
    }

    if ( ! empty($accepted_file_ext) && ! in_array($ext, $accepted_file_ext)) {
        return new WP_Error('illegal_type', esc_html__('Error: The file you uploaded is not accepted on our website.', 'wp-user-avatar'));
    }

    return true;
}

function ppress_decode_html_strip_tags($val)
{
    return strip_tags(html_entity_decode($val));
}

function ppress_content_http_redirect($myURL)
{
    ?>
    <script type="text/javascript">
        window.location.href = "<?php echo $myURL;?>"
    </script>
    <meta http-equiv="refresh" content="0; url=<?php echo $myURL; ?>">
    Please wait while you are redirected...or
    <a href="<?php echo $myURL; ?>">Click Here</a> if you do not want to wait.
    <?php
}

function ppress_do_admin_redirect($url)
{
    if ( ! headers_sent()) {
        wp_safe_redirect($url);
        exit;
    }

    ppress_content_http_redirect($url);
}

function ppress_is_json($str)
{
    $json = json_decode($str);

    return $json && $str != $json;
}

function ppress_clean($var, $callback = 'sanitize_textarea_field')
{
    if (is_array($var)) {
        return array_map(function ($value) use ($callback) {
            return ppress_clean($value, $callback);
        }, $var);
    } else {
        return is_scalar($var) ? call_user_func($callback, $var) : $var;
    }
}

/**
 * Strip shortcode tags until the value stops changing.
 *
 * strip_shortcodes() makes a single non-recursive pass, so a nested tag such as
 * "[profile-[profile-email]email]" comes out of it as a working shortcode.
 *
 * By default, any bracket left over afterwards is entity-encoded so that partial
 * fragments (e.g. "[pp-custom-html" in one field and "[pp-custom-html. ...]" in
 * another) can't be recombined into a live shortcode once separately rendered
 * values are concatenated and passed through do_shortcode() again.
 *
 * @param mixed $var
 * @param bool $neutralize
 *
 * @return mixed
 */
function ppress_strip_shortcodes($var, $neutralize = true)
{
    return ppress_clean($var, function ($value) use ($neutralize) {
        if ( ! is_string($value)) return $value;

        while ($value !== ($stripped = strip_shortcodes($value))) {
            $value = $stripped;
        }

        return $neutralize ? ppress_neutralize_shortcodes($value) : $value;
    });
}

/**
 * Entity-encode square brackets so the value can never be parsed as (part of) a shortcode.
 * Browsers render &#x5B; and &#x5D; as [ and ], so the displayed text is unchanged.
 * Hex entities are used because do_shortcode() runs unescape_invalid_shortcodes(), which
 * converts &#91; and &#93; back into real brackets and would undo the neutralization.
 *
 * @param mixed $var
 *
 * @return mixed
 */
function ppress_neutralize_shortcodes($var)
{
    if (is_array($var)) return array_map('ppress_neutralize_shortcodes', $var);

    return is_string($var) ? str_replace(['[', ']'], ['&#x5B;', '&#x5D;'], $var) : $var;
}

/**
 * Lightweight, allowlist-only alternative to html_entity_decode() for user-supplied HTML.
 *
 * Only entity-encoded basic formatting tags without attributes (e.g. &lt;strong&gt;) are revived,
 * plus &lt;a href="..."&gt; whose URL goes through esc_url(). Anything carrying other attributes
 * (class, style, data-*, on*) stays inert text, so a stored value can never smuggle in markup
 * that front-end scripts initialise on.
 *
 * Replacements are applied only in text. An encoded anchor inside a tag or attribute is left
 * alone: writing a raw quote there ends the attribute and the browser can treat the rest of
 * the value as new attributes. Callers must run wp_kses_post() on the result before output,
 * so revived markup is sanitized last.
 *
 * @param string $value
 *
 * @return string
 */
function ppress_decode_basic_html($value)
{
    if ( ! is_string($value) || $value === '') return $value;

    $tags = 'b|strong|i|em|u|s|del|br|p|ul|ol|li|blockquote|code|pre|h[2-6]';
    $lt   = '(?:&lt;|&#0*60;|&#x0*3c;)';
    $gt   = '(?:&gt;|&#0*62;|&#x0*3e;)';
    $q    = '(?:&quot;|&#0*34;|&#x0*22;|"|&#0*39;|&#x0*27;|\')';

    $decode_text = static function ($text) use ($tags, $lt, $gt, $q) {
        if ( ! is_string($text) || $text === '') return $text;

        $text = preg_replace_callback("~$lt(/?)($tags)\s*/?$gt~i", function ($m) {
            $tag = strtolower($m[2]);

            if ($tag === 'br') return '<br>';

            return '<' . $m[1] . $tag . '>';
        }, $text);

        $text = preg_replace_callback("~{$lt}a\s+href\s*=\s*$q([^\"'<>\s]+?)$q\s*$gt~i", function ($m) {
            $url = esc_url(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));

            if ($url === '' || preg_match('/[\\s<>"\']/', $url)) return $m[0];

            return '<a href="' . esc_attr($url) . '" rel="nofollow ugc">';
        }, $text);

        return preg_replace("~$lt/a\s*$gt~i", '</a>', $text);
    };

    $length = strlen($value);
    $out    = '';
    $i      = 0;

    while ($i < $length) {
        if ($value[$i] === '<') {
            $gt = ppress_html_tag_end($value, $i);

            // Unclosed markup may be an attribute value. Do not decode it.
            if ($gt === false) {
                $out .= substr($value, $i);
                break;
            }

            $out .= substr($value, $i, $gt - $i + 1);
            $i   = $gt + 1;
            continue;
        }

        $next = strpos($value, '<', $i);

        if ($next === false) {
            $out .= $decode_text(substr($value, $i));
            break;
        }

        $out .= $decode_text(substr($value, $i, $next - $i));
        $i   = $next;
    }

    // stops an unclosed tag in the bio from bleeding into the rest of the page.
    return force_balance_tags($out);
}

/**
 * Offset of the tag closer, ignoring quotes so a ">" inside an attribute does not end the tag.
 *
 * @param string $value
 * @param int    $start offset of "<"
 *
 * @return int|false
 */
function ppress_html_tag_end($value, $start)
{
    $length = strlen($value);
    $quote  = '';

    for ($i = $start; $i < $length; $i++) {
        $char = $value[$i];

        if ($quote !== '') {
            if ($char === $quote) $quote = '';
            continue;
        }

        if ($char === '"' || $char === "'") {
            $quote = $char;
            continue;
        }

        if ($char === '>') return $i;
    }

    return false;
}

/**
 * Build a social-login shortcode whose redirect cannot break out into another shortcode.
 *
 * esc_url_raw() keeps "[" and "]". Percent-encode them: HTML entities would be passed
 * through to the redirect callback and corrupt the URL.
 *
 * @param mixed $type
 * @param mixed $redirect
 *
 * @return string
 */
function ppress_social_login_shortcode($type, $redirect)
{
    $type = sanitize_key(is_scalar($type) ? (string)$type : '');
    if ($type === '' || ! array_key_exists($type, ppress_social_login_networks())) return '';

    $redirect = str_replace(['[', ']'], ['%5B', '%5D'], is_scalar($redirect) ? (string)$redirect : '');

    return sprintf('[pp-social-login type="%s" redirect="%s"]', $type, $redirect);
}

/**
 * Neutralize shortcodes in fully-assembled template buffers before outer do_shortcode() execution.
 *
 * Prevents split shortcode fragments from recombining across HTML element boundaries
 * and disarms builder-only shortcodes like pp-custom-html in assembled buffers.
 *
 * @param string $content
 *
 * @return string
 */
function ppress_neutralize_buffer_shortcodes($content)
{
    if (empty($content) || ! is_string($content)) {
        return $content;
    }

    // Neutralize any pp-custom-html shortcodes in the assembled buffer (these are only
    // intended to be parsed individually during listing generation, not in outer buffers).
    $content = preg_replace('/\[(\/?pp-custom-html\b[^\]]*)\]/i', '&#x5B;$1&#x5D;', $content);

    // Neutralize any '[' that spans across HTML tag delimiters ('<' or '>') before a closing ']'
    $content = preg_replace('/\[(?=[^\]]*[<>])/', '&#x5B;', $content);

    // Neutralize any unterminated '[' (opening bracket without any matching closing bracket)
    $content = preg_replace('/\[(?![^\[]*\])/', '&#x5B;', $content);

    return $content;
}

/**
 * Whether a custom field may be set from a request that posted it.
 *
 * Registration, edit profile, My Account, checkout and the wp-admin profile screen all accept any custom field
 * that is posted, not only the ones the form shows. A field a site keeps for admins (e.g. "account_verified") is
 * turned off on My Account with the ppress_myaccount_edit_profile_disable_{key} filter; that now also stops users
 * setting it by posting it. Users who can edit_users (admins) may set any field.
 *
 * At registration the disable filter doesn't apply: sites use it for fields set at signup and read-only after.
 * Use ppress_custom_field_user_editable to refuse a field there too.
 *
 * @param string $field_key
 * @param int $user_id the user being edited, 0 when registering.
 * @param string $context registration, edit_profile, checkout or admin_profile.
 *
 * @return bool
 */
function ppress_custom_field_user_editable($field_key, $user_id = 0, $context = 'edit_profile')
{
    if (current_user_can('edit_users')) {
        $editable = true;
    } elseif ('registration' === $context) {
        $editable = true;
    } else {
        $editable = ! apply_filters('ppress_myaccount_edit_profile_disable_' . $field_key, false, $user_id);
    }

    return (bool)apply_filters('ppress_custom_field_user_editable', $editable, $field_key, $user_id, $context);
}

/**
 * Filter admin-supplied markup through wp_kses_post for users without the unfiltered_html capability
 * (e.g. sub-site administrators on multisite). Strings without markup are returned untouched so CSS keeps working.
 *
 * @param mixed $value
 *
 * @return mixed
 */
function ppress_kses_unless_unfiltered_html($value)
{
    if (current_user_can('unfiltered_html')) return $value;

    if (is_array($value)) return array_map('ppress_kses_unless_unfiltered_html', $value);

    if (is_string($value) && strpos($value, '<') !== false) return wp_kses_post($value);

    return $value;
}

/**
 * Signature binding a submitted form ID to a form that was actually rendered.
 *
 * Why this exists: login and registration forms post their ID in a plain hidden input (login_form_id,
 * signup_form_id, pp_melange_id). The ID decides security-relevant behaviour: the role a new user gets
 * (REGISTRATION_USER_ROLE meta, the reg-select-role allow-list) and which per-form validators run (invite codes,
 * reCAPTCHA, Turnstile in Libsodium only enforce on forms that contain their field). Without a signature,
 * a client could post form_id=0 to skip those validators, or post the ID of another (even unpublished) form
 * to get its role.
 *
 * Rendered next to the ID by ppress_form_signature_field() and checked by ppress_verify_form_signature() at
 * every entry point: AjaxHandler::ajax_login_func / ajax_signup_func, FormProcessor::process_login_form /
 * process_registration_form and TabbedWidgetDependency::login / registration.
 *
 * Deterministic (no time component or user ID) so it keeps working on cached pages. Anyone can read the
 * signature of a form that's displayed somewhere, which is fine: the point is that only rendered forms can
 * be submitted.
 *
 * Form types: FormRepository::LOGIN_TYPE, REGISTRATION_TYPE, MELANGE_TYPE (signature in pp_melange_sig) and
 * 'tabbed' for the tabbed widget, which has no form ID (always 0).
 *
 * @param int|string $form_id
 * @param string $form_type registration, login, melange or tabbed.
 *
 * @return string
 */
function ppress_form_signature($form_id, $form_type)
{
    return wp_hash(sprintf('ppress_form|%s|%d', $form_type, absint($form_id)), 'nonce');
}

/**
 * @param int|string $form_id
 * @param string $form_type
 * @param string $field_name
 *
 * @return string
 */
function ppress_form_signature_field($form_id, $form_type, $field_name = 'ppress_form_sig')
{
    return sprintf(
        '<input type="hidden" name="%s" value="%s">',
        esc_attr($field_name),
        esc_attr(ppress_form_signature($form_id, $form_type))
    );
}

/**
 * Verify a submitted form ID was rendered by ProfilePress and not picked by the client.
 *
 * Custom login/registration forms that ProfilePress didn't render (custom HTML posting to pp_ajax_login or
 * pp_ajax_signup) fail this check. Sites that need them can use the ppress_verify_form_signature filter.
 *
 * @see ppress_form_signature() for why this exists.
 *
 * @param int|string $form_id
 * @param string $form_type
 * @param mixed $signature
 *
 * @return bool
 */
function ppress_verify_form_signature($form_id, $form_type, $signature)
{
    $form_id = absint($form_id);

    // tabbed widget forms have no ID; every other form must have one.
    if ($form_type !== 'tabbed' && $form_id < 1) $verified = false;
    elseif ( ! is_string($signature) || '' === $signature) $verified = false;
    else $verified = hash_equals(ppress_form_signature($form_id, $form_type), $signature);

    return (bool)apply_filters('ppress_verify_form_signature', $verified, $form_id, $form_type, $signature);
}

/**
 * @return string
 */
function ppress_invalid_form_submission_message()
{
    return esc_html__('Invalid form submission. Please reload the page and try again.', 'wp-user-avatar');
}

/**
 * Make a form notice (the error or success box above a login, registration, password reset or edit profile form)
 * a live region so screen readers announce it: role="alert" for errors, role="status" with aria-live="polite" for
 * success and info notices.
 *
 * The role goes on the notice's outer element. A notice that already has a role is returned unchanged, so it is
 * safe to call more than once. A notice that is plain text or starts with e.g. a heading is wrapped in a plain div.
 *
 * @param string $notice HTML of the notice.
 * @param string $type 'error', 'success' or 'info'. Empty to tell from the outer element's class: a class such as
 *                     "success", "pp-alert-success" or "ppress-info" makes it a status, anything else an alert.
 *
 * @return string
 */
function ppress_form_notice_a11y($notice, $type = '')
{
    if ( ! is_string($notice) || '' === trim($notice)) return $notice;

    $containers = ['div', 'p', 'section', 'aside', 'span', 'ul', 'ol'];

    $has_container = preg_match('#^\s*(?:<!--.*?-->\s*)*<([a-z][a-z0-9]*)\b([^>]*)>#is', $notice, $match, PREG_OFFSET_CAPTURE) &&
                     in_array(strtolower($match[1][0]), $containers, true);

    if ($has_container && preg_match('#\srole\s*=#i', $match[2][0])) return $notice;

    if (empty($type)) {
        $type = 'error';
        if ($has_container && preg_match('#\sclass\s*=\s*(["\'])(.*?)\1#is', $match[2][0], $class)) {
            foreach (preg_split('#\s+#', strtolower($class[2])) as $token) {
                if (preg_match('#(^|[-_])(success|info)$#', $token)) {
                    $type = 'success';
                    break;
                }
            }
        }
    }

    $atts = in_array($type, ['success', 'info', 'status'], true) ? ' role="status" aria-live="polite"' : ' role="alert"';

    if ( ! $has_container) return '<div' . $atts . '>' . $notice . '</div>';

    // at the end of the opening tag, so code matching e.g. '<div class="' still finds the notice.
    $offset = $match[0][1] + strlen(rtrim($match[0][0], '/>'));

    return substr($notice, 0, $offset) . $atts . substr($notice, $offset);
}

/**
 * Signature over the validation rules of a registration form: its required fields and whether the password
 * meter is enforced.
 *
 * Both used to be hidden inputs the server trusted as posted, so a client could drop them to skip the checks.
 * The rules are recorded while the form's fields render (RegistrationFormBuilder::get_rendered_rules()) and
 * output, signed, by ppress_registration_rules_field(). Like ppress_form_signature(), it's deterministic so
 * cached pages keep working, and it's bound to the form ID so another form's (weaker) rules can't be reused.
 *
 * @param int|string $form_id
 * @param string $form_type FormRepository::REGISTRATION_TYPE or MELANGE_TYPE.
 * @param array $required_fields field keys.
 * @param bool $password_meter
 *
 * @return string
 */
function ppress_registration_rules_signature($form_id, $form_type, $required_fields, $password_meter)
{
    $required_fields = array_unique(array_map('strval', $required_fields));
    sort($required_fields);

    return wp_hash(
        sprintf('ppress_reg_rules|%s|%d|%s|%d', $form_type, absint($form_id), implode(',', $required_fields), $password_meter ? 1 : 0),
        'nonce'
    );
}

/**
 * Output the rules recorded while the registration form's fields rendered, then reset them for the next form.
 *
 * @param int|string $form_id
 * @param string $form_type
 *
 * @return string
 */
function ppress_registration_rules_field($form_id, $form_type)
{
    $rules = \ProfilePress\Core\ShortcodeParser\Builder\RegistrationFormBuilder::get_rendered_rules();
    \ProfilePress\Core\ShortcodeParser\Builder\RegistrationFormBuilder::reset_rendered_rules();

    $required_fields = array_keys($rules['required']);

    return sprintf(
        '<input type="hidden" name="ppress_required_fields" value="%s"><input type="hidden" name="ppress_password_meter" value="%s"><input type="hidden" name="ppress_rules_sig" value="%s">',
        esc_attr(implode(',', $required_fields)),
        $rules['password_meter'] ? '1' : '0',
        esc_attr(ppress_registration_rules_signature($form_id, $form_type, $required_fields, $rules['password_meter']))
    );
}

/**
 * Verify the posted registration rules and return them.
 *
 * Custom registration forms that ProfilePress didn't render fail this check. Sites that need them can return
 * the rules to apply from the ppress_verify_registration_rules filter.
 *
 * @param int|string $form_id
 * @param string $form_type
 * @param array $post submitted form data.
 *
 * @return array|false ['required' => field keys, 'password_meter' => bool], or false if the signature is invalid.
 */
function ppress_verify_registration_rules($form_id, $form_type, $post)
{
    $required_fields = isset($post['ppress_required_fields']) && is_string($post['ppress_required_fields']) ? $post['ppress_required_fields'] : '';
    $required_fields = array_values(array_filter(explode(',', $required_fields), 'strlen'));
    $password_meter  = isset($post['ppress_password_meter']) && '1' === $post['ppress_password_meter'];
    $signature       = isset($post['ppress_rules_sig']) && is_string($post['ppress_rules_sig']) ? $post['ppress_rules_sig'] : '';

    $rules = false;

    if ('' !== $signature && hash_equals(ppress_registration_rules_signature($form_id, $form_type, $required_fields, $password_meter), $signature)) {
        $rules = ['required' => $required_fields, 'password_meter' => $password_meter];
    }

    return apply_filters('ppress_verify_registration_rules', $rules, $form_id, $form_type, $post);
}

/**
 * Strip shortcode tag and sanitize data
 *
 * @param $var
 *
 * @return mixed
 */
function ppress_strip_shortcodes_clean($var)
{
    // stored raw; neutralized on output instead so saved values aren't entity-encoded.
    return ppress_strip_shortcodes(ppress_clean($var), false);
}

/**
 * @param $s
 *
 * @return bool
 * @see https://stackoverflow.com/a/23810738/2648410
 */
function ppress_is_base64($s)
{
    // Check if there are valid base64 characters
    if ( ! preg_match('/^[a-zA-Z0-9\/\r\n+]*={0,2}$/', $s)) return false;

    // Decode the string in strict mode and check the results
    $decoded = base64_decode($s, true);
    if (false === $decoded) return false;

    // Encode the string again
    if (base64_encode($decoded) != $s) return false;

    return true;
}

/**
 * @param int $plan_id Plan ID or Subscription ID if change plan URL
 * @param bool $is_change_plan set to true to return checkout url to change plan
 *
 * @return false|string
 */
function ppress_plan_checkout_url($plan_id, $is_change_plan = false)
{
    $page_id = ppress_settings_by_key('checkout_page_id');

    if ( ! empty($page_id)) {

        $cid = $is_change_plan ? 'change_plan' : 'plan';

        return add_query_arg($cid, absint($plan_id), get_permalink($page_id));
    }

    return false;
}

/**
 * Generate unique ID for each optin form.
 *
 * @param int $length
 *
 * @return string
 */
function ppress_generateUniqueId($length = 10)
{
    $characters       = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $charactersLength = strlen($characters);
    $randomString     = '';
    for ($i = 0; $i < $length; $i++) {
        $randomString .= $characters[random_int(0, $charactersLength - 1)];
    }

    return ppress_md5(time() . $randomString);
}

function ppress_render_view($template, $vars = [], $parentDir = '')
{
    if (empty($parentDir)) $parentDir = dirname(__FILE__, 2) . '/templates/';

    $path = $parentDir . $template . '.php';

    extract($vars);
    ob_start();
    require apply_filters('ppress_render_view', $path, $vars, $template, $parentDir);
    echo apply_filters('ppress_render_view_output', ob_get_clean(), $template, $vars, $parentDir);
}

function ppress_post_content_has_shortcode($tag = '', $post = null)
{
    if (is_null($post)) {
        global $post;
    }

    return is_singular() && is_a($post, 'WP_Post') && has_shortcode($post->post_content, $tag);
}

function ppress_maybe_define_constant($name, $value)
{
    if ( ! defined($name)) {
        define($name, $value);
    }
}

function ppress_upgrade_urls_affilify($url)
{
    return apply_filters('ppress_pro_upgrade_url', $url);
}

function ppress_cache_transform($cache_key, $callback)
{
    // If the cache key does not exist, compute the value and cache it.
    if ( ! isset($GLOBALS['ppress_cache_transform'][$cache_key])) {
        $GLOBALS['ppress_cache_transform'][$cache_key] = $callback();
    }

    // Return the cached result.
    return $GLOBALS['ppress_cache_transform'][$cache_key];
}

/**
 * Removes values cached by ppress_cache_transform() for the rest of the request.
 *
 * @param string $prefix only remove keys starting with this. Empty removes everything.
 */
function ppress_cache_transform_flush($prefix = '')
{
    if (empty($GLOBALS['ppress_cache_transform'])) return;

    if ($prefix === '') {
        $GLOBALS['ppress_cache_transform'] = [];

        return;
    }

    foreach (array_keys($GLOBALS['ppress_cache_transform']) as $key) {
        if (strpos($key, $prefix) === 0) unset($GLOBALS['ppress_cache_transform'][$key]);
    }
}

/**
 * Whether checkout should refuse a plan because the customer already has an active subscription to it.
 *
 * @param PlanEntity $plan
 * @param int $user_id
 *
 * @return bool
 */
function ppress_is_plan_repurchase_blocked($plan, $user_id)
{
    if ( ! $user_id || ! \ProfilePress\Core\Membership\Models\Customer\CustomerFactory::fromUserId($user_id)->has_active_subscription($plan->id)) {
        return false;
    }

    // e.g. buying a one-time plan again to renew time-limited course access.
    return ! apply_filters('ppress_checkout_allow_repurchase', false, $plan, $user_id);
}

function ppress_form_has_field($form_id, $form_type, $field_shortcode_tag)
{
    if (FR::is_drag_drop($form_id, $form_type)) {

        $settings = FR::form_builder_fields_settings($form_id, $form_type);

        $found_field = wp_list_filter($settings, ['fieldType' => $field_shortcode_tag]);

        if ( ! empty($found_field)) return true;

    } else {

        $registration_structure = FR::get_form_meta($form_id, $form_type, FR::FORM_STRUCTURE);

        // find the first occurrence of reg-select-role shortcode.
        preg_match('/\[' . $field_shortcode_tag . '.*\]/', $registration_structure, $matches);

        if ( ! empty($matches[0])) return true;
    }

    return false;
}

/**
 * Replaces {{field}} placeholders with the user's profile fields, user properties and user meta.
 *
 * Secrets are never filled in, whatever the template asks for: password hashes, password reset keys and login session
 * tokens. Values that are lists are joined; lists of lists are left out.
 *
 * Values are what members typed, so they're escaped when emails are sent as HTML: markup in a member's field shows as
 * text instead of becoming part of the email. Subjects are decoded again when sent (SendEmail), as they're plain text.
 *
 * @param string $message
 * @param WP_User $user
 * @param bool|null $escape whether to escape values for HTML. Default: when emails are sent as HTML.
 *
 * @return string
 */
function ppress_custom_profile_field_search_replace($message, $user, $escape = null)
{
    if ( ! $user instanceof WP_User) return $message;

    // handle support for custom fields placeholder.
    preg_match_all('#({{[a-z_-]+}})#', (string)$message, $matches);

    if ( ! empty($matches[1])) {

        $secret = apply_filters('ppress_placeholder_secret_user_fields', ['user_pass', 'user_activation_key', 'session_tokens']);

        if (is_null($escape)) {
            $escape = ppress_get_setting('email_content_type', 'text/html', true) == 'text/html';
        }

        $escape = (bool)apply_filters('ppress_escape_placeholder_user_fields', $escape, $user);

        foreach (array_unique($matches[1]) as $match) {

            $key = str_replace(['{', '}'], '', $match);

            $value = '';

            $field_type = PROFILEPRESS_sql::get_field_type($key);

            if (in_array($key, $secret, true)) {
                $value = '';
            } elseif ($field_type == 'file') {
                $value = FrontendProfileBuilder::get_user_uploaded_file($user->ID, $key);
            } elseif (isset($user->{$key})) {

                $value = $user->{$key};

                if (is_array($value)) $value = implode(', ', array_filter($value, 'is_scalar'));

                // uploaded files above are links ProfilePress builds; these are what the member typed.
                if ($escape) $value = esc_html((string)$value);
            }

            $message = str_replace($match, (string)$value, $message);
        }
    }

    return $message;
}

/**
 * Replaces an email's placeholders with their values, then {{field}} placeholders with the user's fields, in one pass:
 * a value is never read again for placeholders. Values can come from members (a name, a billing field, a comment), so a
 * member whose first name is "{{user_email}}" gets that text, not their email address.
 *
 * @param string $content
 * @param string[] $search placeholders, e.g. {{first_name}}.
 * @param string[] $replace their values, in the same order.
 * @param WP_User|null $user for {{field}} placeholders. None without a user.
 *
 * @return string
 */
function ppress_replace_placeholders($content, $search, $replace, $user = null)
{
    $content = (string)$content;
    $search  = array_values((array)$search);
    $replace = array_values((array)$replace);
    $tokens  = [];

    // each placeholder becomes a token no placeholder or {{field}} can match, until the very end.
    foreach ($search as $i => $placeholder) {

        if ( ! is_string($placeholder) || '' === $placeholder || ! array_key_exists($i, $replace)) continue;

        if (strpos($content, $placeholder) === false) continue;

        $token = "\x1A" . $i . "\x1A";

        $content        = str_replace($placeholder, $token, $content);
        $tokens[$token] = is_scalar($replace[$i]) || is_null($replace[$i]) ? (string)$replace[$i] : '';
    }

    if ($user instanceof WP_User) {
        $content = ppress_custom_profile_field_search_replace($content, $user);
    }

    // strtr replaces in one pass, so a value is never searched again.
    return strtr($content, $tokens);
}

/**
 * IDs saved under a plan extras key (e.g. tutorlms_courses, learndash_groups) across the customer's
 * active subscriptions other than the given one.
 *
 * Used by LMS and community integrations when a subscription is cancelled or expired so courses,
 * groups etc. still granted by another active subscription aren't revoked.
 *
 * @param \ProfilePress\Core\Membership\Models\Subscription\SubscriptionEntity $subscription
 * @param string $plan_extras_key
 *
 * @return int[]
 */
function ppress_get_other_active_subscriptions_plan_extras($subscription, $plan_extras_key)
{
    $customer = $subscription->get_customer();

    if ( ! $customer->exists()) return [];

    return ppress_get_user_active_plan_extras($customer->user_id, $plan_extras_key, $subscription->id);
}

/**
 * IDs saved under a plan extras key across a user's active subscriptions, optionally leaving one out.
 *
 * Counts subscriptions add-ons grant through ppress_customer_active_subscriptions (e.g. a seat on a team plan), and
 * works for users who aren't customers, e.g. a team member whose seat is being removed. Seats count in wp-admin too
 * (ppress_team_seats_in_admin), where the add-on hides them from lists: an admin cancelling one subscription mustn't take
 * away what the user still has through a team.
 *
 * @param int $user_id
 * @param string $plan_extras_key
 * @param int $exclude_subscription_id
 *
 * @return int[]
 */
function ppress_get_user_active_plan_extras($user_id, $plan_extras_key, $exclude_subscription_id = 0)
{
    $ids = [];

    $customer = \ProfilePress\Core\Membership\Models\Customer\CustomerFactory::fromUserId($user_id);

    if ( ! $customer->user_exists()) return $ids;

    add_filter('ppress_team_seats_in_admin', '__return_true', 999);

    $active_subs = $customer->get_active_subscriptions();

    remove_filter('ppress_team_seats_in_admin', '__return_true', 999);

    foreach ($active_subs as $active_sub) {

        if ((int)$active_sub->id === (int)$exclude_subscription_id) continue;

        $items = $active_sub->get_plan()->get_plan_extras($plan_extras_key);

        if (is_array($items)) {
            $ids = array_merge($ids, array_map('absint', array_filter($items)));
        }
    }

    return array_values(array_unique($ids));
}
