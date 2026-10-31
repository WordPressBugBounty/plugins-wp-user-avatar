<?php

namespace ProfilePress\Core\Membership;

use ProfilePress\Core\Membership\Models\Customer\CustomerFactory;
use ProfilePress\Core\Membership\Models\Group\GroupEntity;
use ProfilePress\Core\Membership\Models\Group\GroupFactory;
use ProfilePress\Core\Membership\Models\Plan\PlanEntity;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionBillingFrequency;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionEntity;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionTrialPeriod;
use ProfilePress\Core\Membership\Repositories\GroupRepository;
use ProfilePress\Core\Membership\Repositories\PlanRepository;
use ProfilePress\Core\Membership\Services\Calculator;

/**
 * What the checkout page shows when it's opened without a plan: a grid of plans to choose from (setting "Checkout
 * Without a Plan"). Plans in a plan group share one card with the group's plans as options, since those are the plans
 * a member can switch between. A group card always submits to the group checkout; for a member of the group,
 * FrontendController::change_plan_shim() turns that into the plan change checkout with the chosen plan selected.
 */
class CheckoutPlanGrid
{
    const SETTING = 'checkout_without_plan';
    const SETTING_PLANS = 'checkout_without_plan_plans';

    const SHOW_ALL = 'all';
    const SHOW_SELECTED = 'selected';
    const SHOW_MESSAGE = 'message';

    const SETTING_LAYOUT = 'checkout_plans_layout';
    const LAYOUT_GRID = 'grid';
    const LAYOUT_LIST = 'list';

    public static function mode()
    {
        $mode = ppress_settings_by_key(self::SETTING, self::SHOW_ALL, true);

        return in_array($mode, [self::SHOW_ALL, self::SHOW_SELECTED, self::SHOW_MESSAGE], true) ? $mode : self::SHOW_ALL;
    }

    /**
     * Cards side by side (grid), or one row per plan (list), which compares better when there are many plans.
     */
    public static function layout()
    {
        $layout = ppress_settings_by_key(self::SETTING_LAYOUT, self::LAYOUT_GRID, true);

        return apply_filters('ppress_checkout_plan_grid_layout', $layout == self::LAYOUT_LIST ? self::LAYOUT_LIST : self::LAYOUT_GRID);
    }

    /**
     * A plan's description as plain text on one line, for the list layout (cut short there, in full on hover).
     */
    public static function plain_description(PlanEntity $plan)
    {
        return trim(preg_replace('/\s+/', ' ', wp_strip_all_tags($plan->get_description())));
    }

    /**
     * @return PlanEntity[] active plans to show, in the order of the Membership Plans list.
     */
    public static function plans($mode = null)
    {
        $mode  = $mode ?: self::mode();
        $plans = PlanRepository::init()->retrieveAll(0, 1, 'true');

        if ($mode == self::SHOW_SELECTED) {
            $selected = self::selected_plan_ids();
            $plans    = array_values(array_filter($plans, function ($plan) use ($selected) {
                return in_array((int)$plan->id, $selected, true);
            }));
        }

        return apply_filters('ppress_checkout_plan_grid_plans', $plans);
    }

    private static function selected_plan_ids()
    {
        return array_map('absint', array_filter((array)ppress_settings_by_key(self::SETTING_PLANS, [], true)));
    }

    /**
     * The cards to show, each either ['type' => 'plan', 'plan' => PlanEntity, ...] or
     * ['type' => 'group', 'group' => GroupEntity, 'plans' => PlanEntity[], ...]. A group is one card where it has two
     * or more of the plans shown, placed where its first plan would be.
     *
     * @param int $user_id signed-in user, to mark their current plans.
     */
    public static function items($user_id = 0, $mode = null)
    {
        return self::items_for(self::plans($mode), $user_id, true);
    }

