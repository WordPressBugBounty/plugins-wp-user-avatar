<?php

namespace ProfilePress\Core\Membership\Services;

use ProfilePress\Core\Classes\PROFILEPRESS_sql;
use ProfilePress\Core\Membership\Emails\SubscriptionCancelledNotification;
use ProfilePress\Core\Membership\Emails\SubscriptionExpiredNotification;
use ProfilePress\Core\Membership\Models\Order\OrderEntity;
use ProfilePress\Core\Membership\Models\Order\OrderType;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionBillingFrequency;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionEntity;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionFactory;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionStatus;
use ProfilePress\Core\Membership\Repositories\SubscriptionRepository;
use ProfilePress\Core\ShortcodeParser\MyAccount\MyAccountTag;
use ProfilePressVendor\Carbon\CarbonImmutable;

class SubscriptionService
{
    /**
     * Plan change claims this request holds, keyed by subscription ID, so it doesn't wait on its own claim.
     *
     * @var string[]
     */
    protected $held_plan_change_locks = [];

    /**
     * Duplicate plan change subscriptions to cancel at the end of the request, keyed by subscription ID.
     *
     * @var bool[]
     */
    protected $pending_conflict_cancellations = [];

    public function __construct()
    {
        add_action('ppress_order_completed', [$this, 'process_plan_change_completion']);
        add_action('ppress_subscription_activated', [$this, 'process_plan_change_completion']);
        add_action('ppress_subscription_enabled_trial', [$this, 'process_plan_change_completion']);
    }

    public function get_plan_expiration_datetime($plan_id)
    {
        $expiration_datetime = '';

        $plan = ppress_get_plan($plan_id);

        if ($plan->is_recurring()) {

            $carbon = CarbonImmutable::now(wp_timezone());

            if ($plan->has_free_trial()) {

                $duration = explode('_', $plan->get_free_trial());

                // no overflow, so a 1 month trial starting Jan 31 ends Feb 28, not Mar 3. Must match
                // Stripe\PaymentHelpers::free_trial_days_count().
                $period = $duration[1] == 'month' ?
                    $carbon->addMonthsNoOverflow((int)$duration[0]) :
                    $carbon->add($duration[0], $duration[1]);

            } else {

                $period = $plan->billing_frequency;

                switch ($period) {
                    case SubscriptionBillingFrequency::DAILY :
                        $period = $carbon->addDay();
                        break;
                    case SubscriptionBillingFrequency::WEEKLY :
                        $period = $carbon->addWeek();
                        break;
                    // no overflow so a subscription starting Jan 31 first expires Feb 28 like gateways bill, not Mar 3.
                    case SubscriptionBillingFrequency::QUARTERLY :
                        $period = $carbon->addMonthsNoOverflow(3);
                        break;
                    case SubscriptionBillingFrequency::EVERY_6_MONTHS :
                        $period = $carbon->addMonthsNoOverflow(6);
                        break;
                    case SubscriptionBillingFrequency::YEARLY :
                        $period = $carbon->addYearNoOverflow();
                        break;
                    default:
                        $period = $carbon->addMonthNoOverflow();
                        break;
                }
            }

            // calculated in site time so months and days follow the local calendar, stored in UTC like the gateways do.
            $expiration_datetime = $period->utc()->toDateTimeString();
        }

        return apply_filters('ppress_plan_expiration_datetime', $expiration_datetime, $plan_id, $plan);
    }

    /**
     * Keep the previous membership expiration on downgrades.
     *
     * A downgrade is billed as a new order, but the customer already paid through
     * the current period, so the replacement subscription must not start a fresh term.
     *
     * @param SubscriptionEntity $fromSub
     * @param string $fallback_expiration
     *
     * @return string
     */
    public function get_downgrade_expiration_datetime($fromSub, $fallback_expiration = '')
    {
        if ( ! $fromSub instanceof SubscriptionEntity || ! $fromSub->exists() || $fromSub->is_lifetime()) {
            return $fallback_expiration;
        }

        $previous_expiration = $fromSub->expiration_date;

        if (empty($previous_expiration) || ppress_strtotime_utc($previous_expiration) <= time()) {
            return $fallback_expiration;
        }

        return apply_filters('ppress_downgrade_expiration_datetime', $previous_expiration, $fromSub, $fallback_expiration);
    }

