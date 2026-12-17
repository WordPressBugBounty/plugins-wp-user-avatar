<?php

namespace ProfilePress\Core\Membership\Services;

use ProfilePress\Core\Base;
use ProfilePress\Core\Membership\Controllers\CheckoutSessionData;
use ProfilePress\Core\Membership\Models\Coupon\CouponFactory;
use ProfilePress\Core\Membership\Models\Coupon\CouponUnit;
use ProfilePress\Core\Membership\Models\Customer\CustomerFactory;
use ProfilePress\Core\Membership\Models\Order\CartEntity;
use ProfilePress\Core\Membership\Models\Order\OrderEntity as OrderEntity;
use ProfilePress\Core\Membership\Models\Order\OrderFactory;
use ProfilePress\Core\Membership\Models\Order\OrderStatus;
use ProfilePress\Core\Membership\Models\Order\OrderType;
use ProfilePress\Core\Membership\Models\Plan\PlanFactory;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionEntity;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionFactory;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionStatus;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionTrialPeriod;
use ProfilePress\Core\Membership\Repositories\OrderRepository;
use ProfilePress\Core\Membership\Repositories\SubscriptionRepository;
use ProfilePress\Core\ShortcodeParser\MyAccount\MyAccountTag;
use ProfilePressVendor\Carbon\CarbonImmutable;

class OrderService
{
    const ORDER_NOTE_META_KEY = 'order_notes';

    /**
     * @param CartEntity $cart_vars
     *
     * @return bool
     */
    public function is_free_checkout($cart_vars)
    {
        return Calculator::init($cart_vars->total)->isNegativeOrZero() && (
                ! PlanFactory::fromId($cart_vars->plan_id)->is_auto_renew() ||
                Calculator::init($cart_vars->recurring_amount)->isNegativeOrZero() ||
                $this->is_disable_payment_for_zero_initial_subscription_payment($cart_vars)
            );
    }

    /**
     * Should payment form be displayed when initial payment of a subscription zero amount?
     *
     * @param CartEntity $cart_vars
     *
     * @return bool
     */
    public function is_disable_payment_for_zero_initial_subscription_payment($cart_vars)
    {
        if (PlanFactory::fromId($cart_vars->plan_id)->is_recurring()) {
            return apply_filters('ppress_checkout_disable_payment_for_zero_initial_payment', false, $cart_vars);
        }

        return false;
    }

