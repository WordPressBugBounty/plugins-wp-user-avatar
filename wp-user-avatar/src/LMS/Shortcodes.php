<?php

namespace ProfilePress\Core\LMS;

use ProfilePress\Core\LMS\Catalog\Catalog;

if ( ! defined('ABSPATH')) {
    exit;
}

class Shortcodes
{
    public function __construct()
    {
        add_shortcode('profilepress-courses', [$this, 'courses']);
        add_shortcode('profilepress-my-courses', [$this, 'my_courses']);
    }

    /**
     * [profilepress-courses category="slug" limit="12" columns="3" ids="1,2" filters="yes"]
     *
     * limit is the number of courses per page; the catalog paginates when there are more. filters="no" hides the
     * search, category, level and sort controls.
     */
    public function courses($atts)
    {
        $atts = shortcode_atts([
            'category' => '',
            'limit'    => -1,
            'columns'  => 3,
            'ids'      => '',
            'orderby'  => 'date',
            'order'    => 'DESC',
            'filters'  => 'yes',
        ], $atts, 'profilepress-courses');

        // a hand-picked list of courses isn't a catalog to search.
        if ( ! empty($atts['ids'])) $atts['filters'] = 'no';

        Frontend::register_assets();
        wp_enqueue_style('ppress-lms');

        // cards show each logged-in student's own progress and buttons.
        if (is_user_logged_in()) Frontend::do_not_cache();

        return Catalog::render($atts);
    }

    /**
     * [profilepress-my-courses columns="3"]
     */
    public function my_courses($atts)
    {
        $atts = shortcode_atts(['columns' => 3], $atts, 'profilepress-my-courses');

        if (is_user_logged_in()) Frontend::do_not_cache();

        if ( ! is_user_logged_in()) {
            return sprintf(
                '<p class="ppress-lms-muted">%s</p>',
                sprintf(
                    esc_html__('Please %ssign in%s to see your courses.', 'wp-user-avatar'),
                    '<a href="' . esc_url(ppress_login_url(get_permalink())) . '">', '</a>'
                )
            );
        }

        Frontend::register_assets();
        wp_enqueue_style('ppress-lms');

        return Frontend::render('my-courses', [
            'user_id' => get_current_user_id(),
            'columns' => max(1, min(4, absint($atts['columns'])))
        ]);
    }

    /**
     * Courses the user is enrolled in or has access to through their active plans.
     *
     * @return Course[]
     */
    public static function get_user_courses($user_id)
    {
        $courses = [];

        foreach (Repository::get_user_enrollments($user_id) as $enrollment) {
            $course = new Course($enrollment->course_id);
            if ($course->exists() && $course->is_published()) {
                $courses[$course->get_id()] = $course;
            }
        }

        foreach (Access::get_user_active_plan_ids($user_id) as $plan_id) {
            foreach (Course::get_course_ids_by_plan($plan_id) as $course_id) {
                if (isset($courses[$course_id])) continue;
                $course = new Course($course_id);
                if ($course->is_published()) {
                    $courses[$course_id] = $course;
                }
            }
        }

        return array_values($courses);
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