    /**
     * @param PlanEntity[] $plans
     * @param bool $group_cards whether plans of a plan group share one card (the checkout page), or each gets its
     *                          own (a pricing section, where tiers are compared side by side).
     */
    public static function items_for($plans, $user_id = 0, $group_cards = true)
    {
        if ( ! $group_cards) {
            $items = array_map(function ($plan) use ($user_id) {
                return self::plan_item($plan, $user_id);
            }, $plans);

            return apply_filters('ppress_checkout_plan_grid_items', $items, $user_id);
        }

        $by_id = [];
        foreach ($plans as $plan) {
            $by_id[(int)$plan->id] = $plan;
        }

        $group_of = [];
        $grouped  = [];
        foreach (GroupRepository::init()->retrieveAll() as $group) {
            $members = array_values(array_filter(array_map('absint', $group->get_plan_ids()), function ($id) use ($by_id, $group_of) {
                return isset($by_id[$id]) && ! isset($group_of[$id]);
            }));

            if (count($members) < 2) continue;

            foreach ($members as $id) {
                $group_of[$id] = $group;
            }

            $grouped[$group->get_id()] = array_map(function ($id) use ($by_id) {
                return $by_id[$id];
            }, $members);
        }

        $items = [];
        $added = [];

        foreach ($plans as $plan) {
            $id = (int)$plan->id;

            if ( ! isset($group_of[$id])) {
                $items[] = self::plan_item($plan, $user_id);
                continue;
            }

            /** @var GroupEntity $group */
            $group = $group_of[$id];

            if (isset($added[$group->get_id()])) continue;

            $added[$group->get_id()] = true;
            $items[]                 = self::group_item($group, $grouped[$group->get_id()], $user_id);
        }

        return apply_filters('ppress_checkout_plan_grid_items', $items, $user_id);
    }

    private static function plan_item(PlanEntity $plan, $user_id)
    {
        $item = [
            'type'           => 'plan',
            'plan'           => $plan,
            'current'        => $user_id && ppress_is_plan_repurchase_blocked($plan, $user_id),
            'url'            => $plan->get_checkout_url(),
            // a member on another plan of the same group switches to this one, as in My Account.
            'switch_url'     => '',
            'switch_blocked' => false,
        ];

        $group_id = $user_id && ! $item['current'] ? $plan->get_group_id() : false;
        $sub      = $group_id ? self::own_subscription_in(GroupFactory::fromId($group_id), $user_id) : false;

        if ($sub && (int)$sub->get_plan_id() !== (int)$plan->id) {
            if ($sub->can_switch_to_plan($plan->id)) {
                $item['switch_url'] = add_query_arg('default', (int)$plan->id, ppress_plan_checkout_url($sub->get_id(), true));
            } else {
                // e.g. a subscription still waiting for its first payment can't change plan yet.
                $item['switch_blocked'] = true;
            }
        }

        return $item;
    }

    /**
     * @param PlanEntity[] $plans
     */
    private static function group_item(GroupEntity $group, $plans, $user_id)
    {
        // the member's own subscription to a plan of the group, as the plan change checkout requires.
        $sub = $user_id ? self::own_subscription_in($group, $user_id) : false;

        $ids     = array_map(function ($plan) {
            return (int)$plan->id;
        }, $plans);
        $current = $sub ? (int)$sub->get_plan_id() : 0;
        $default = (int)$group->get_default_plan_id();

        return [
            'type'            => 'group',
            'group'           => $group,
            'plans'           => $plans,
            'selected'        => in_array($current, $ids, true) ? $current : (in_array($default, $ids, true) ? $default : $ids[0]),
            'current_plan_id' => $current,
            // e.g. a subscription still waiting for its first payment can't change plan yet.
            'can_switch'      => $sub ? $sub->can_change_plan() : true,
        ];
    }

    /**
     * @return SubscriptionEntity|false
     */
    private static function own_subscription_in(GroupEntity $group, $user_id)
    {
        $customer = CustomerFactory::fromUserId($user_id);

        if ( ! $customer->exists()) return false;

        foreach ($group->get_plan_ids() as $plan_id) {
            $sub = $customer->has_active_subscription($plan_id, true);

            // one an add-on lists for them (e.g. a team seat) isn't theirs to change.
            if ($sub instanceof SubscriptionEntity && $sub->get_customer_id() === (int)$customer->id) return $sub;
        }

        return false;
    }

