<?php

namespace ProfilePress\Core\ContentProtection\Frontend;


use ProfilePress\Core\ContentProtection\ContentConditions;
use ProfilePress\Core\Membership\Models\Customer\CustomerFactory;

class Checker
{
    /**
     * @param string $who_can_access
     * @param array $roles
     * @param array $wp_users
     * @param array $membership_plans
     * @param array $rule the full protection rule being checked. Passed on to the ppress_content_protection_is_blocked filter.
     * @param string $context where the check is done: content, redirect or search.
     *
     * @return bool
     */
    public static function is_blocked($who_can_access = 'everyone', $roles = [], $wp_users = [], $membership_plans = [], $rule = [], $context = '')
    {
        $function_args = func_get_args();

        if ('login' == $who_can_access) {

            if ( ! is_user_logged_in()) return self::fr(true, ...$function_args);

            /**
             * Access granted by criteria other modules add to rules, e.g. students of selected courses.
             * Return null when the rule doesn't use such criteria, true to grant access and false otherwise.
             */
            $extra_access = apply_filters('ppress_content_protection_extra_access', null, $rule, get_current_user_id());

            if (true === $extra_access) return self::fr(false, ...$function_args);

            if ( ! empty($membership_plans)) {

                $customer = CustomerFactory::fromUserId(get_current_user_id());

                $membership_plans = array_map('absint', $membership_plans);

                foreach ($membership_plans as $plan_id) {
                    if ($customer->has_active_subscription($plan_id)) return self::fr(false, ...$function_args);
                }
            }

            if ( ! empty($roles)) {

                $user = wp_get_current_user();

                $user_roles = $user->roles;

                if (is_array($roles) && in_array('administrator', $roles, true) && is_super_admin($user->ID)) {
                    return self::fr(false, ...$function_args);
                }

                if ( ! empty(array_intersect($roles, $user_roles))) return self::fr(false, ...$function_args);
            }

            if ( ! empty($wp_users)) {

                $users = array_map('absint', $wp_users);

                if (in_array(get_current_user_id(), $users)) return self::fr(false, ...$function_args);
            }

            if (empty($roles) && empty($wp_users) && empty($membership_plans) && is_null($extra_access)) return self::fr(false, ...$function_args);

            // returning true to make users and user role combined rule OR instead of AND
            return self::fr(true, ...$function_args);
        }

        if ('logout' == $who_can_access) {

            if (is_user_logged_in()) return self::fr(true, ...$function_args);
        }

        return self::fr(false, ...$function_args);
    }

    /**
     * @param $protection_rule
     * @param bool $is_redirect set to true if this is a redirect check and not post content check.
     * @param bool $is_new True if using the new reversed logic where OR comes AND and AND beocomes OR
     *
     * @return bool
     */
    public static function content_match($protection_rule, $is_redirect = false, $is_new = false)
    {
        if (empty($protection_rule)) return false;

        $content_match = false;

        if ($is_new) {

            // All Groups Must Return True. Break if any is false
            foreach ($protection_rule as $group => $conditions) {

                $group_check_bucket = [];
                // At least one group condition must be true. Break this loop if any condition is true.
                foreach ($conditions as $condition) {

                    $match = self::check_condition($condition['condition'], ppress_var($condition, 'value', []), $is_redirect);

                    $group_check_bucket[] = $match ? 'true' : 'false';
                }

                if ( ! in_array('false', $group_check_bucket)) {
                    $content_match = true;
                    break;
                }
            }

        } else {

            // All Groups Must Return True. Break if any is false
            foreach ($protection_rule as $group => $conditions) {

                // Groups are false until a condition proves true.
                $group_check = false;

                // At least one group condition must be true. Break this loop if any condition is true.
                foreach ($conditions as $condition) {

                    $match = self::check_condition($condition['condition'], ppress_var($condition, 'value', []), $is_redirect);

                    // If any condition passes, set $group_check true and break.
                    if ($match) {
                        $group_check = true;
                        break;
                    }
                }

                // If any group of conditions doesn't pass, not loadable.
                if ( ! $group_check) {
                    $content_match = false;
                    break;
                } else {
                    $content_match = true;
                }
            }
        }

        return $content_match;
    }

    public static function check_condition($condition_id, $rule_saved_value, $is_redirect = false)
    {
        $condition = ContentConditions::get_instance()->get_condition($condition_id);

        if ( ! $condition) return false;

        $callback = function () use ($condition, $condition_id, $rule_saved_value, $is_redirect) {
            return call_user_func($condition['callback'], $condition_id, $rule_saved_value, $is_redirect);
        };

        // redirects are about the request, so their conditions always read it.
        if (true === $is_redirect) return $callback();

        return PostQueryContext::run_condition($condition, $callback, $rule_saved_value);
    }

    public static function fr($response, ...$filter_args)
    {
        return apply_filters('ppress_content_protection_is_blocked', $response, ...$filter_args);
    }
}