    /**
     * Whether the logged-in customer can't get the free trial of a plan because they have had one before.
     *
     * With the "One Time Trials" setting, a customer who has had a trial of the plan (or of any plan, with the
     * ppress_checkout_global_onetime_free_trial filter) gets no trial of it again.
     *
     * Whatever the setting, a plan change (an upgrade, downgrade or switch from one of their subscriptions) gets no
     * trial when the customer has had a free trial of any plan before, the current subscription's included. Otherwise
     * moving from plan to plan would start a new free trial each time, for nothing. Return true from the
     * ppress_allow_free_trial_on_plan_change filter to give trials on plan changes again.
     *
     * @param int|string $plan_id
     *
     * @return bool
     */
    public function customer_has_trialled($plan_id = '')
    {
        if (ppress_settings_by_key('one_time_trial') == 'true' && is_user_logged_in()) {

            $customer = CustomerFactory::fromUserId(get_current_user_id());

            if ($customer->exists()) {

                $cache_key = sprintf('ppress_has_trialled_%s_%s', $customer->id, $plan_id);

                $trials_count = wp_cache_get($cache_key);

                if (false === $trials_count) {

                    global $wpdb;

                    $table = Base::subscriptions_db_table();

                    if (apply_filters('ppress_checkout_global_onetime_free_trial', false, $customer, $plan_id)) {

                        $trials_count = $wpdb->get_var(
                            $wpdb->prepare(
                                "SELECT COUNT(*) FROM $table WHERE status != %s AND customer_id = %d AND trial_period != %s",
                                SubscriptionStatus::PENDING,
                                $customer->id,
                                SubscriptionTrialPeriod::DISABLED
                            )
                        );

                    } else {

                        $trials_count = $wpdb->get_var(
                            $wpdb->prepare(
                                "SELECT COUNT(*) FROM $table WHERE status != %s AND customer_id = %d AND plan_id = %d AND trial_period != %s",
                                SubscriptionStatus::PENDING,
                                $customer->id,
                                absint($plan_id),
                                SubscriptionTrialPeriod::DISABLED
                            )
                        );
                    }

                    wp_cache_set($cache_key, $trials_count, '', MINUTE_IN_SECONDS);
                }

                if (absint($trials_count) > 0) return true;
            }
        }

        // get_pro_rated_upgrade_cost() sets the order type for this checkout once the plan change is allowed.
        if (
            is_user_logged_in() &&
            in_array(CheckoutSessionData::get_order_type($plan_id), [OrderType::UPGRADE, OrderType::DOWNGRADE], true)
        ) {

            $customer = CustomerFactory::fromUserId(get_current_user_id());

            if ($customer->exists() && ! apply_filters('ppress_allow_free_trial_on_plan_change', false, $customer, $plan_id)) {

                $cache_key = sprintf('ppress_has_trialled_%s_any', $customer->id);

                $trials_count = wp_cache_get($cache_key);

                if (false === $trials_count) {

                    global $wpdb;

                    $table = Base::subscriptions_db_table();

                    // any plan, the subscription being changed included. Pending ones are checkouts not completed.
                    $trials_count = $wpdb->get_var(
                        $wpdb->prepare(
                            "SELECT COUNT(*) FROM $table WHERE status != %s AND customer_id = %d AND trial_period != %s",
                            SubscriptionStatus::PENDING,
                            $customer->id,
                            SubscriptionTrialPeriod::DISABLED
                        )
                    );

                    wp_cache_set($cache_key, $trials_count, '', MINUTE_IN_SECONDS);
                }

                if (absint($trials_count) > 0) return true;
            }
        }

        return false;
    }

    /**
     * Handle calculating a percentage/fraction (proration) we should charge the
     * user for based on the current day of the month before their next bill cycle.
     * To use yourself, implement a getSubscription method which returns an object
     * containing current_period_start and current_period_end DateTime objects.
     *
     * @param string|\Datetime $currentPeriodStart
     * @param string|\Datetime $currentPeriodEnd
     *
     * @return  float
     */
    protected function prorateUpcomingBillingCycle($currentPeriodStart, $currentPeriodEnd)
    {
        $now = CarbonImmutable::now('UTC')->toDateTime();

        if (is_string($currentPeriodStart)) {
            $currentPeriodStart = CarbonImmutable::parse($currentPeriodStart, 'UTC')->toDateTime();
        }

        if (is_string($currentPeriodEnd)) {
            $currentPeriodEnd = CarbonImmutable::parse($currentPeriodEnd, 'UTC')->toDateTime();
        }

        // get the number of second difference between the cycle start and end date
        $currentPeriodStartEpoch = (int)$currentPeriodStart->format('U');
        $currentPeriodEndEpoch   = (int)$currentPeriodEnd->format('U');
        $nowEpoch                = (int)$now->format('U');

        // if we aren't between the start and end of the subscription period, we have a problem
        // hence we return 0.
        if ($nowEpoch < $currentPeriodStartEpoch || $nowEpoch > $currentPeriodEndEpoch) {
            return 0;
        }

        // get the difference of the start and end time in seconds
        $epochDifference = $currentPeriodEndEpoch - $currentPeriodStartEpoch;

        // get the prorated number of seconds till the end of the subscription period
        $remainingSecondsInPeriod = $currentPeriodEndEpoch - $nowEpoch;

        // return fraction of the total seconds in the current billing period
        return $remainingSecondsInPeriod / $epochDifference;
    }