    public static function is_free(PlanEntity $plan)
    {
        return Calculator::init($plan->get_price())->isNegativeOrZero();
    }

    /**
     * The price, with the billing period for recurring plans, e.g. "$29.00 / month".
     */
    public static function price_html(PlanEntity $plan)
    {
        if (self::is_free($plan)) {
            return apply_filters('ppress_checkout_plan_grid_price', esc_html__('Free', 'wp-user-avatar'), $plan);
        }

        $html   = wp_kses_post(ppress_display_amount($plan->get_price()));
        $period = $plan->is_recurring() ? self::period_label($plan->get_billing_frequency()) : '';

        // e.g. "seat / month" for a per-seat team plan.
        $period = apply_filters('ppress_checkout_plan_grid_period', $period, $plan);

        if ($period !== '') {
            $html .= ' <small class="ppress-plan-grid__period">/ ' . esc_html($period) . '</small>';
        }

        return apply_filters('ppress_checkout_plan_grid_price', $html, $plan);
    }

    public static function period_label($billing_frequency)
    {
        $labels = [
            SubscriptionBillingFrequency::DAILY          => __('day', 'wp-user-avatar'),
            SubscriptionBillingFrequency::WEEKLY         => __('week', 'wp-user-avatar'),
            SubscriptionBillingFrequency::MONTHLY        => __('month', 'wp-user-avatar'),
            SubscriptionBillingFrequency::QUARTERLY      => __('3 months', 'wp-user-avatar'),
            SubscriptionBillingFrequency::EVERY_6_MONTHS => __('6 months', 'wp-user-avatar'),
            SubscriptionBillingFrequency::YEARLY         => __('year', 'wp-user-avatar'),
        ];

        // a frequency added by a plugin still shows, by its own label.
        return $labels[$billing_frequency] ?? SubscriptionBillingFrequency::get_label($billing_frequency);
    }

    /**
     * Short terms under the price: one-time payment, free trial, number of payments, sign-up fee.
     */
    public static function terms(PlanEntity $plan)
    {
        $terms = [];

        if ($plan->has_free_trial()) {
            /* translators: %s: free trial length, e.g. One Week */
            $terms[] = sprintf(__('Free trial: %s', 'wp-user-avatar'), SubscriptionTrialPeriod::get_label($plan->get_free_trial()));
        }

        if ( ! $plan->is_recurring()) {
            if ( ! self::is_free($plan)) $terms[] = __('One-time payment', 'wp-user-avatar');
        } elseif ($plan->get_total_payments() > 0) {
            /* translators: %d: number of payments */
            $terms[] = sprintf(_n('%d payment', '%d payments', $plan->get_total_payments(), 'wp-user-avatar'), $plan->get_total_payments());
        }

        if ($plan->has_signup_fee()) {
            /* translators: %s: sign-up fee amount */
            $terms[] = sprintf(__('Plus a %s sign-up fee', 'wp-user-avatar'), wp_strip_all_tags(ppress_display_amount($plan->get_signup_fee())));
        }

        return apply_filters('ppress_checkout_plan_grid_terms', implode(' · ', $terms), $plan);
    }

    public static function button_label(PlanEntity $plan)
    {
        return self::is_free($plan) ? __('Get started', 'wp-user-avatar') : __('Choose plan', 'wp-user-avatar');
    }

    /**
     * Outputs the grid, or the "cart is empty" message when it's turned off or has nothing to show.
     */
    public static function render()
    {
        $mode  = self::mode();
        $items = $mode == self::SHOW_MESSAGE ? [] : self::items(get_current_user_id(), $mode);

        if (empty($items)) {
            if ($mode != self::SHOW_MESSAGE && current_user_can('manage_options')) self::admin_notice($mode);

            echo '<p>';
            printf(
                __('Your cart is currently empty. Click <a href="%s">here</a> to get started.', 'wp-user-avatar'),
                esc_url(apply_filters('ppress_membership_checkout_empty_cart_url', home_url()))
            );
            echo '</p>';

            return;
        }

        ppress_render_view('checkout/plan-grid', [
            'items'        => $items,
            'layout'       => self::layout(),
            'columns'      => 0,
            'heading'      => true,
            'checkout_url' => get_permalink(ppress_settings_by_key('checkout_page_id')),
        ]);
    }

