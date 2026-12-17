<?php

namespace ProfilePress\Core\Membership\Models\Subscription;

use ProfilePress\Core\Base;
use ProfilePress\Core\Membership\Models\AbstractModel;
use ProfilePress\Core\Membership\Models\Customer\CustomerFactory;
use ProfilePress\Core\Membership\Models\ModelInterface;
use ProfilePress\Core\Membership\Models\Order\OrderEntity as OrderEntity;
use ProfilePress\Core\Membership\Models\Order\OrderFactory;
use ProfilePress\Core\Membership\Models\Order\OrderStatus;
use ProfilePress\Core\Membership\Models\Plan\PlanEntity as PlanEntity;
use ProfilePress\Core\Membership\PaymentMethods\PaymentMethods;
use ProfilePress\Core\Membership\Repositories\OrderRepository;
use ProfilePress\Core\Membership\Repositories\SubscriptionRepository;
use ProfilePress\Core\Membership\Services\Calculator;
use ProfilePress\Core\Membership\Services\OrderService;
use ProfilePressVendor\Carbon\CarbonImmutable;

/**
 * @property int $id
 * @property int $parent_order_id
 * @property int $plan_id
 * @property int $customer_id
 * @property string $billing_frequency
 * @property string $initial_amount
 * @property string $recurring_amount
 * @property string $initial_tax
 * @property string $initial_tax_rate
 * @property string $recurring_tax
 * @property string $recurring_tax_rate
 * @property int $total_payments
 * @property string $trial_period
 * @property string $profile_id
 * @property string $status
 * @property array $notes
 * @property string $created_date
 * @property string $expiration_date
 */
class SubscriptionEntity extends AbstractModel implements ModelInterface
{
    const DB_META_KEY = 'sbmeta';

    /**
     * Subscription ID
     *
     * @var int
     */
    protected $id = 0;

    /**
     * Subscription Parent order ID
     *
     * @var int
     */
    protected $parent_order_id = 0;

    /**
     * The Plan ID that this subscription is for.
     *
     * @var int
     */
    protected $plan_id = 0;

    /**
     * Customer ID with this subscription.
     *
     * @var int
     */
    protected $customer_id = 0;

    /**
     * Billing frequency
     *
     * @var string
     */
    protected $billing_frequency = SubscriptionBillingFrequency::MONTHLY;

    /**
     * @var string
     */
    protected $initial_amount = '0';

    /**
     * @var string
     */
    protected $recurring_amount = '0';

    /**
     * @var string
     */
    protected $initial_tax = '0';

    /**
     * @var string
     */
    protected $initial_tax_rate = '0';

    /**
     * @var string
     */
    protected $recurring_tax = '0';

    /**
     * @var string
     */
    protected $recurring_tax_rate = '0';

    /**
     * @var int
     */
    protected $total_payments = 0;

    /**
     * @var string
     */
    protected $trial_period = SubscriptionTrialPeriod::DISABLED;

    /**
     * @var string
     */
    protected $profile_id = '';

    /**
     * @var string
     */
    protected $status = SubscriptionStatus::PENDING;

    /**
     * @var string
     */
    protected $notes = [];

    /**
     * @var string
     */
    protected $created_date = '';

    /**
     * @var string
     */
    protected $expiration_date = '';

    public function __construct($data = [])
    {
        if (is_array($data) && ! empty($data)) {

            foreach ($data as $key => $value) {

                if ($key == 'notes' && ! is_array($value)) {
                    $value      = empty($value) ? '{}' : $value;
                    $this->$key = json_decode($value, true);
                } else {
                    $this->$key = $value;
                }
            }
        }
    }

    /**
     * @return bool
     */
    public function exists()
    {
        return ! empty($this->id);
    }

    public function get_id()
    {
        return absint($this->id);
    }