    /**
     * When the subscription's current billing period started: its expiration date minus one billing period.
     *
     * Falls back to the created date when that would be earlier than the created date (the first period, or a free
     * trial shorter than a billing period), when the subscription is still in its unpaid free trial (the trial is its
     * only period so far, see SubscriptionEntity::is_unpaid_trial()), or when the expiration date is more than one
     * billing period away (e.g. set by hand, or kept from the previous plan on a downgrade).
     *
     * @param SubscriptionEntity $subscription
     *
     * @return CarbonImmutable in UTC
     */
    protected function get_current_billing_period_start($subscription)
    {
        $created_date = CarbonImmutable::parse($subscription->created_date, 'UTC');

        if ($subscription->is_unpaid_trial()) return $created_date;

        $period_start = $subscription->subtract_billing_period(CarbonImmutable::parse($subscription->expiration_date, 'UTC'));

        if ($period_start->lessThan($created_date) || $period_start->greaterThan(CarbonImmutable::now('UTC'))) {
            return $created_date;
        }

        return $period_start;
    }

    /**
     * @param int $from_sub_id Subscription ID being upgraded from
     * @param int $to_plan_id Plan ID being upgraded to
     * @param string $old_price
     * @param string $new_price
     *
     * @return mixed|string|null
     *
     * @see https://gist.github.com/cballou/774c5a15f9771314f0d1
     *
     */
    protected function get_time_based_pro_rated_upgrade_cost($from_sub_id, $to_plan_id, $old_price, $new_price)
    {
        $fromSub = SubscriptionFactory::fromId($from_sub_id);
        $toPlan  = ppress_get_plan($to_plan_id);

        // If the subscription being upgraded is lifetime, we cannot use time based pro-ration, so fall back to cost based.
        if ($fromSub->is_lifetime()) {
            return Calculator::init($new_price)->minus($old_price)->val();
        }

        // The billing period the customer last paid for, not the whole life of the subscription: renewals move the
        // expiration date forward but not the created date.
        $period_start = $this->get_current_billing_period_start($fromSub);

        $subscription_length_seconds = $period_start->diffInSeconds(CarbonImmutable::parse($fromSub->expiration_date, 'UTC'));
        $seconds_until_expires       = CarbonImmutable::parse($fromSub->expiration_date, 'UTC')->diffInSeconds(CarbonImmutable::now('UTC'));
        $seconds_used                = Calculator::init($subscription_length_seconds)->minus($seconds_until_expires)->val();

        // If the subscription has been purchased (or renewed) within the minimum time fall back on cost-based
        if (apply_filters('ppress_get_time_based_pro_rated_minimum_time', DAY_IN_SECONDS) >= $seconds_used) {
            return Calculator::init($new_price)->minus($old_price)->val();
        }

        $credit = 0;

        if ($fromSub->is_active()) {
            // "Unused" price of current subscription
            $credit = Calculator::init($old_price)->multipliedBy(
                $this->prorateUpcomingBillingCycle($period_start->toDateTime(), $fromSub->expiration_date)
            )->val();
        }

        // Lifetime upgrades are calculated differently because the amount of time left is unlimited.
        $prorated = Calculator::init($new_price)->minus($credit)->val();

        return apply_filters('ppress_get_time_based_pro_rated_upgrade_cost', $prorated, $from_sub_id, $to_plan_id);
    }

