<?php

namespace ProfilePress\Core\Admin\SettingsPages\Membership\SubscriptionsPage;

use ProfilePress\Core\Admin\SettingsPages\AbstractSettingsPage;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionEntity;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionFactory;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionStatus;
use ProfilePress\Core\Membership\PaymentMethods\PaymentMethods;
use ProfilePress\Custom_Settings_Page_Api;
use ProfilePressVendor\Carbon\CarbonImmutable;

class SettingsPage extends AbstractSettingsPage
{
    public $error_bucket;

    /** @var SubscriptionWPListTable */
    private $subscriptionListTable;

    function __construct()
    {
        add_action('ppress_register_menu_page', [$this, 'register_cpf_settings_page']);
        add_action('ppress_admin_settings_page_subscriptions', [$this, 'settings_page_function']);

        if (ppressGET_var('page') == PPRESS_MEMBERSHIP_SUBSCRIPTIONS_SETTINGS_SLUG) {
            add_filter('set-screen-option', [__CLASS__, 'set_screen'], 10, 3);
            add_filter('set_screen_option_rules_per_page', [__CLASS__, 'set_screen'], 10, 3);

            add_action('admin_init', function () {
                $this->save_subscription();
            });
        }
    }

    public function default_header_menu()
    {
        return 'subscriptions';
    }

    public function register_cpf_settings_page()
    {
        $hook = add_submenu_page(
            PPRESS_DASHBOARD_SETTINGS_SLUG,
            $this->admin_page_title() . ' - ProfilePress',
            esc_html__('Subscriptions', 'wp-user-avatar'),
            'manage_options',
            PPRESS_MEMBERSHIP_SUBSCRIPTIONS_SETTINGS_SLUG,
            array($this, 'admin_page_callback'));

        add_action("load-$hook", array($this, 'add_options'));

        do_action('ppress_membership_subscriptions_settings_page_register', $hook);
    }

    /**
     * @return void|string
     * @throws \Exception
     */
    public function save_subscription()
    {
        if ( ! isset($_POST['ppress_save_subscription'])) return;

        ppress_verify_nonce();

        if ( ! current_user_can('manage_options')) return;

        $subscription            = SubscriptionFactory::fromId(absint(ppressGET_var('id')));
        $subscription_old_status = $subscription->status;

        $subscription->created_date = ppress_local_datetime_to_utc(sanitize_text_field($_POST['sub_created_date']));
        if ( ! $subscription->is_lifetime()) {
            $subscription->expiration_date = self::expiration_date_from_input(sanitize_text_field($_POST['sub_expiration_date']), $subscription->expiration_date);
        }
        $subscription->profile_id  = sanitize_text_field($_POST['sub_profile_id']);
        $subscription->customer_id = absint($_POST['sub_customer_user']);

        if (in_array($_POST['sub_status'], array_keys(SubscriptionStatus::get_all()))) {
            $subscription->status = sanitize_text_field($_POST['sub_status']);
        }

        if ( ! empty($_POST['sub_initial_amount'])) {
            $subscription->initial_amount = ppress_sanitize_amount($_POST['sub_initial_amount']);
        }

        if ( ! empty($_POST['sub_initial_tax'])) {
            $subscription->initial_tax = ppress_sanitize_amount($_POST['sub_initial_tax']);
        }

        if ( ! empty($_POST['sub_initial_tax_rate'])) {
            $subscription->initial_tax_rate = sanitize_text_field($_POST['sub_initial_tax_rate']);
        }

        if ( ! empty($_POST['sub_recurring_amount'])) {
            $subscription->recurring_amount = ppress_sanitize_amount($_POST['sub_recurring_amount']);
        }

        if ( ! empty($_POST['sub_recurring_tax'])) {
            $subscription->recurring_tax = ppress_sanitize_amount($_POST['sub_recurring_tax']);
        }

        if ( ! empty($_POST['sub_recurring_tax_rate'])) {
            $subscription->recurring_tax_rate = ppress_sanitize_amount($_POST['sub_recurring_tax_rate']);
        }

        $subscription_id = $subscription->save();

        $cloned_subscription = clone $subscription;
        // doing this so transition from old to new status via update_status() becomes accurate.
        $cloned_subscription->status = $subscription_old_status;

        // lets addons handle status transitions they own (e.g. pausing at the payment gateway). Return true if handled.
        $transition_handled = apply_filters('ppress_admin_subscription_status_transition', false, $subscription->status, $subscription_old_status, $cloned_subscription, $subscription);

        $result = $transition_handled ? true : self::apply_status_change($subscription->status, $subscription_old_status, $cloned_subscription);

        $notice = is_wp_error($result) ? ['ppress_sub_error' => $result->get_error_code()] : ['saved' => 'true'];

        wp_safe_redirect(add_query_arg(array_merge(['ppress_subscription_action' => 'edit', 'id' => $subscription_id], $notice), PPRESS_MEMBERSHIP_SUBSCRIPTIONS_SETTINGS_PAGE));
        exit;
    }