    /**
     * Check if a subscription is active and not expired.
     *
     * @return bool
     */
    public function is_active()
    {
        $active_statuses = [
            SubscriptionStatus::ACTIVE,
            SubscriptionStatus::CANCELLED,
            // Cancelled is an active state because it just means it won't renew, but is also not yet expired.
            SubscriptionStatus::COMPLETED,
            SubscriptionStatus::TRIALLING,
        ];

        // one-time payments with lifetime expiration is considered not active if they are cancelled
        // unlike recurring sub which is only not active if expired.
        if ($this->is_lifetime() && $this->is_cancelled()) {
            return apply_filters('ppress_subscription_is_active', false, $this->id, $this);
        }

        $last_order = $this->get_last_order();

        if (apply_filters('ppress_subscription_disable_active_status_on_refund', true) &&
            $this->is_cancelled() &&
            $last_order instanceof OrderEntity &&
            $last_order->is_refunded()) {
            return apply_filters('ppress_subscription_is_active', false, $this->id, $this);
        }

        // Active if not expired and has active status
        $is_active = ! $this->is_expired() && in_array($this->status, $active_statuses, true);

        return apply_filters('ppress_subscription_is_active', $is_active, $this->id, $this);
    }

    public function is_expired()
    {
        $ret = false;

        if ($this->status == SubscriptionStatus::EXPIRED) {

            $ret = true;

        } elseif ( ! $this->is_lifetime() && in_array($this->status, [
                SubscriptionStatus::ACTIVE,
                SubscriptionStatus::CANCELLED,
                SubscriptionStatus::TRIALLING
            ])
        ) {

            $expiration_date = CarbonImmutable::parse($this->expiration_date, 'UTC');
            $now             = CarbonImmutable::now('UTC');

            if ($now->greaterThan($expiration_date) && $expiration_date->diffInDays($now) >= 2) {

                $ret = true;

                if (in_array($this->status, [SubscriptionStatus::ACTIVE, SubscriptionStatus::TRIALLING])) {
                    $this->expire();
                }
            }
        }

        return apply_filters('ppress_subscription_is_expired', $ret, $this->id, $this);
    }

    public function is_pending()
    {
        return $this->status == SubscriptionStatus::PENDING;
    }

    /**
     * Whether this subscription may be used as the source of a plan change.
     *
     * Pending, expired, unpaid and already-upgraded subscriptions cannot be used as credit.
     *
     * @return bool
     */
    public function can_change_plan()
    {
        if ( ! $this->exists() || $this->is_pending() || ! $this->is_active()) {
            return false;
        }

        if ($this->get_completed_order_count() < 1) return false;

        $upgradedToSub = $this->get_meta('_upgraded_to_sub_id');

        if (!empty($upgradedToSub)) {

            $upgradedToSubObj = SubscriptionFactory::fromId($upgradedToSub);

            if ($upgradedToSubObj->exists() && !$upgradedToSubObj->is_pending()) return false;
        }

        // plan changes normally move between the plans of a group. Add-ons that change a subscription within its own
        // plan (e.g. Team Memberships changing the seat count) allow plans without a group.
        if ( ! $this->get_plan()->get_group_id() && ! apply_filters('ppress_subscription_can_change_plan_without_group', false, $this)) {
            return false;
        }

        return apply_filters('ppress_subscription_can_change_plan', true, $this);
    }

    /**
     * Whether this subscription may be switched to the given target plan.
     *
     * @param int $target_plan_id
     *
     * @return bool
     */
    public function can_switch_to_plan($target_plan_id)
    {
        $target_plan_id = absint($target_plan_id);

        if ( ! $this->can_change_plan() || $target_plan_id < 1) {
            return false;
        }

        $target_plan = ppress_get_plan($target_plan_id);

        if ( ! $target_plan->is_active()) {
            return false;
        }

        // a new subscription to the same plan, e.g. Team Memberships changing the seat count.
        if ($this->get_plan_id() === $target_plan_id) {
            return (bool)apply_filters('ppress_subscription_can_switch_to_same_plan', false, $this);
        }

        $source_group_id = $this->get_plan()->get_group_id();
        $target_group_id = $target_plan->get_group_id();

        if ( ! $source_group_id || $source_group_id !== $target_group_id) {
            return false;
        }

        return apply_filters('ppress_subscription_can_switch_to_plan', true, $this, $target_plan_id);
    }

    public function is_cancelled()
    {
        return $this->status == SubscriptionStatus::CANCELLED;
    }

    public function is_completed()
    {
        return $this->status == SubscriptionStatus::COMPLETED;
    }

    public function is_recurring()
    {
        return $this->billing_frequency != SubscriptionBillingFrequency::ONE_TIME;
    }