    /**
     * Calculate the prorated cost to upgrade a subscription
     *
     * Calculations are based on the time remaining on a subscription instead of a price comparison.
     *
     * @param int $from_sub_id
     * @param int $to_plan_id
     *
     * @return string The prorated cost to upgrade the subscription
     */
    public function get_pro_rated_upgrade_cost($from_sub_id, $to_plan_id)
    {
        $proration_method = ppress_settings_by_key('proration_method', 'cost-based', true);

        $fromSub = SubscriptionFactory::fromId($from_sub_id);
        $toPlan  = ppress_get_plan($to_plan_id);

        if ( ! $fromSub->exists() || ! $fromSub->is_active() || $fromSub->get_completed_order_count() < 1) {
            return Calculator::init($toPlan->get_price())->isNegativeOrZero() ? '0' : $toPlan->get_price();
        }

        // The credit is what the customer pays for each period: the recurring price. The first payment isn't, because
        // it can include a signup fee, or be just the prorated difference when this subscription itself came from a
        // plan change. One-time purchases have no recurring price, so what they paid is the credit.
        //
        // The credit must be the same kind of amount as the new plan price. When prices include tax, the new plan
        // price is gross, so the credit stays gross too. Subtracting the tax there would compare net with gross and
        // charge the tax on a switch between plans at the same price.
        $prices_include_tax = TaxService::init()->is_price_inclusive_tax() === true;

        if (Calculator::init($fromSub->get_recurring_amount())->isGreaterThan('0')) {
            $old_price = $fromSub->get_recurring_amount();

            if ( ! $prices_include_tax) {
                $old_price = Calculator::init($old_price)->minus($fromSub->get_recurring_tax())->val();
            }
        } else {
            $old_price = $fromSub->get_initial_amount();

            if ( ! $prices_include_tax) {
                $old_price = Calculator::init($old_price)->minus($fromSub->get_initial_tax())->val();
            }
        }
        $new_price = $toPlan->get_price();

        $order_type = Calculator::init($old_price)->isGreaterThan($new_price) ? OrderType::DOWNGRADE : OrderType::UPGRADE;

        ppress_session()->set(CheckoutSessionData::ORDER_TYPE, [
            'plan_id'    => $to_plan_id,
            'order_type' => $order_type,
        ]);

        if ($fromSub->is_unpaid_trial() && Calculator::init($new_price)->isGreaterThan($old_price)) {
            // Moving to a pricier plan while still in its free trial: the customer hasn't paid for any time yet, so
            // there is nothing to credit. Also when the trial was cancelled, or started by the free checkout and so
            // marked active (see SubscriptionEntity::is_unpaid_trial()). It ends the trial and charges the new plan's
            // full price, and its period starts now. A downgrade or a switch to a plan at the same price goes the
            // normal way (order_type calls a same-price switch an upgrade).
            $prorated = $new_price;
        } elseif ($proration_method == 'cost-based') {
            $prorated = Calculator::init($new_price)->minus($old_price)->val();
        } else {
            $prorated = $this->get_time_based_pro_rated_upgrade_cost($from_sub_id, $to_plan_id, $old_price, $new_price);
        }

        // lets add-ons price their own kinds of plan change, e.g. Team Memberships seat changes.
        $prorated = apply_filters('ppress_pro_rated_upgrade_cost', $prorated, $fromSub, $toPlan, $old_price, $new_price, $order_type);

        return Calculator::init($prorated)->isNegativeOrZero() ? '0' : $prorated;
    }