    /**
     * A date-only expiration means the end of that day in the site timezone, not the time of day it was saved.
     * Returned in UTC, how expiration dates are stored.
     *
     * @param string $date Y-m-d
     * @param string|null $fallback the value to keep when $date can't be parsed.
     *
     * @return string|null
     */
    public static function expiration_date_from_input($date, $fallback = null)
    {
        try {
            $expiration = CarbonImmutable::createFromFormat('!Y-m-d', $date, wp_timezone());
        } catch (\Exception $e) {
            return $fallback;
        }

        if ( ! $expiration) return $fallback;

        // expiration dates are stored in UTC.
        return $expiration->endOfDay()->utc()->toDateTimeString();
    }

    /**
     * Runs what goes with a status an admin picked on the subscription screen: role changes, emails and hooks.
     *
     * @param string $new_status
     * @param string $old_status
     * @param SubscriptionEntity $subscription the subscription with its old status, so update_status() records the
     *                                         change from it.
     *
     * @return true|\WP_Error an error when the change couldn't be made; the subscription then keeps its old status.
     */
    public static function apply_status_change($new_status, $old_status, $subscription)
    {
        switch ($new_status) {
            case SubscriptionStatus::ACTIVE :
                $subscription->activate_subscription();
                break;
            case SubscriptionStatus::TRIALLING :
                $subscription->enable_subscription_trial();
                break;
            case SubscriptionStatus::EXPIRED :
                // re-saving an expired subscription mustn't expire it again (emails, hooks).
                if (SubscriptionStatus::EXPIRED === $old_status) break;

                // stop billing at the payment gateway first: otherwise its next renewal webhook renews the subscription
                // and gives access back. If the gateway refuses, nothing changes and the admin is told, rather than
                // the subscription looking ended while the member is still billed.
                if ($subscription->can_cancel()) {

                    $payment_method = PaymentMethods::get_instance()->get_by_id($subscription->get_payment_method());

                    if ( ! $payment_method || ! $payment_method->cancel($subscription)) {

                        // the screen already saved the new status: put the old one back.
                        $subscription->status = $old_status;
                        $subscription->save();

                        $subscription->add_note(esc_html__('Not expired: the subscription could not be cancelled at the payment gateway.', 'wp-user-avatar'));

                        return new \WP_Error('gateway_cancel_failed', esc_html__('The subscription could not be cancelled at the payment gateway, so it was not expired. Cancel it at the payment gateway, then try again.', 'wp-user-avatar'));
                    }

                    $subscription->add_note(esc_html__('Subscription cancelled at the payment gateway.', 'wp-user-avatar'));
                }

                // an admin expiring a subscription ends it now, even before its expiration date. Otherwise it only
                // looked expired: the member kept the plan's role, and the daily check skips expired subscriptions.
                if ( ! $subscription->is_lifetime() && ppress_strtotime_utc($subscription->expiration_date) > time()) {
                    $subscription->expiration_date = current_time('mysql', true);
                }

                // a lifetime subscription too: the admin chose to end it.
                $subscription->expire(false, false, true);
                break;
            case SubscriptionStatus::CANCELLED :
                $subscription->cancel(true);
                break;
            case SubscriptionStatus::COMPLETED :
                $subscription->complete();
                break;
        }

        return true;
    }