    /**
     * Check if a subscription is lifetime, without any expiration
     *
     * @return bool
     */
    public function is_lifetime()
    {
        // expiration_date db column is 0000-00-00 00:00:00 if subscription is lifetime, meaning no renewal date
        // converting to timestamp result in negative integer hence the ppress_strtotime_utc() check for determining this.
        return ppress_strtotime_utc($this->expiration_date) <= 0 ||
               ($this->is_recurring() && Calculator::init($this->recurring_amount)->isNegativeOrZero());
    }

    public function has_trial()
    {
        return $this->is_recurring() && $this->trial_period != SubscriptionTrialPeriod::DISABLED;
    }

    /**
     * Whether the customer has paid nothing yet for the time this subscription currently covers, because that time is
     * a free trial.
     *
     * True while the subscription is trialling. Also true, until the trial's end, for a subscription that started with
     * a free trial and has no completed payment for a billing period: one cancelled during its trial (its status is
     * then cancelled, not trialling), or a trial started by the free checkout without a payment method (the
     * ppress_checkout_disable_payment_for_zero_initial_payment filter; its status is then active). The parent order is
     * left out: for a free trial it is the $0 signup, or only the signup fee. The first payment after the trial is a
     * renewal order. After the trial's end this is false, as nobody could have paid for a period before it.
     *
     * @return bool
     */
    public function is_unpaid_trial()
    {
        $result = $this->status == SubscriptionStatus::TRIALLING;

        if ( ! $result && $this->exists() && $this->has_trial() && $this->is_within_trial()) {

            global $wpdb;

            $table = Base::orders_db_table();

            $paid_orders = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM $table WHERE subscription_id = %d AND status = %s AND total > 0 AND id != %d",
                    $this->get_id(),
                    OrderStatus::COMPLETED,
                    $this->get_parent_order_id()
                )
            );