    /**
     * [profilepress-plans group="2"], [profilepress-plans plans="8,3,1" layout="list"]: plans on any page, e.g. a
     * pricing section. With group or plans, each plan gets its own card so tiers sit side by side; without either it
     * lists every active plan like the checkout page does.
     *
     * Attributes: group (plan group ID), plans (plan IDs, in that order), layout (grid or list, default the Plans
     * Layout setting), columns (1-4 cards per row), heading (yes shows "Choose a plan" and the intro; default no).
     */
    public static function shortcode($atts)
    {
        $atts = shortcode_atts([
            'group'   => '',
            'plans'   => '',
            'layout'  => '',
            'columns' => '',
            'heading' => 'no',
        ], $atts, 'profilepress-plans');

        $group_cards = false;

        if (absint($atts['group'])) {
            $group = GroupFactory::fromId(absint($atts['group']));
            $ids   = $group->exists() ? $group->get_plan_ids() : [];
        } elseif (trim($atts['plans']) !== '') {
            $ids = explode(',', $atts['plans']);
        } else {
            $ids         = null;
            $group_cards = true;
        }

        if (is_null($ids)) {
            $plans = self::plans(self::SHOW_ALL);
        } else {
            $plans = [];
            foreach (array_unique(array_filter(array_map('absint', $ids))) as $id) {
                $plan = ppress_get_plan($id);
                // inactive plans never show, even when listed.
                if ($plan->is_active()) $plans[] = $plan;
            }
        }

        $plans = apply_filters('ppress_plans_shortcode_plans', $plans, $atts);

        // cards show a signed-in member's own plans and switch buttons.
        if (is_user_logged_in()) {
            if ( ! defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
            if ( ! headers_sent()) nocache_headers();
        }

        $items = self::items_for($plans, get_current_user_id(), $group_cards);

        if (empty($items)) {
            if ( ! current_user_can('manage_options')) return '';

            return sprintf(
                '<div class="ppress-alert ppress-warning"><p>%s</p></div>',
                esc_html__('Admin notice: [profilepress-plans] has no active plans to show. Check its group or plans attribute.', 'wp-user-avatar')
            );
        }

        $layout = in_array($atts['layout'], [self::LAYOUT_GRID, self::LAYOUT_LIST], true) ? $atts['layout'] : self::layout();

        ob_start();
        ppress_render_view('checkout/plan-grid', [
            'items'        => $items,
            'layout'       => $layout,
            'columns'      => min(4, absint($atts['columns'])),
            'heading'      => in_array(strtolower($atts['heading']), ['yes', 'true', '1'], true),
            'checkout_url' => get_permalink(ppress_settings_by_key('checkout_page_id')),
        ]);

        return ob_get_clean();
    }

    private static function admin_notice($mode)
    {
        if ($mode == self::SHOW_SELECTED) {
            $message = empty(self::selected_plan_ids()) ?
                __('Admin notice: no plans are chosen in "Plans to Show", so there\'s nothing to show here.', 'wp-user-avatar') :
                __('Admin notice: none of the plans chosen in "Plans to Show" are active.', 'wp-user-avatar');
            $url     = PPRESS_SETTINGS_SETTING_GENERAL_PAGE . '#global_pages';
            $link    = __('Choose plans', 'wp-user-avatar');
        } else {
            $message = __('Admin notice: there are no active membership plans to show here.', 'wp-user-avatar');
            $url     = add_query_arg('ppress_subp_action', 'new', PPRESS_MEMBERSHIP_SUBSCRIPTION_PLANS_SETTINGS_PAGE);
            $link    = __('Create a membership plan', 'wp-user-avatar');
        }

        printf(
            '<div class="ppress-alert ppress-warning ppress-checkout-admin-notice"><p>%s <a href="%s">%s</a></p></div>',
            esc_html($message), esc_url($url), esc_html($link)
        );
    }
}