    /**
     * Whether the first gateway charge should wait until the previous membership expiration.
     *
     * Only $0 auto-renew downgrades are delayed. A paid-in-full downgrade still needs its first invoice.
     *
     * @param OrderEntity $order
     * @param SubscriptionEntity $subscription
     *
     * @return bool
     */
    public function should_delay_downgrade_billing($order, $subscription)
    {
        if ( ! $order instanceof OrderEntity || $order->order_type !== OrderType::DOWNGRADE) {
            return false;
        }

        if (Calculator::init($order->total)->isGreaterThanZero()) {
            return false;
        }

        if ( ! $subscription instanceof SubscriptionEntity || $subscription->is_lifetime()) {
            return false;
        }

        $expiration_ts = ppress_strtotime_utc($subscription->expiration_date);

        return $expiration_ts > time();
    }

    /**
     * Whole days until a delayed downgrade should first bill.
     *
     * @param SubscriptionEntity $subscription
     *
     * @return int
     */
    public function get_downgrade_delay_days($subscription)
    {
        if ( ! $subscription instanceof SubscriptionEntity) {
            return 0;
        }

        $expiration_ts = ppress_strtotime_utc($subscription->expiration_date);

        if ($expiration_ts <= time()) {
            return 0;
        }

        return max(1, (int)ceil(($expiration_ts - time()) / DAY_IN_SECONDS));
    }

    /**
     * @param $sub_id
     *
     * @return false|int
     */
    public function delete_subscription($sub_id)
    {
        $sub = SubscriptionFactory::fromId($sub_id);

        if ($sub->exists()) {
            $sub->cancel(true);
        }

        $sub->remove_plan_role_from_customer();

        $result = SubscriptionRepository::init()->delete($sub_id);

        if ($result) {
            PROFILEPRESS_sql::delete_meta_data_by_flag($sub->get_meta_flag_id());
        }

        do_action('ppress_subscription_deleted', $sub_id, $sub);

        return $result;
    }

    /**
     * Complete the plan change by cancelling and expiring the old subscription.
     *
     * Only runs once successful payment or activation of the replacement subscription occurs,
     * ensuring the customer does not lose access if checkout is abandoned or payment fails.
     *
     * @param OrderEntity|SubscriptionEntity $order_or_sub
     *
     * @return void
     */
    public function process_plan_change_completion($order_or_sub)
    {
        if ($order_or_sub instanceof OrderEntity) {
            $subscription = $order_or_sub->get_subscription();
        } elseif ($order_or_sub instanceof SubscriptionEntity) {
            $subscription = $order_or_sub;
        } else {
            return;
        }

        if ( ! $subscription instanceof SubscriptionEntity || ! $subscription->exists()) {
            return;
        }

        $old_sub_id = absint($subscription->get_meta('_upgraded_from_sub_id'));

        if ($old_sub_id <= 0) {
            return;
        }

        if ($subscription->get_meta('_plan_change_processed') === 'true') {
            return;
        }

        // a request that is completing another switch from the same source (e.g. two gateway webhooks at once)
        // must finish first, or both would see the source as not yet switched.
        $lock = $this->wait_for_plan_change_lock($old_sub_id);

        try {

            if ($subscription->get_meta('_plan_change_processed') === 'true') {
                return;
            }

            $old_sub = SubscriptionFactory::fromId($old_sub_id);

            if ( ! $old_sub->exists()) {
                return;
            }

            $switched_to_sub_id = absint($old_sub->get_meta('_upgraded_to_sub_id'));

            if ($switched_to_sub_id > 0 && $switched_to_sub_id !== (int)$subscription->get_id()) {

                $switched_to_sub = SubscriptionFactory::fromId($switched_to_sub_id);

                if ($switched_to_sub->exists() && ! $switched_to_sub->is_pending()) {
                    $this->handle_plan_change_conflict($subscription, $old_sub, $switched_to_sub);

                    return;
                }
            }

            $subscription->update_meta('_plan_change_processed', 'true');

            // Do not send subscription cancelled or expired emails on plan changes
            remove_action('ppress_subscription_cancelled', [SubscriptionCancelledNotification::init(), 'dispatch_email'], 10);
            remove_action('ppress_subscription_expired', [SubscriptionExpiredNotification::init(), 'dispatch_email']);

            $old_sub->cancel(true);
            $old_sub->expire();

            add_action('ppress_subscription_cancelled', [SubscriptionCancelledNotification::init(), 'dispatch_email'], 10, 2);
            add_action('ppress_subscription_expired', [SubscriptionExpiredNotification::init(), 'dispatch_email']);

            // Ensure customer has the new plan role even if old plan had the same role
            $subscription->add_plan_role_to_customer();

            $old_sub->update_meta('_upgraded_to_sub_id', $subscription->get_id());

        } finally {
            if (false !== $lock) {
                $this->release_plan_change_lock($old_sub_id, $lock);
            }
        }
    }

