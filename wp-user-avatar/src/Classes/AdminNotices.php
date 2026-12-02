<?php

namespace ProfilePress\Core\Classes;

use ProfilePress\Core\Membership\PaymentMethods\AbstractPaymentMethod;
use ProfilePress\Core\Membership\PaymentMethods\Stripe\Helpers;
use ProfilePress\Core\DBUpdates;
use ProfilePressVendor\PAnD;

class AdminNotices
{
    public function __construct()
    {
        add_action('admin_init', function () {

            if (ppress_is_admin_page()) {
                remove_all_actions('admin_notices');
            }

            add_action('admin_notices', [$this, 'admin_notices_bucket']);

            add_filter('removable_query_args', [$this, 'removable_query_args']);
        });

        if (class_exists('\ProfilePressVendor\PAnD')) {
            // persist admin notice dismissal initialization
            add_action('admin_init', array('ProfilePressVendor\PAnD', 'init'));
            add_action('wp_ajax_dismiss_admin_notice', function () {
                // the dismissal nonce is printed for every logged-in user, so also require admin capability.
                if ( ! current_user_can('manage_options')) return;

                \ProfilePressVendor\PAnD::dismiss_admin_notice();
            });
        }
        add_action('admin_init', array($this, 'act_on_request'));

        add_filter('admin_body_class', [$this, 'add_admin_body_class']);
    }

    public function add_admin_body_class($classes)
    {
        $current_screen = get_current_screen();

        if (empty ($current_screen)) return $classes;

        if (false !== strpos($current_screen->id, 'ppress-')) {
            // Leave space on both sides so other plugins do not conflict.
            $classes .= ' ppress-admin ';
        }

        global $wp_version;

        if (version_compare($wp_version, '6.9.4', '>')) {
            $classes .= ' ppressWP7higher';
        }

        return $classes;
    }

    public function admin_notices_bucket()
    {
        do_action('ppress_admin_notices');

        $this->test_mode_notice();

        $this->db_index_update_failed();

        $this->seo_friendly_permalink_not_set();

        $this->connect_enabled_stripe_method();

        $this->registration_disabled_notice();

        $this->create_plugin_pages();

        $this->review_plugin_notice();

        $this->addons_promo_notices();
    }

    public function act_on_request()
    {
        if ( ! empty($_GET['ppress_admin_action'])) {

            if ( ! current_user_can('manage_options') || ! isset($_GET['_wpnonce']) || ! wp_verify_nonce($_GET['_wpnonce'], 'ppress_admin_action')) {
                return;
            }

            if ($_GET['ppress_admin_action'] == 'dismiss_leave_review_forever') {
                update_option('ppress_dismiss_leave_review_forever', true);
            }

            if ($_GET['ppress_admin_action'] == 'enable_registration' && ! is_multisite()) {
                update_option('users_can_register', 1);
                wp_safe_redirect(wp_get_referer() ?: admin_url());
                exit;
            }

            wp_safe_redirect(esc_url_raw(remove_query_arg(['ppress_admin_action', '_wpnonce'])));
            exit;
        }
    }

    /**
     * One-click URL that turns on "Anyone can register". Multisite registration is a network setting.
     */
    public static function enable_registration_url()
    {
        if (is_multisite()) return network_admin_url('settings.php');

        return wp_nonce_url(add_query_arg('ppress_admin_action', 'enable_registration', admin_url()), 'ppress_admin_action');
    }

    public function test_mode_notice()
    {
         if (apply_filters('ppress_show_test_mode_notice', true) && ppress_is_test_mode() && current_user_can('manage_options')) {
            $link = add_query_arg(
                    ['view' => 'payments', 'section' => 'payment-methods'],
                    PPRESS_SETTINGS_SETTING_PAGE
            );

            $notice = sprintf(__('<strong>Important:</strong> No real payment is being processed because ProfilePress is in test mode. Go to <a href="%s">Payment method settings</a> to disable test mode.', 'wp-user-avatar'), $link);
            ?>
            <div class="notice notice-warning">
                <p><?php echo $notice; ?></p>
            </div>
            <?php
        }
    }

