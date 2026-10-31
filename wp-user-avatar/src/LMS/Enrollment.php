<?php

namespace ProfilePress\Core\LMS;

use ProfilePress\Core\Membership\Models\Order\OrderEntity;
use ProfilePress\Core\Membership\Models\Order\OrderFactory;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionEntity;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Enrolls customers in the courses attached to the plan they purchased.
 *
 * Access to paid courses is always computed from the customer's active subscriptions, so when a subscription ends,
 * course access ends with it. The enrollment record is kept so progress is restored when the customer resubscribes.
 */
class Enrollment
{
    public function __construct()
    {
        add_action('ppress_order_completed', [$this, 'on_order_sub_success']);
        add_action('ppress_subscription_activated', [$this, 'on_order_sub_success']);
        add_action('ppress_subscription_enabled_trial', [$this, 'on_order_sub_success']);

        add_action('deleted_user', [$this, 'on_user_deleted']);

        // the payment success page (and the order in My Account) links to the courses the purchase unlocked.
        add_action('ppress_myaccount_view_order_before_order_details_table', [$this, 'order_courses'], 10, 2);

        add_filter('ppress_admin_membership_plan_metabox_settings', [$this, 'plan_edit_screen']);
    }

    /**
     * @param OrderEntity|SubscriptionEntity $order_or_sub
     */
    public function on_order_sub_success($order_or_sub)
    {
        if ($order_or_sub instanceof SubscriptionEntity) {
            $order = OrderFactory::fromId($order_or_sub->get_parent_order_id());
        } else {
            $order = $order_or_sub;
        }

        if ( ! $order instanceof OrderEntity || ! $order->exists()) return;

        $user_id = $order->get_customer()->get_user_id();

        if ( ! $user_id) return;

        foreach (Course::get_course_ids_by_plan($order->plan_id) as $course_id) {
            // drafts (e.g. a duplicated course) aren't open to students yet; plan holders are enrolled when they
            // first open a lesson once it's published.
            if ( ! (new Course($course_id))->is_published()) continue;

            Repository::enroll($user_id, $course_id, Repository::SOURCE_PLAN);
        }
    }

    /**
     * @param OrderEntity $order
     * @param int $customer_id the viewer's customer ID
     */
    public function order_courses($order, $customer_id)
    {
        $user_id = get_current_user_id();

        if ( ! $user_id || ! $order instanceof OrderEntity || (int)$order->customer_id !== (int)$customer_id || ! $order->is_completed()) return;

        $courses = [];

        foreach (Course::get_course_ids_by_plan($order->plan_id) as $course_id) {
            $course = new Course($course_id);
            if ($course->is_published() && Access::has_course_access($user_id, $course)) $courses[] = $course;
        }

        if (empty($courses)) return;

        Frontend::register_assets();
        wp_enqueue_style('ppress-lms');

        echo Frontend::render('order-courses', ['courses' => $courses, 'user_id' => $user_id]);
    }

    public function on_user_deleted($user_id)
    {
        Repository::delete_user_data($user_id);
    }

    /**
     * Shows which courses the plan grants access to on the plan edit screen.
     */
    public function plan_edit_screen($settings)
    {
        $plan_id = absint(ppressGET_var('id'));

        $content = '<p>' . esc_html__('Courses are attached to plans from the course builder, under "Pricing & Access".', 'wp-user-avatar') . '</p>';

        $course_ids = $plan_id > 0 ? Course::get_course_ids_by_plan($plan_id) : [];

        if ( ! empty($course_ids)) {
            $content .= '<ul style="list-style:disc;padding-left:20px">';
            foreach ($course_ids as $course_id) {
                $course  = new Course($course_id);
                $content .= sprintf('<li><a href="%s">%s</a></li>', esc_url($course->get_builder_url()), esc_html($course->get_title()));
            }
            $content .= '</ul>';

            // a plan with two or more courses is a bundle, which can be shown on any page.
            if (count(Bundles\Bundles::get_courses($plan_id)) >= 2) {
                $content .= sprintf(
                    '<p>%s <code>[%s plan="%d"]</code></p>',
                    esc_html__('To show these courses with the plan\'s price and a buy button on a page, add the Course Bundle block or this shortcode:', 'wp-user-avatar'),
                    esc_html(Bundles\Bundles::SHORTCODE),
                    $plan_id
                );
            }
        } else {
            $content .= '<p><em>' . esc_html__('This plan does not grant access to any course yet.', 'wp-user-avatar') . '</em></p>';
        }

        $content .= sprintf('<p><a class="button" href="%s">%s</a></p>', esc_url(PPRESS_LMS_COURSES_SETTINGS_PAGE), esc_html__('Manage Courses', 'wp-user-avatar'));

        $settings['ppress_lms'] = [
            'tab_title' => esc_html__('Courses', 'wp-user-avatar'),
            [
                'id'      => 'ppress_lms_courses_info',
                'type'    => 'custom',
                'label'   => esc_html__('Courses', 'wp-user-avatar'),
                'content' => $content,
            ]
        ];

        return $settings;
    }

    /**
     * @return self
     */
    public static function get_instance()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new self();
        }

        return $instance;
    }
}