            $result = absint($paid_orders) === 0;
        }

        return (bool)apply_filters('ppress_subscription_is_unpaid_trial', $result, $this);
    }

    /**
     * Whether the free trial this subscription started with hasn't ended yet: its created date plus the trial period,
     * as SubscriptionService::get_plan_expiration_datetime() sets the trial's end at checkout.
     *
     * @return bool
     */
    protected function is_within_trial()
    {
        $duration = explode('_', (string)$this->trial_period);

        if (count($duration) !== 2 || absint($duration[0]) < 1 || empty($this->created_date)) return false;

        try {
            $created_date = CarbonImmutable::parse($this->created_date, 'UTC');

            $trial_end = $duration[1] == 'month' ?
                $created_date->addMonthsNoOverflow(absint($duration[0])) :
                $created_date->add(absint($duration[0]), $duration[1]);

        } catch (\Exception $e) {
            return false;
        }

        return CarbonImmutable::now('UTC')->lessThan($trial_end);
    }

    public function get_parent_order_id()
    {
        return absint($this->parent_order_id);
    }

    /**
     * @return PlanEntity
     */
    public function get_plan()
    {
        return ppress_get_plan($this->get_plan_id());
    }

    public function get_plan_id()
    {
        return absint($this->plan_id);
    }

    public function get_customer_id()
    {
        return absint($this->customer_id);
    }

    public function get_customer()
    {
        return CustomerFactory::fromId($this->get_customer_id());
    }

    /**
     * Total sub initial amount including tax.
     *
     * @return string
     */
    public function get_initial_amount()
    {
        return (string)$this->initial_amount;
    }

    /**
     * Total sub recurring amount including tax.
     *
     * @return string
     */
    public function get_recurring_amount()
    {
        return (string)$this->recurring_amount;
    }

    public function get_initial_tax()
    {
        return empty($this->initial_tax) ? '0' : (string)$this->initial_tax;
    }

    public function get_initial_tax_rate()
    {
        return empty($this->initial_tax_rate) ? '0' : (string)$this->initial_tax_rate;
    }

    public function get_recurring_tax()
    {
        return empty($this->recurring_tax) ? '0' : (string)$this->recurring_tax;
    }

    public function get_recurring_tax_rate()
    {
        return empty($this->recurring_tax_rate) ? '0' : (string)$this->recurring_tax_rate;
    }

    public function get_total_payments()
    {
        return absint($this->total_payments);
    }

    public function get_completed_order_count()
    {
        return OrderRepository::init()->retrieveBy([
            'subscription_id' => $this->id,
            'status'          => OrderStatus::COMPLETED
        ], true);
    }

    public function get_profile_id()
    {
        return apply_filters('ppress_subscription_profile_id', $this->profile_id, $this->get_id(), $this);
    }

    public function get_status()
    {
        return apply_filters('ppress_subscription_status', $this->status, $this->get_id(), $this);
    }

    public function get_status_label()
    {
        return SubscriptionStatus::get_label($this->get_status());
    }

    public function get_renewal_expiration_date_label()
    {
        $label = ! $this->is_active() || ! $this->is_recurring() ?
            esc_html__('Expiration Date', 'wp-user-avatar') :
            esc_html__('Renewal Date', 'wp-user-avatar');

        return apply_filters('ppress_subscription_renewal_expiration_date_label', $label, $this);
    }

    public function get_payment_method()
    {
        return OrderFactory::fromId($this->parent_order_id)->payment_method;
    }

    public function get_formatted_expiration_date()
    {
        $date = esc_html__('Lifetime', 'wp-user-avatar');

        if ( ! $this->is_lifetime()) {
            $date = ppress_format_date($this->expiration_date);
        }

        return apply_filters('ppress_subscription_formatted_expiration_date', $date, $this);
    }

    public function get_notes()
    {
        return apply_filters('ppress_subscription_note', $this->notes, $this->get_id(), $this);
    }

    public function add_note($note)
    {
        // append to the stored notes, not $this->notes: that's the list as of when this object was loaded, so
        // writing it back dropped notes added since, including this object's own earlier ones (e.g. cancel() then
        // expire() kept only the second status change note).
        $notes = json_decode((string)SubscriptionRepository::init()->retrieveColumn($this->id, 'notes'), true);

        if ( ! is_array($notes)) $notes = [];

        $notes[] = ppress_format_date_time(time()) . '|' . $note;

        $result = SubscriptionRepository::init()->updateColumn($this->id, 'notes', json_encode($notes));

        if (false !== $result) $this->notes = $notes;

        return $result;
    }

    public function get_subscription_terms()
    {
        $price = $this->get_recurring_amount();

        if ($this->billing_frequency == SubscriptionBillingFrequency::ONE_TIME) {
            $price = $this->get_initial_amount();
        }

        $cycle = ppress_display_amount(
            $price,
            OrderFactory::fromId($this->parent_order_id)->currency
        );

        $cycle .= ' / ';

        $cycle .= SubscriptionBillingFrequency::get_label($this->billing_frequency);

        return $cycle;
    }

    /**
     * Retrieve all subscription related payments.
     *
     * @return OrderEntity[]|string
     */
    public function get_all_orders()
    {
        return OrderRepository::init()->retrieveBy([
            'subscription_id' => $this->id,
            'number'          => 0
        ]);
    }

    /**
     * @return OrderEntity|false
     */
    public function get_last_order()
    {
        $orders = OrderRepository::init()->retrieveBy([
            'subscription_id' => $this->id,
            'number'          => 1,
            'plan_id'         => $this->get_plan_id(),
            'order'           => 'DESC'
        ]);

        if ( ! empty($orders)) return $orders[0];

        return false;
    }

    public function add_plan_role_to_customer()
    {
        $customer = CustomerFactory::fromId($this->customer_id);
        $plan     = ppress_get_plan($this->plan_id);

        $user = $customer->get_wp_user();

        if ($user instanceof \WP_User) {
            $user->add_role($plan->user_role);
        }

        do_action('ppress_added_plan_role_to_customer', $this);
    }

    public function remove_plan_role_from_customer()
    {
        $customer = CustomerFactory::fromId($this->customer_id);
        $plan     = ppress_get_plan($this->plan_id);

        $user = $customer->get_wp_user();

        if ($user instanceof \WP_User) {
            $user->remove_role($plan->user_role);
        }

        do_action('ppress_removed_plan_role_from_customer', $this);
    }

    /**
     * @param $profile_id
     *
     * @return false|int
     */
    public function activate_subscription($profile_id = '')
    {
        if ($this->is_active()) return false;

        // important we don't use update_status() as it's mostly needed when sub moved from one status to another.
        $this->status = SubscriptionStatus::ACTIVE;

        if ( ! empty($profile_id)) {
            $this->profile_id = $profile_id;
        }

        $sub_id = $this->save();

        $this->id = $sub_id;

        $this->add_plan_role_to_customer();

        do_action('ppress_subscription_activated', $this);

        $this->maybe_complete_subscription();

        return $sub_id;
    }

    /**
     * @param $profile_id
     *
     * @return false|int
     */
    public function enable_subscription_trial($profile_id = '')
    {
        if ($this->is_active()) return false;

        // important we don't use update_status() as it's mostly needed when sub moved from one status to another.
        $this->status = SubscriptionStatus::TRIALLING;

        if ( ! empty($profile_id)) {
            $this->profile_id = $profile_id;
        }

        $sub_id = $this->save();

        $this->id = $sub_id;

        $this->add_plan_role_to_customer();

        do_action('ppress_subscription_enabled_trial', $this);

        $this->maybe_complete_subscription();

        return $sub_id;
    }

    public function update_profile_id($val)
    {
        return SubscriptionRepository::init()->updateColumn($this->id, 'profile_id', $val);
    }

    /**
     * @param $subscription_status
     *
     * @return false|int
     */
    public function update_status($subscription_status)
    {
        $old_status = $this->status;

        $this->status = $subscription_status;

        $response = $this->save();

        $this->add_note(ppress_status_change_note(
            'subscription',
            (string)$old_status !== '' ? (SubscriptionStatus::get_label($old_status) ?: $old_status) : '',
            SubscriptionStatus::get_label($this->status) ?: $this->status,
            ppress_status_change_actor($this->get_payment_method())
        ));

        do_action('ppress_subscription_status_updated', $subscription_status, $old_status, $this);

        return $response;
    }


    /**
     * Returns the number of times the subscription has been billed
     *
     * @return int
     */
    public function get_times_billed()
    {
        $orders = OrderRepository::init()->retrieveBy([
            'subscription_id' => $this->id,
            'status'          => [OrderStatus::COMPLETED],
            'number'          => 0
        ]);

        return count($orders);
    }

    /**
     * Determines if subscription can be cancelled
     *
     * This method is filtered by payment methods in order to return true on subscriptions
     * that can be cancelled with a profile ID through the merchant processor
     *
     * @return bool
     */
    public function can_cancel()
    {
        if ($this->is_lifetime()) return false;

        return apply_filters('ppress_subscription_can_cancel', false, $this);
    }

    /**
     * @param bool $gateway_cancel set to true to cancel sub in gateway too.
     *
     * @return false|void
     */
    public function cancel($gateway_cancel = false)
    {
        if ($this->is_cancelled()) return false;

        $sub = clone $this; // gateway cancel() check sub status first before cancelling. hence we need a copy of the sub before it's cancelled below.

        $old_status = $this->status;

        if ($old_status != SubscriptionStatus::EXPIRED) {
            $this->update_status(SubscriptionStatus::CANCELLED);
        }

        if ($gateway_cancel === true && $sub->can_cancel()) {
            PaymentMethods::get_instance()->get_by_id($this->get_payment_method())->cancel($sub);
        }

        if ($this->is_lifetime()) {
            $this->remove_plan_role_from_customer();
        }

        do_action('ppress_subscription_cancelled', $this, $old_status);
    }

    /**
     * @return false|void
     */
    public function complete()
    {
        // Prevent setting a subscription as complete if it was previously set as cancelled.
        if ($this->is_cancelled()) return false;

        if ($this->update_status(SubscriptionStatus::COMPLETED)) {

            $this->add_plan_role_to_customer();

            do_action('ppress_subscription_completed', $this);
        }
    }

    /**
     * @param bool $check_expiration
     * @param bool $addBuffer
     * @param bool $include_lifetime expire a lifetime subscription too, e.g. when an admin chooses Expired. Lifetime
     *                               subscriptions keep their empty expiration date, so reactivating one later gives back
     *                               a normal lifetime subscription.
     *
     * @return false|void
     */
    public function expire($check_expiration = false, $addBuffer = false, $include_lifetime = false)
    {
        if ($this->is_lifetime() && ! $include_lifetime) return false;

        $expiration_date_timestamp = ppress_strtotime_utc($this->expiration_date);

        if ($addBuffer && ($this->is_cancelled() || $this->billing_frequency == SubscriptionBillingFrequency::DAILY)) {
            $addBuffer = false;
        }

        if (apply_filters('ppress_subscription_is_add_buffer', $addBuffer, $this)) {
            // added a day buffer to expiration date to give time for gateway to renew the sub
            $expiration_date_timestamp += apply_filters('ppress_subscription_buffer_seconds', absint(1.5 * DAY_IN_SECONDS), $this);
        }

        if ($check_expiration && time() <= $expiration_date_timestamp) {
            return false; // Do not mark as expired since real expiration date is in the future
        }

        $this->update_status(SubscriptionStatus::EXPIRED);

        $this->remove_plan_role_from_customer();

        do_action('ppress_subscription_expired', $this);
    }

    /**
     * @return void
     */
    public function payment_failed()
    {
        do_action('ppress_subscription_payment_failed', $this);
    }

    /**
     * @param $change_expiry_date
     * @param int $expiration_date timestamp in UTC
     *
     * @return false|int
     */
    public function renew($change_expiry_date = true, $expiration_date = '')
    {
        if ( ! empty($expiration_date)) {
            $expiration = CarbonImmutable::createFromTimestampUTC($expiration_date);
        } else {

            $old_expiry_date = ppress_strtotime_utc($this->expiration_date);

            // Determine what date to use as the start for the new expiration calculation
            if ($old_expiry_date > time() && $this->is_active()) {
                $base_date = $old_expiry_date;
                // renewing on schedule, so stay on the subscription's billing day.
                $keep_billing_day = true;
            } else {
                $base_date        = time();
                $keep_billing_day = false;
            }

            $expiration = $this->add_billing_period(CarbonImmutable::createFromTimestampUTC($base_date), $keep_billing_day);
        }

        $expiration = apply_filters('ppress_subscription_renewal_expiration', $expiration->toDateTimeString(), $this->id, $this);

        do_action('ppress_subscription_pre_renew', $this->id, $expiration, $this);

        if ($change_expiry_date === true) {
            $this->expiration_date = $expiration;
        }

        // e.g. a trial converting to paid. Going through update_status() fires ppress_subscription_status_updated so
        // listeners (eg. FuseWP) see the change. Renewals of an already active subscription keep the plain save().
        if ($this->status !== SubscriptionStatus::ACTIVE) {
            $status = $this->update_status(SubscriptionStatus::ACTIVE);
        } else {
            $status = $this->save();
        }

        $this->add_plan_role_to_customer();

        $this->maybe_complete_subscription();

        do_action('ppress_subscription_post_renew', $this->id, $expiration, $this);

        return $status;
    }

    /**
     * Adds one billing period of this subscription's billing frequency to a date.
     *
     * Months and years don't overflow: Jan 31 + 1 month is Feb 28, not Mar 3. With $keep_billing_day, a date that was
     * clamped to the end of a short month goes back to the subscription's billing day when the month allows it, so
     * Jan 31 → Feb 28 → Mar 31 instead of drifting to the 28th. This matches how payment gateways bill.
     *
     * @param CarbonImmutable $date
     * @param bool $keep_billing_day
     *
     * @return CarbonImmutable
     */
    public function add_billing_period($date, $keep_billing_day = false)
    {
        switch ($this->billing_frequency) {
            case SubscriptionBillingFrequency::DAILY :
                return $date->addDay();
            case SubscriptionBillingFrequency::WEEKLY :
                return $date->addWeek();
            case SubscriptionBillingFrequency::QUARTERLY :
                $next = $date->addMonthsNoOverflow(3);
                break;
            case SubscriptionBillingFrequency::EVERY_6_MONTHS :
                $next = $date->addMonthsNoOverflow(6);
                break;
            case SubscriptionBillingFrequency::YEARLY :
                $next = $date->addYearNoOverflow();
                break;
            default:
                $next = $date->addMonthNoOverflow();
                break;
        }

        if ($keep_billing_day && ! empty($this->created_date)) {

            $billing_day = CarbonImmutable::createFromTimestampUTC(ppress_strtotime_utc($this->created_date))->day;

            // only when $date itself was clamped to a month end, not when the billing day moved for another reason.
            if ($date->day < $billing_day && $date->day == $date->daysInMonth && $next->day < $billing_day) {
                $next = $next->setDay(min($billing_day, $next->daysInMonth));
            }
        }

        return $next;
    }

    /**
     * Subtracts one billing period of this subscription's billing frequency from a date: the reverse of
     * add_billing_period(). Given the expiration date, it returns when the current billing period started.
     *
     * Uses the subscription's own billing frequency, or the plan's when the subscription has none. Months and years
     * don't overflow, and an end date clamped to a short month goes back to the billing day, so Feb 28 is reversed
     * to Jan 31 for a subscription billed on the 31st.
     *
     * @param CarbonImmutable $date
     *
     * @return CarbonImmutable
     */
    public function subtract_billing_period($date)
    {
        $billing_frequency = ! empty($this->billing_frequency) ? $this->billing_frequency : $this->get_plan()->get_billing_frequency();

        switch ($billing_frequency) {
            case SubscriptionBillingFrequency::DAILY :
                return $date->subDay();
            case SubscriptionBillingFrequency::WEEKLY :
                return $date->subWeek();
            case SubscriptionBillingFrequency::QUARTERLY :
                $previous = $date->subMonthsNoOverflow(3);
                break;
            case SubscriptionBillingFrequency::EVERY_6_MONTHS :
                $previous = $date->subMonthsNoOverflow(6);
                break;
            case SubscriptionBillingFrequency::YEARLY :
                $previous = $date->subYearNoOverflow();
                break;
            default:
                $previous = $date->subMonthNoOverflow();
                break;
        }

        if ( ! empty($this->created_date)) {

            $billing_day = CarbonImmutable::createFromTimestampUTC(ppress_strtotime_utc($this->created_date))->day;

            // only when $date itself was clamped to a month end.
            if ($date->day < $billing_day && $date->day == $date->daysInMonth && $previous->day < $billing_day) {
                $previous = $previous->setDay(min($billing_day, $previous->daysInMonth));
            }
        }

        return $previous;
    }

    public function maybe_complete_subscription()
    {
        if ($this->is_completed()) return;

        $times_billed = $this->get_times_billed();

        // Complete subscription if applicable
        if ($this->total_payments > 0 && $times_billed >= $this->total_payments) {
            $this->complete();
            $this->add_plan_role_to_customer();
        }
    }

    /**
     * @param $args
     *
     * @return false|int
     */
    public function add_renewal_order($args)
    {
        $result = OrderService::init()->record_subscription_renewal_order(
            $args,
            $this
        );

        do_action('ppress_subscription_renewal_order_added', $args, $this);

        return $result;
    }

    /**
     * @return false|int
     */
    public function save()
    {
        if ($this->exists()) {

            $result = SubscriptionRepository::init()->update($this);

            do_action('ppress_membership_update_subscription', $result, $this);

            return $result;
        }

        $result = SubscriptionRepository::init()->add($this);

        do_action('ppress_membership_add_subscription', $result, $this);

        return $result;
    }

    public function get_meta_flag_id()
    {
        return sprintf('%s_%d', self::DB_META_KEY, $this->get_id());
    }

    /**
     * @param $meta_key
     * @param $meta_value
     *
     * @return int|false
     */
    public function update_meta($meta_key, $meta_value)
    {
        global $wpdb;

        // check the row exists by ID: get_meta() can't tell a missing row from an empty or "0" value (wpdb::get_var()
        // returns null for an empty string), and inserting again leaves get_meta() reading the old row.
        $existing_id = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM " . Base::meta_data_db_table() . " WHERE flag = %s AND meta_key = %s LIMIT 1",
                $this->get_meta_flag_id(), $meta_key
            )
        );

        if (empty($existing_id)) {

            return $wpdb->insert(
                Base::meta_data_db_table(),
                ['flag' => $this->get_meta_flag_id(), 'meta_key' => $meta_key, 'meta_value' => $meta_value],
                ['%s', '%s', '%s']
            );

        } else {

            return $wpdb->update(
                Base::meta_data_db_table(),
                ['meta_value' => $meta_value],
                ['flag' => $this->get_meta_flag_id(), 'meta_key' => $meta_key],
                ['%s'],
                ['%s', '%s']
            );
        }
    }

    /**
     * @param $meta_key
     *
     * @return string|null
     */
    public function get_meta($meta_key)
    {
        global $wpdb;

        $table = Base::meta_data_db_table();

        return $wpdb->get_var(
            $wpdb->prepare(
                "SELECT meta_value FROM $table WHERE flag = %s AND meta_key = %s",
                $this->get_meta_flag_id(), $meta_key
            )
        );
    }

    public function delete_meta($meta_key)
    {
        global $wpdb;

        $result = $wpdb->delete(
            Base::meta_data_db_table(),
            ['flag' => $this->get_meta_flag_id(), 'meta_key' => $meta_key],
            ['%s', '%s']
        );

        return $result !== false;
    }
}