    /**
     * @param $args
     *
     * @return CartEntity
     */
    public function checkout_order_calculation($args)
    {
        $defaults = [
            'plan_id'            => 0,
            'coupon_code'        => '',
            'tax_rate'           => '0',
            'change_plan_sub_id' => '0'
        ];

        $args = wp_parse_args($args, $defaults);

        $planObj = ppress_get_plan(absint($args['plan_id']));

        do_action('ppress_before_checkout_order_calculation', $args, $planObj);

        $tax_rate = $args['tax_rate'];

        $coupon_code = ! empty($args['coupon_code']) ? $args['coupon_code'] : '';

        $change_plan_sub_id = intval($args['change_plan_sub_id']);

        $prorated_price_flag = false;
        $prorated_price      = '0';

        // Reset the session order type on every calculation. get_pro_rated_upgrade_cost() below sets it again,
        // but only for a plan change whose subscription passed the ownership and can_switch_to_plan() checks.
        //
        // Without this reset, ORDER_TYPE was only ever written, never cleared. A customer could trigger a
        // change-plan order review (ppress_update_order_review with isChangePlanUpdate=true), which staged
        // upgrade/downgrade for plan X, then do a normal new checkout for plan X. That checkout read the stale type:
        // coupons restricted to existing purchases (retention coupons) passed is_valid(), the order was saved as
        // an upgrade/downgrade, and a free DOWNGRADE pushed Stripe's first bill back to the old expiry date.
        //
        // Every reader of CheckoutSessionData::get_order_type() during process_checkout() runs after this
        // calculation, so they all see the type for the current request.
        ppress_session()->set(CheckoutSessionData::ORDER_TYPE, null);

        $fromSub          = SubscriptionFactory::fromId($change_plan_sub_id);
        $current_customer = CustomerFactory::fromUserId(get_current_user_id());

        if (
            $change_plan_sub_id > 0 &&
            $fromSub->exists() &&
            $current_customer->exists() &&
            $fromSub->get_customer_id() === (int)$current_customer->id &&
            $fromSub->can_switch_to_plan(absint($args['plan_id']))
        ) {
            $prorated_price_flag = true;
            $prorated_price      = $this->get_pro_rated_upgrade_cost($change_plan_sub_id, absint($args['plan_id']));
        }

        $sub_total = $planObj->has_free_trial() ? '0' : (true === $prorated_price_flag ? $prorated_price : $planObj->price);

        if ($planObj->is_recurring() && ! empty($planObj->signup_fee) && Calculator::init($planObj->signup_fee)->isGreaterThan('0')) {
            $sub_total = Calculator::init($sub_total)->plus($planObj->signup_fee)->val();
        }

        $recurring_amount = $planObj->is_recurring() ? $planObj->price : '0';

        $discount_percentage  = '';
        $tax_amount           = '0';
        $recurring_tax_amount = '0';
        $discount_amount      = '0';
        $tax_rate_decimal     = '0';

        $couponObj = CouponFactory::fromCode($coupon_code);

        $order_type = CheckoutSessionData::get_order_type(absint($args['plan_id']));
        if ( ! $order_type) {
            $order_type = OrderType::NEW_ORDER;
        }

        // Re-validate at calculation time. apply_discount() already ran is_valid(),
        // but final checkout and order review previously trusted the staged session
        // code whenever the coupon row still existed.
        if ($couponObj->exists() && $couponObj->is_valid(absint($args['plan_id']), $order_type)) {

            $discount_amount = $couponObj->amount;

            $recurring_discount_amount = $discount_amount;

            if ($couponObj->unit == CouponUnit::PERCENTAGE) {

                $discount_percentage = $couponObj->amount;

                $discount_amount = Calculator::init($discount_amount)
                                             ->dividedBy('100')
                                             ->multipliedBy($sub_total)
                                             ->val();

                $recurring_discount_amount = Calculator::init($recurring_discount_amount)
                                                       ->dividedBy('100')
                                                       ->multipliedBy($recurring_amount)
                                                       ->val();
            }

            if ($planObj->is_recurring() && $couponObj->is_recurring()) {
                $recurring_amount = Calculator::init($recurring_amount)->minus($recurring_discount_amount)->val();
            }
        } elseif ( ! empty($coupon_code)) {
            ppress_session()->set(CheckoutSessionData::COUPON_CODE, null);
            $coupon_code = '';
        }

        if (
            apply_filters('ppress_checkout_is_tax_enabled', TaxService::init()->is_tax_enabled(), $args) &&
            ! empty($tax_rate) &&
            ! Calculator::init($tax_rate)->isNegativeOrZero()
        ) {

            $tax_rate_decimal = Calculator::init($tax_rate)->dividedBy('100')->val();

            if (TaxService::init()->is_price_inclusive_tax() === true) {

                $gross_amount = Calculator::init($sub_total)->minus($discount_amount)->val();

                $tax_calculation_base_total = Calculator::init($gross_amount)->dividedBy(
                    Calculator::init('1')->plus($tax_rate_decimal)->val()
                )->val();

                $tax_amount = Calculator::init($gross_amount)->minus($tax_calculation_base_total)->val();

                $sub_total = Calculator::init($tax_calculation_base_total)->plus($discount_amount)->val();

                if ($planObj->is_recurring()) {

                    $old_recurring_amount = $recurring_amount;

                    $recurring_amount = Calculator::init($recurring_amount)->dividedBy(
                        Calculator::init('1')->plus($tax_rate_decimal)->val()
                    )->val();

                    $recurring_tax_amount = Calculator::init($old_recurring_amount)->minus($recurring_amount)->val();
                }

            } else {

                $tax_amount = Calculator::init($sub_total)->minus($discount_amount)->multipliedBy($tax_rate_decimal)->val();

                $recurring_tax_amount = Calculator::init($recurring_amount)->multipliedBy($tax_rate_decimal)->val();
            }
        }

        $total = Calculator::init($sub_total)->minus($discount_amount)->plus($tax_amount)->val();

        $recurring_amount = Calculator::init($recurring_tax_amount)->plus($recurring_amount)->val();

        $cart                      = new CartEntity();
        $cart->prorated_price      = $prorated_price;
        $cart->plan_id             = $planObj->id;
        // only a plan change that was actually prorated (the customer's own subscription, an allowed switch).
        $cart->change_plan_sub_id  = $prorated_price_flag ? $change_plan_sub_id : 0;
        $cart->sub_total           = $sub_total;
        $cart->coupon_code         = $coupon_code;
        $cart->discount_amount     = $discount_amount;
        $cart->discount_percentage = $discount_percentage;
        $cart->tax_rate            = $tax_rate;
        $cart->tax_rate_decimal    = $tax_rate_decimal;
        $cart->tax_amount          = $tax_amount;
        $cart->total               = $total;

        // recurring vars
        $cart->initial_amount     = $total;
        $cart->initial_tax        = $tax_amount;
        $cart->initial_tax_rate   = $tax_rate;
        $cart->recurring_tax_rate = $tax_rate;
        $cart->recurring_amount   = $recurring_amount;
        $cart->recurring_tax      = $recurring_tax_amount;
        $cart->expiration_date    = SubscriptionService::init()->get_plan_expiration_datetime($planObj->id);

        return apply_filters('ppress_checkout_cart_entity_vars', $cart, $args);
    }