    /**
     * A plan change was paid for after its source subscription had already been switched to another plan.
     *
     * Each plan change checkout charges only the difference from the source, so a customer could start two (one
     * after the other, with both payment pages left open), pay both, and end up with two subscriptions for the price
     * of one. The checkout can't refuse the second one up front without breaking retries after an abandoned payment,
     * so it's caught here: the duplicate subscription is not left active, and the order and subscription are noted
     * for the admin to review and refund.
     *
     * Runs on every completion hook for the subscription, since gateways complete the order and activate the
     * subscription in either order. The cancellation waits until the end of the request: these hooks get the
     * caller's own subscription object, which it keeps using (and saving) afterwards, e.g.
     * activate_subscription() then calls maybe_complete_subscription(). Changing the status mid-way wouldn't stick.
     *
     * @param SubscriptionEntity $subscription the duplicate.
     * @param SubscriptionEntity $old_sub the source.
     * @param SubscriptionEntity $switched_to_sub what the source was already switched to.
     *
     * @return void
     */
    protected function handle_plan_change_conflict($subscription, $old_sub, $switched_to_sub)
    {
        $subscription = SubscriptionFactory::fromId($subscription->get_id());

        if (empty($subscription->get_meta('_plan_change_conflict'))) {

            $subscription->update_meta('_plan_change_conflict', $switched_to_sub->get_id());

            $note = sprintf(
                /* translators: 1: source subscription ID, 2: subscription it was switched to */
                esc_html__('Plan change not applied: subscription #%1$d had already been changed to subscription #%2$d. This subscription was cancelled. Review the payment and refund it if needed.', 'wp-user-avatar'),
                $old_sub->get_id(),
                $switched_to_sub->get_id()
            );

            $subscription->add_note($note);

            $parent_order_id = absint($subscription->get_parent_order_id());

            if ($parent_order_id > 0) {
                OrderService::init()->add_order_note($parent_order_id, $note);
            }

            ppress_log_error(sprintf(
                'Plan change conflict: subscription #%d was switched from #%d, which had already been switched to #%d.',
                $subscription->get_id(),
                $old_sub->get_id(),
                $switched_to_sub->get_id()
            ));

            /**
             * Fires when a paid plan change completes after its source subscription was already switched.
             *
             * @param SubscriptionEntity $subscription the duplicate subscription, which gets cancelled.
             * @param SubscriptionEntity $old_sub the source subscription.
             * @param SubscriptionEntity $switched_to_sub the subscription the source was already switched to.
             */
            do_action('ppress_plan_change_conflict', $subscription, $old_sub, $switched_to_sub);
        }

        $subscription_id    = (int)$subscription->get_id();
        $switched_to_sub_id = (int)$switched_to_sub->get_id();

        if (isset($this->pending_conflict_cancellations[$subscription_id])) return;

        $this->pending_conflict_cancellations[$subscription_id] = true;

        add_action('shutdown', function () use ($subscription_id, $switched_to_sub_id) {
            $this->cancel_conflicting_plan_change($subscription_id, $switched_to_sub_id);
        });
    }

    /**
     * Cancel the duplicate subscription found by handle_plan_change_conflict(), with its current state re-read.
     *
     * @param int $subscription_id
     * @param int $switched_to_sub_id
     *
     * @return void
     */
    public function cancel_conflicting_plan_change($subscription_id, $switched_to_sub_id)
    {
        unset($this->pending_conflict_cancellations[$subscription_id]);

        $subscription = SubscriptionFactory::fromId($subscription_id);

        if ( ! $subscription->exists()) return;

        // the order completed but the subscription isn't activated yet. Its activation hook runs this again.
        if ($subscription->is_pending()) return;

        // already done on an earlier request.
        if ($subscription->get_status() === SubscriptionStatus::EXPIRED || ($subscription->is_lifetime() && $subscription->is_cancelled())) {
            return;
        }

        // the customer gets the cancellation email, not a second one for the expiry.
        remove_action('ppress_subscription_expired', [SubscriptionExpiredNotification::init(), 'dispatch_email']);

        $subscription->cancel(true);
        // cancel() keeps access until the end of the billing period, and expire() is a no-op for lifetime
        // subscriptions, whose role cancel() already removed.
        $subscription->expire();

        add_action('ppress_subscription_expired', [SubscriptionExpiredNotification::init(), 'dispatch_email']);

        // both plans can share a user role, which removing this subscription's role took away.
        $switched_to_sub = SubscriptionFactory::fromId($switched_to_sub_id);

        if ($switched_to_sub->exists() && $switched_to_sub->is_active()) {
            $switched_to_sub->add_plan_role_to_customer();
        }
    }

