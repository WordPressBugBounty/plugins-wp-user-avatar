<?php

namespace ProfilePress\Core\LMS;

use ProfilePress\Core\Membership\Models\Customer\CustomerFactory;
use ProfilePress\Core\Membership\Models\Order\OrderStatus;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionEntity;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionStatus;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Whether a student has actually paid for a paid course, for rewards that outlast access: certificates (and, in the
 * Advanced Courses add-on, completion actions). Access itself doesn't change: a free trial still opens the course.
 *
 * Only clear evidence counts against a student: a trial still running, a trial that ended without a payment, or a
 * refunded payment. Students enrolled by hand, free courses, plans no longer attached to the course and subscriptions
 * without orders (e.g. added by an admin) count as paid.
 */
class PaidStatus
{
    const PAID = 'paid';
    const TRIAL = 'trial';
    const REFUNDED = 'refunded';
    const UNPAID = 'unpaid';

    /** @var array user ID|course ID => status */
    private static $cache = [];

    /**
     * Setting: hold certificates during free trials and withdraw them after refunds and unpaid trials.
     */
    public static function rewards_need_payment()
    {
        return ppress_settings_by_key('lms_rewards_need_payment', 'yes', true) == 'yes';
    }

    /**
     * Whether rewards for this student and course wait for (or were withdrawn for lack of) a payment.
     *
     * @return string '' or one of TRIAL, REFUNDED, UNPAID.
     */
    public static function withheld_reason($user_id, Course $course)
    {
        if ( ! self::rewards_need_payment()) return '';

        $status = self::get($user_id, $course);

        return $status == self::PAID ? '' : $status;
    }

    /**
     * @return string one of PAID, TRIAL, REFUNDED, UNPAID.
     */
    public static function get($user_id, Course $course)
    {
        $user_id   = absint($user_id);
        $cache_key = $user_id . '|' . $course->get_id();

        if ( ! isset(self::$cache[$cache_key])) {
            self::$cache[$cache_key] = apply_filters('ppress_lms_paid_status', self::compute($user_id, $course), $user_id, $course);
        }

        return self::$cache[$cache_key];
    }

    public static function clear_cache()
    {
        self::$cache = [];
    }

    private static function compute($user_id, Course $course)
    {
        if ( ! $user_id || $course->get_access_type() != Course::ACCESS_PAID) return self::PAID;

        $enrollment = Repository::get_enrollment($user_id, $course->get_id());

        if ($enrollment && $enrollment->source == Repository::SOURCE_MANUAL) return self::PAID;

        $plan_ids = array_map('intval', $course->get_plan_ids());

        $customer = CustomerFactory::fromUserId($user_id);

        if (empty($plan_ids) || ! $customer->user_exists()) return self::PAID;

        $subs = [];

        // active ones include subscriptions add-ons share with the user, e.g. a seat on a team plan.
        foreach (array_merge($customer->get_active_subscriptions(), $customer->get_subscriptions()) as $sub) {
            if (in_array((int)$sub->plan_id, $plan_ids, true)) $subs[$sub->get_id()] = $sub;
        }

        if (empty($subs)) return self::PAID;

        $statuses = array_map([__CLASS__, 'subscription_status'], $subs);

        foreach ([self::PAID, self::TRIAL, self::REFUNDED, self::UNPAID] as $status) {
            if (in_array($status, $statuses, true)) return $status;
        }

        return self::PAID;
    }

    private static function subscription_status(SubscriptionEntity $sub)
    {
        $refunded = false;

        foreach (Repository::get_subscription_orders($sub->get_id()) as $order) {
            // a trial's first order is free; any other completed order is a purchase, coupons included.
            if ($order->status == OrderStatus::COMPLETED && ((float)$order->total > 0 || ! $sub->has_trial())) return self::PAID;

            if ($order->status == OrderStatus::REFUNDED) $refunded = true;
        }

        if ($sub->get_status() == SubscriptionStatus::TRIALLING && $sub->is_active() && ! $sub->is_expired()) return self::TRIAL;

        if ($refunded) return self::REFUNDED;

        if ($sub->has_trial()) return self::UNPAID;

        // no evidence either way, e.g. a subscription an admin added without an order.
        return self::PAID;
    }
}