    public function get_customer_orders_url($customer_id, $order_status = false)
    {
        $args = ['by_ci' => $customer_id];
        if ($order_status) $args['status'] = $order_status;

        return add_query_arg($args, PPRESS_MEMBERSHIP_ORDERS_SETTINGS_PAGE);
    }

    /**
     * Generate an order key
     *
     * @return string The order key.
     */
    public function generate_order_key()
    {
        // the key alone opens the order's receipt for logged-out visitors, so it must not be guessable: uniqid() is
        // time-based. Same 32 lowercase hex characters as before.
        $key = bin2hex(random_bytes(16));

        return apply_filters('ppress_generate_order_key', $key);
    }

    /**
     * @param $order_id
     *
     * @return false|int
     */
    public function delete_order($order_id)
    {
        $result = OrderRepository::init()->delete($order_id);

        if ($result) {
            OrderRepository::init()->delete_all_meta_data($order_id);
        }

        do_action('ppress_order_deleted', $order_id);

        return $result;
    }

    /**
     * @param $order_id
     *
     * @return array
     */
    public function get_order_notes($order_id)
    {
        global $wpdb;

        $table = Base::order_meta_db_table();

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT meta_id, meta_value FROM $table WHERE meta_key = %s AND ppress_order_id = %d",
                self::ORDER_NOTE_META_KEY,
                $order_id
            ),
            ARRAY_A
        );
    }

    public function add_order_note($order_id, $note)
    {
        $note = ppress_format_date_time(time()) . '|' . $note;

        return OrderRepository::init()->add_meta_data(
            $order_id,
            self::ORDER_NOTE_META_KEY,
            $note
        );
    }

    /**
     * @param int $meta_id Note meta ID
     *
     * @return bool
     */
    public function delete_order_note_by_id($meta_id)
    {
        return delete_metadata_by_mid('ppress_order', $meta_id);
    }

    public function delete_all_order_notes($order_id)
    {
        return OrderRepository::init()->delete_meta_data(
            $order_id,
            self::ORDER_NOTE_META_KEY
        );
    }

    /**
     * @param array $args
     * @param SubscriptionEntity $subscription
     *
     * @return false|int
     */
    public function record_subscription_renewal_order($args, $subscription)
    {
        $args = wp_parse_args($args, [
            'total_amount'   => '', // This is the full amount that was charged at the gateway, INCLUDING tax.
            'transaction_id' => '',
            'payment_method' => '',
        ]);

        $orders = OrderRepository::init()->retrieveBy([
            'transaction_id' => $args['transaction_id'],
            'number'         => 1
        ]);

        if ( ! empty($orders)) return false;

        $parent_order = OrderFactory::fromId($subscription->parent_order_id);

        $new_order                   = new OrderEntity();
        $new_order->subscription_id  = $subscription->id;
        $new_order->customer_id      = $subscription->customer_id;
        $new_order->plan_id          = $parent_order->plan_id;
        $new_order->billing_address  = $parent_order->billing_address;
        $new_order->billing_city     = $parent_order->billing_city;
        $new_order->billing_state    = $parent_order->billing_state;
        $new_order->billing_country  = $parent_order->billing_country;
        $new_order->billing_postcode = $parent_order->billing_postcode;
        $new_order->billing_phone    = $parent_order->billing_phone;
        $new_order->order_key        = OrderService::init()->generate_order_key();
        $new_order->order_type       = OrderType::RENEWAL_ORDER;
        $new_order->transaction_id   = $args['transaction_id'];
        $new_order->payment_method   = ! empty($args['payment_method']) ? $args['payment_method'] : $parent_order->payment_method;
        $new_order->status           = OrderStatus::COMPLETED;
        $new_order->mode             = $parent_order->mode;
        $new_order->date_completed   = current_time('mysql', true);
        $new_order->currency         = $parent_order->currency;

        // Force the renewal to have no discount codes.
        $new_order->discount    = '0';
        $new_order->coupon_code = '';

        if ( ! empty($subscription->recurring_tax)) {
            $new_order->tax = $subscription->recurring_tax;
        }

        if ( ! empty($subscription->recurring_tax_rate)) {
            $new_order->tax_rate = $subscription->recurring_tax_rate;
        }

        $new_order->subtotal = ppress_sanitize_amount(Calculator::init($args['total_amount'])->minus($new_order->tax)->val());
        $new_order->total    = ppress_sanitize_amount($args['total_amount']);

        $order_id = $new_order->save();

        $new_order->id = $order_id;

        // ensures after completed order actions are triggered
        $new_order->complete_order();

        do_action('ppress_subscription_renewed', $subscription->id, $order_id);

        return $order_id;
    }

    /**
     * @param $order_id
     *
     * @return bool
     */
    public function process_order_refund($order_id)
    {
        $order = OrderRepository::init()->retrieve($order_id);

        if ($order->exists() && $order->is_refundable()) {

            $payment_method = ppress_get_payment_method($order->payment_method);

            if (is_object($payment_method) && method_exists($payment_method, 'process_refund')) {

                $response = $payment_method->process_refund(
                    $order->get_id(),
                    $order->get_total()
                );

                if ($response === true) {
                    $order->refund_order();
                    SubscriptionRepository::init()->retrieve($order->subscription_id)->cancel(true);

                    return true;
                }
            }
        }

        return false;
    }

    public function frontend_view_order_url($order_key)
    {
        return add_query_arg(['order_key' => $order_key], MyAccountTag::get_endpoint_url('list-orders'));
    }

    public function admin_view_order_url($order_id_or_key)
    {
        $order_id = $order_id_or_key;
        if ( ! is_numeric($order_id_or_key)) {
            $order_id = OrderFactory::fromOrderKey($order_id_or_key)->id;
        }

        return add_query_arg([
            'ppress_order_action' => 'edit',
            'id'                  => $order_id
        ], PPRESS_MEMBERSHIP_ORDERS_SETTINGS_PAGE);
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