    /**
     * Claim a subscription for a plan change, so concurrent checkouts can't each switch away from it.
     *
     * Checkout checks can_switch_to_plan() and only cancels the source subscription (and writes
     * _upgraded_to_sub_id) once the new order completes. Without a claim, concurrent requests all pass the check
     * and each create an active subscription from the one source.
     *
     * The claim is a row in the options table, whose option_name is unique, so the INSERT IGNORE only succeeds for
     * one request. A claim left behind by a request that died is taken over once it expires.
     *
     * @param int $subscription_id
     *
     * @return string|bool the claim token to pass to release_plan_change_lock(), true if this request already holds
     *                     it, or false if another request holds it.
     */
    public function acquire_plan_change_lock($subscription_id)
    {
        global $wpdb;

        $subscription_id = absint($subscription_id);

        // already held by this request, e.g. checkout completing a free plan change. The outer holder releases it.
        if (isset($this->held_plan_change_locks[$subscription_id])) return true;

        $option_name = '_ppress_plan_change_lock_' . absint($subscription_id);
        $now         = time();
        $value       = sprintf('%d|%s', $now + (int)apply_filters('ppress_plan_change_lock_ttl', 120), wp_generate_password(20, false));

        $inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
                $option_name,
                $value
            )
        );

        if ( ! $inserted) {
            // take over an expired claim. The UPDATE only matches the exact claim read here, so it's a
            // compare-and-swap: of the requests that saw it expired, only the first to write wins.
            $current = $wpdb->get_var(
                $wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name = %s", $option_name)
            );

            if (is_string($current) && (int)strtok($current, '|') < $now) {
                $inserted = $wpdb->query(
                    $wpdb->prepare(
                        "UPDATE $wpdb->options SET option_value = %s WHERE option_name = %s AND option_value = %s",
                        $value,
                        $option_name,
                        $current
                    )
                );
            }
        }

        if ( ! $inserted) return false;

        $this->held_plan_change_locks[$subscription_id] = $value;

        // release it even if the request ends early, e.g. a gateway sending its own response and exiting.
        register_shutdown_function([$this, 'release_plan_change_lock'], $subscription_id, $value);

        return $value;
    }

    /**
     * @param int $subscription_id
     * @param string $token returned by acquire_plan_change_lock(). Only the claim holder can release it.
     *
     * @return void
     */
    public function release_plan_change_lock($subscription_id, $token)
    {
        global $wpdb;

        // true means the claim was already held by an outer caller in this request, which releases it.
        if ( ! is_string($token) || '' === $token) return;

        $subscription_id = absint($subscription_id);

        if (isset($this->held_plan_change_locks[$subscription_id]) && $this->held_plan_change_locks[$subscription_id] === $token) {
            unset($this->held_plan_change_locks[$subscription_id]);
        }

        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM $wpdb->options WHERE option_name = %s AND option_value = %s",
                '_ppress_plan_change_lock_' . absint($subscription_id),
                $token
            )
        );
    }

    /**
     * Wait briefly for the plan change claim. Used where the work can't be refused, like gateway webhooks.
     *
     * @param int $subscription_id
     *
     * @return string|bool the claim, or false if it couldn't be had in time (the caller carries on without it).
     */
    protected function wait_for_plan_change_lock($subscription_id)
    {
        $deadline = microtime(true) + (int)apply_filters('ppress_plan_change_lock_wait', 10);

        do {
            $lock = $this->acquire_plan_change_lock($subscription_id);

            if (false !== $lock) return $lock;

            usleep(250000);

        } while (microtime(true) < $deadline);

        ppress_log_error(sprintf('Timed out waiting for the plan change lock on subscription #%d.', $subscription_id));

        return false;
    }

    public function frontend_view_sub_url($subscription_id)
    {
        return add_query_arg(['sub_id' => $subscription_id], MyAccountTag::get_endpoint_url('list-subscriptions'));
    }

    public function admin_view_sub_url($subscription_id)
    {
        return add_query_arg(
            ['ppress_subscription_action' => 'edit', 'id' => $subscription_id],
            PPRESS_MEMBERSHIP_SUBSCRIPTIONS_SETTINGS_PAGE
        );
    }

    /**
     * @return self
     */
    public static function init()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new self();
        }

        return $instance;
    }
}
