<?php

namespace ProfilePress\Core\LMS\Bundles;

use ProfilePress\Core\LMS\Access;
use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\Frontend;
use ProfilePress\Core\Membership\Models\Plan\PlanEntity;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionBillingFrequency;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Course bundles. A bundle is a membership plan that unlocks two or more courses; buying it enrolls the student in all
 * of them through the existing plan → course link, so no extra data is stored.
 *
 * This adds a way to sell them:
 * - [profilepress-course-bundle plan="ID"], the Course Bundle block and the Elementor widget show the bundle with its
 *   courses, price, how much it saves over buying the courses one by one, and a buy button.
 * - The enroll card of each course in a bundle mentions the bundle.
 */
class Bundles
{
    const SHORTCODE = 'profilepress-course-bundle';

    public function __construct()
    {
        add_shortcode(self::SHORTCODE, [$this, 'shortcode']);
        add_action('init', [$this, 'register_block'], 21);
        add_filter('ppress_lms_blocks_editor_data', [$this, 'editor_data']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets'], 21);

        add_filter('ppress_lms_course_primary_plan', [$this, 'prefer_course_plan'], 10, 2);
    }

    /**
     * A course's price and "Enroll now" button use its cheapest plan. A bundle can be cheaper than the course on its
     * own, so prefer the course's own plans and only fall back to a bundle when the course isn't sold separately.
     */
    public function prefer_course_plan($plan, Course $course)
    {
        if ( ! $plan || ! self::is_bundle($plan)) return $plan;

        $own = array_filter($course->get_plans(), function (PlanEntity $candidate) {
            return ! self::is_bundle($candidate);
        });

        if (empty($own)) return $plan;

        usort($own, function ($a, $b) {
            return (float)$a->get_price() <=> (float)$b->get_price();
        });

        return $own[0];
    }

    /**
     * Published courses a plan unlocks.
     *
     * @return Course[]
     */
    public static function get_courses($plan_id)
    {
        $courses = [];

        foreach (Course::get_course_ids_by_plan($plan_id) as $course_id) {
            $course = new Course($course_id);
            if ($course->is_published()) $courses[] = $course;
        }

        return $courses;
    }

    public static function is_bundle(PlanEntity $plan)
    {
        return $plan->exists() && $plan->is_active() && count(self::get_courses($plan->get_id())) >= 2;
    }

    /**
     * Active plans that unlock two or more courses.
     *
     * @return PlanEntity[]
     */
    public static function get_bundles()
    {
        $plan_ids = [];

        foreach (Course::all() as $course) {
            foreach ($course->get_plan_ids() as $plan_id) {
                $plan_ids[$plan_id] = ($plan_ids[$plan_id] ?? 0) + 1;
            }
        }

        $bundles = [];

        foreach ($plan_ids as $plan_id => $count) {
            if ($count < 2) continue;
            $plan = ppress_get_plan($plan_id);
            if (self::is_bundle($plan)) $bundles[] = $plan;
        }

        return $bundles;
    }

    /**
     * Bundles that include a course.
     *
     * @return PlanEntity[]
     */
    public static function get_bundles_for_course(Course $course)
    {
        return array_values(array_filter($course->get_plans(), [__CLASS__, 'is_bundle']));
    }

    /**
     * What the bundle's courses cost when bought one by one: for each course, its cheapest active plan that unlocks
     * only that course and bills the same way as the bundle (comparing a lifetime bundle to monthly plans would mislead).
     *
     * @return float|null null when a course can't be bought on its own, so there's nothing to compare against.
     */
    public static function separate_price(PlanEntity $bundle)
    {
        $total = 0.0;

        foreach (self::get_courses($bundle->get_id()) as $course) {

            $cheapest = null;

            foreach ($course->get_plans() as $plan) {
                if ($plan->get_id() == $bundle->get_id()) continue;
                if ($plan->get_billing_frequency() != $bundle->get_billing_frequency()) continue;
                if (count(self::get_courses($plan->get_id())) !== 1) continue;

                $price    = (float)$plan->get_price();
                $cheapest = is_null($cheapest) ? $price : min($cheapest, $price);
            }

            if (is_null($cheapest)) return null;

            $total += $cheapest;
        }

        return apply_filters('ppress_lms_bundle_separate_price', $total, $bundle);
    }

    /**
     * @return array ['amount' => float, 'percent' => int] or empty when the bundle doesn't save money.
     */
    public static function savings(PlanEntity $bundle)
    {
        $separate = self::separate_price($bundle);
        $price    = (float)$bundle->get_price();

        if (is_null($separate) || $separate <= 0 || $price >= $separate) return [];

        return ['amount' => $separate - $price, 'percent' => (int)floor(($separate - $price) / $separate * 100), 'separate' => $separate];
    }

    /**
     * Whether the student already has every course in the bundle. Course managers have access to everything, so they
     * see the bundle as customers do.
     */
    public static function owns_all($user_id, PlanEntity $bundle)
    {
        if ( ! $user_id) return false;

        foreach (self::get_courses($bundle->get_id()) as $course) {
            if (Access::can_manage($user_id, $course->get_id()) || ! Access::has_course_access($user_id, $course)) return false;
        }

        return true;
    }

    public static function render($plan_id, $args = [])
    {
        // the courses' cards show the logged-in student's progress.
        if (is_user_logged_in()) Frontend::do_not_cache();

        $plan = ppress_get_plan(absint($plan_id));

        if ( ! $plan->exists() || ! $plan->is_active()) return '';

        $courses = self::get_courses($plan->get_id());

        if (empty($courses)) return '';

        Frontend::register_assets();
        wp_enqueue_style('ppress-lms');

        $user_id = get_current_user_id();

        return Frontend::render('bundle', [
            'plan'    => $plan,
            'courses' => $courses,
            'user_id' => $user_id,
            'columns' => max(1, min(4, absint($args['columns'] ?? 3))),
            'savings' => self::savings($plan),
            'owned'   => self::owns_all($user_id, $plan),
            'billing' => $plan->is_recurring() ? SubscriptionBillingFrequency::get_label($plan->get_billing_frequency()) : '',
        ]);
    }

    public function shortcode($atts)
    {
        $atts = shortcode_atts(['plan' => 0, 'id' => 0, 'columns' => 3], $atts, self::SHORTCODE);

        // "id" works too: it's what people try first.
        return self::render($atts['plan'] ?: $atts['id'], $atts);
    }

    public function enqueue_assets()
    {
        if (ppress_post_content_has_shortcode(self::SHORTCODE)) {
            Frontend::register_assets();
            wp_enqueue_style('ppress-lms');
        }
    }

    public function register_block()
    {
        if ( ! function_exists('register_block_type')) return;

        register_block_type('profilepress/course-bundle', [
            'editor_script'   => 'ppress-lms-blocks',
            'style'           => 'ppress-lms',
            'attributes'      => [
                'planId'  => ['type' => 'number', 'default' => 0],
                'columns' => ['type' => 'number', 'default' => 3],
            ],
            'render_callback' => function ($attributes) {
                $html = self::render($attributes['planId'] ?? 0, ['columns' => $attributes['columns'] ?? 3]);

                if ($html === '' && defined('REST_REQUEST') && REST_REQUEST && current_user_can('edit_posts')) {
                    return '<div class="ppress-lms ppress-lms-empty"><p>' . esc_html__('Choose a bundle: a membership plan that unlocks two or more published courses.', 'wp-user-avatar') . '</p></div>';
                }

                return $html;
            },
        ]);
    }

    public function editor_data($data)
    {
        $data['bundles'] = array_map(function (PlanEntity $plan) {
            return ['value' => $plan->get_id(), 'label' => $plan->get_name()];
        }, self::get_bundles());

        return $data;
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