    public function admin_page_title()
    {
        $title = esc_html__('Subscriptions', 'wp-user-avatar');

        if (ppressGET_var('ppress_subscription_action') == 'edit') {
            $title = esc_html__('Edit Subscription', 'wp-user-avatar');
        }

        return $title;
    }

    public static function set_screen($status, $option, $value)
    {
        return $value;
    }

    public function add_options()
    {
        $args = [
            'label'   => esc_html__('Subscriptions', 'wp-user-avatar'),
            'default' => 10,
            'option'  => 'subscriptions_per_page'
        ];

        add_screen_option('per_page', $args);

        $this->subscriptionListTable = new SubscriptionWPListTable();
    }

    public function admin_notices()
    {
        if ('gateway_cancel_failed' === ppressGET_var('ppress_sub_error')) {
            printf('<div id="message" class="error notice is-dismissible"><p>%s</p></div>', esc_html__('The subscription could not be cancelled at the payment gateway, so it was not expired. Cancel it at the payment gateway, then try again.', 'wp-user-avatar'));

            return;
        }

        if ( ! isset($_GET['saved']) && ! isset($this->error_bucket)) return;

        $status  = 'updated';
        $message = '';

        if ( ! empty($this->error_bucket)) {
            $message = $this->error_bucket;
            $status  = 'error';
        }

        if (isset($_GET['saved'])) {
            $message = esc_html__('Changes saved.', 'wp-user-avatar');
        }

        printf('<div id="message" class="%s notice is-dismissible"><p>%s</strong></p></div>', $status, $message);
    }

    public function settings_page_function()
    {
        add_filter('wp_cspa_main_content_area', [$this, 'admin_settings_page_callback'], 10, 2);
        add_action('wp_cspa_before_closing_header', [$this, 'add_new_button']);
        add_action('wp_cspa_form_tag', function ($option_name) {
            if ($option_name == 'ppress_subscriptions') {
                printf(' action="%s"', ppress_get_current_url_query_string());
            }
        });

        add_action('wp_cspa_after_settings_tab', function ($option_name) {
            if ($option_name == 'ppress_subscriptions' && ppressGET_var('ppress_subscription_action') == 'edit') {

                echo '<div class="notice notice-info">';
                echo '<p>';
                echo sprintf(__('%1$sNote%2$s - Be careful modifying details here. For example, changing the gateway subscription ID can result in renewals not being processed. While changing the expiration date will not affect when renewal payments are processed because your payment processor determines when.', 'wp-user-avatar'), '<strong>', '</strong>');
                echo '</p>';
                echo '</div>';
            }
        });

        $instance = Custom_Settings_Page_Api::instance();
        if ( ! isset($_GET['ppress_subscription_action'])) {
            $instance->form_method('get');
            $instance->remove_nonce_field();
        }
        $instance->add_view_classes('ppview');
        $instance->option_name('ppress_subscriptions');
        $instance->page_header($this->admin_page_title());
        $instance->build(true);
    }

    public function add_new_button()
    {
        if (ppressGET_var('ppress_subscription_action') == 'edit') {
            $url = esc_url_raw(PPRESS_MEMBERSHIP_SUBSCRIPTIONS_SETTINGS_PAGE);
            echo "<a class=\"add-new-h2\" href=\"$url\">" . esc_html__('Back to Subscriptions', 'wp-user-avatar') . '</a>';
        }
    }

    public function admin_settings_page_callback()
    {
        if (in_array(ppressGET_var('ppress_subscription_action'), ['new', 'edit'])) {
            $this->admin_notices();
            require_once dirname(dirname(__FILE__)) . '/views/subscriptions/add-edit-subscription.php';

            return;
        }

        $this->subscriptionListTable->prepare_items();

        echo '<input type="hidden" name="page" value="' . PPRESS_MEMBERSHIP_SUBSCRIPTIONS_SETTINGS_SLUG . '" />';
        echo '<input type="hidden" name="view" value="subscriptions" />';
        if (isset($_GET['status'])) {
            echo '<input type="hidden" name="status" value="' . esc_attr($_GET['status']) . '" />';
        }
        $this->subscriptionListTable->views();
        $this->subscriptionListTable->filter_bar();
        $this->subscriptionListTable->display();

        do_action('ppress_subscription_wp_list_table_bottom');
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