    /**
     * The database update that indexes the orders tables (DBUpdates::update_routine_20()) failed, e.g. because the
     * database user may not alter tables. Later updates wait behind it, and it's only retried once a day, so admins are
     * told on ProfilePress screens and the dashboard. Dismissing it hides it until the next failed attempt.
     */
    public function db_index_update_failed()
    {
        // ppress_db_ver is autoloaded: no query once the update is done.
        if ((int)get_option('ppress_db_ver', 0) >= 20) return;

        if ( ! current_user_can('manage_options')) return;

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ( ! ppress_is_admin_page() && ( ! $screen || 'dashboard' !== $screen->id)) return;

        $failure = get_option(DBUpdates::INDEX_UPDATE_ERROR);
        if ( ! is_array($failure) || empty($failure['time'])) return;

        if ( ! PAnD::is_admin_notice_active(DBUpdates::INDEX_UPDATE_NOTICE . '-forever')) return;

        $errors = isset($failure['errors']) && is_array($failure['errors']) ? $failure['errors'] : [];

        $details = '';
        foreach ($errors as $error) {
            if ( ! empty($error['error'])) {
                $details .= sprintf('<p>%s <code>%s</code></p>', esc_html__('Database error:', 'wp-user-avatar'), esc_html($error['error']));
            }
        }

        $sql = implode("\n", wp_list_pluck($errors, 'sql'));
        if ('' !== $sql) {
            $details .= sprintf('<p>%s</p><pre style="white-space:pre-wrap">%s</pre>', esc_html__('The SQL to run:', 'wp-user-avatar'), esc_html($sql));
        }

        printf(
            '<div data-dismissible="%1$s-forever" class="notice notice-error is-dismissible"><p><strong>%2$s</strong> %3$s</p>%4$s</div>',
            esc_attr(DBUpdates::INDEX_UPDATE_NOTICE),
            esc_html__('ProfilePress couldn\'t update its database.', 'wp-user-avatar'),
            esc_html(sprintf(
                __('Adding indexes to the orders tables failed on %s, and later database updates wait until it succeeds. It is tried again once a day. To fix it, ask your host to give the database user the ALTER permission, or run the SQL below on your database.', 'wp-user-avatar'),
                ppress_format_date_time((int)$failure['time'])
            )),
            $details
        );
    }

    /**
     * Display one-time admin notice to review plugin at least 7 days after installation
     */
    public function review_plugin_notice()
    {
        if ( ! current_user_can('manage_options')) return;

        if ( ! PAnD::is_admin_notice_active('ppress-review-plugin-notice-forever')) return;

        if (get_option('ppress_dismiss_leave_review_forever', false)) return;

        $install_date = get_option('ppress_install_date', '');

        if (empty($install_date)) return;

        $diff = round((time() - strtotime($install_date)) / 24 / 60 / 60);

        if ($diff < 7) return;

        $review_url = 'https://wordpress.org/support/plugin/wp-user-avatar/reviews/?filter=5#new-post';

        $dismiss_url = esc_url(wp_nonce_url(add_query_arg('ppress_admin_action', 'dismiss_leave_review_forever'), 'ppress_admin_action'));

        $notice = sprintf(
                __('Hey, I noticed you have been using ProfilePress for at least 7 days now - that\'s awesome! Could you please do us a BIG favor and give it a %1$s5-star rating on WordPress?%2$s This will help us spread the word and boost our motivation - thanks!', 'wp-user-avatar'),
                '<a href="' . $review_url . '" target="_blank">',
                '</a>'
        );
        $label  = __('Sure! I\'d love to give a review', 'wp-user-avatar');

        $dismiss_label = __('Dismiss Forever', 'wp-user-avatar');

        $notice .= "<div style=\"margin:10px 0 0;\"><a href=\"$review_url\" target='_blank' class=\"button-primary\">$label</a></div>";
        $notice .= "<div style=\"margin:10px 0 0;\"><a href=\"$dismiss_url\">$dismiss_label</a></div>";

        echo '<div data-dismissible="ppress-review-plugin-notice-forever" class="update-nag notice notice-warning is-dismissible">';
        echo "<p>$notice</p>";
        echo '</div>';
    }

    public function seo_friendly_permalink_not_set()
    {
        if ( ! PAnD::is_admin_notice_active('ppress_seo_friendly_permalink_not_set-2')) return;

        if (is_admin() && current_user_can('administrator') && ! get_option('permalink_structure')) {

            $change_permalink_button = sprintf(
                    '<a class="button" href="%s">%s</a>',
                    admin_url('options-permalink.php'),
                    __('Change Permalink Structure', 'wp-user-avatar')
            );

            $notice = sprintf(
                    __("Your site permalink structure is currently set to <code>Plain</code>. This setting is not compatible with ProfilePress. Change your permalink structure to any other setting to avoid issues. We recommend <code>Post name</code>.</p><p>%s", 'wp-user-avatar'),
                    $change_permalink_button
            );

            echo '<div data-dismissible="ppress_seo_friendly_permalink_not_set-2" class="update-nag notice notice-warning is-dismissible">';
            echo "<p>$notice</p>";
            echo '</div>';
        }
    }

    public function addons_promo_notices()
    {
        $notices = [
                'learndash' => [
                        'message'   => esc_html__('Did you know that you can sell access to LearnDash courses and groups and enroll users after registration?', 'wp-user-avatar'),
                        'url'       => 'https://profilepress.com/article/setting-up-learndash-addon/',
                        'condition' => class_exists('\SFWD_LMS')
                ],
                'sensei'    => [
                        'message'   => esc_html__('Did you know that you can sell access to Sensei LMS courses and groups and enroll users after registration?', 'wp-user-avatar'),
                        'url'       => 'https://profilepress.com/article/setting-up-sensei-lms-addon/',
                        'condition' => function_exists('Sensei')
                ]
        ];

        foreach ($notices as $notice_id => $notice) {

            if (true === $notice['condition']) {

                $notice_pand_key = sprintf('ppress_addons_promo_%s_notice-forever', $notice_id);

                $url = $notice['url'] . '?utm_source=wp_dashboard&utm_medium=addons-promo&utm_campaign=admin-notice';

                if (PAnD::is_admin_notice_active($notice_pand_key)) {

                    echo '<div data-dismissible="' . $notice_pand_key . '" class="notice notice-info is-dismissible">';
                    printf(
                            '<p>%s <a target="_blank" href="%s">%s</a></p>',
                            $notice['message'], $url, esc_html__('Learn more', 'wp-user-avatar'));
                    echo '</div>';
                }
            }
        }
    }

    public function create_plugin_pages()
    {
        if ( ! PAnD::is_admin_notice_active('ppress-create-plugin-pages-notice-forever')) {
            return;
        }

        $create_page_url = esc_url(add_query_arg([
                'ppress_create_pages' => 'true',
                'ppress_nonce'        => wp_create_nonce('ppress_create_pages')
        ]));

        $class   = 'notice notice-info is-dismissible';
        $message = __('ProfilePress needs to create several pages (Checkout, Order Confirmation, User Profile, My Account, Registration, Login, Member Directory) to function correctly.', 'wp-user-avatar');
        $buttons = sprintf(
                '<a href="%s" class="button button-primary">%s</a> <a href="#" class="button-secondary dismiss-this">%s</a>',
                $create_page_url, esc_html__('Create Pages', 'wp-user-avatar'), esc_html__('No Thanks', 'wp-user-avatar')
        );

        printf('<div data-dismissible="ppress-create-plugin-pages-notice-forever" class="%1$s"><p>%2$s</p><p>%3$s</p></div>', esc_attr($class), esc_html($message), $buttons);
    }

    public function connect_enabled_stripe_method()
    {
        if ( ! PAnD::is_admin_notice_active('ppress-connect-enabled-stripe-method-7')) {
            return;
        }

        if (
                ppress_get_payment_method_setting('stripe_enabled') != 'true' ||
                ! empty(Helpers::get_secret_key())
        ) {
            return;
        }

        $class = 'notice notice-info is-dismissible';

        $message = $this->stripe_connect_notice_html(
                esc_html__('You enabled Stripe payment method in ProfilePress but did not connect your Stripe account. Connect now to start accepting payments instantly.', 'wp-user-avatar')
        );

        printf('<div data-dismissible="ppress-connect-enabled-stripe-method-7" class="%1$s">%2$s</div>', esc_attr($class), $message);
    }

    /**
     * Notice when user registration is disabled.
     */
    function registration_disabled_notice()
    {
        if ( ! current_user_can('manage_options')) return;

        if (get_option('users_can_register') || apply_filters('ppress_remove_registration_disabled_notice', false)) {
            return;
        }

        if ( ! class_exists('\ProfilePressVendor\PAnD')) return;

        if ( ! PAnD::is_admin_notice_active('pp-registration-disabled-notice-forever')) {
            return;
        }

        ?>
        <div data-dismissible="pp-registration-disabled-notice-forever" id="message" class="updated notice is-dismissible">
            <p>
                <?php esc_html_e('User registration is currently disabled, so visitors cannot sign up or buy a membership plan.', 'wp-user-avatar'); ?>
                <a class="button button-primary" href="<?php echo esc_url(self::enable_registration_url()); ?>"><?php esc_html_e('Enable Registration', 'wp-user-avatar'); ?></a>
            </p>
        </div>
        <?php
    }

    public function removable_query_args($args = [])
    {
        $args[] = 'settings-updated';
        $args[] = 'rule-updated';
        $args[] = 'settings-added';
        $args[] = 'field-edited';
        $args[] = 'field-added';
        $args[] = 'updated-contact-info';
        $args[] = 'form-added';
        $args[] = 'form-edited';
        $args[] = 'user-profile-added';
        $args[] = 'user-profile-edited';
        $args[] = 'melange-edited';
        $args[] = 'melange-added';
        $args[] = 'license';

        return $args;
    }

    private function stripe_connect_notice_html($message)
    {
        ob_start();
        ?>

        <p>
            <?php echo $message; ?>
        </p>

        <p>
            <?php echo Helpers::get_connect_button(AbstractPaymentMethod::get_payment_method_admin_page_url('stripe')); ?>

            <a href="https://profilepress.com/article/setting-up-stripe/" target="_blank" rel="noopener noreferrer" class="button button-secondary" style="margin-left: 5px;">
                <?php esc_html_e('Learn More', 'wp-user-avatar'); ?>
            </a>
        </p>

        <?php

        return ob_get_clean();
    }

    public static function get_instance()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new self();
        }

        return $instance;
    }
}
