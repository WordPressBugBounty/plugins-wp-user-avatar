<?php

namespace ProfilePress\Core\LMS;

use ProfilePress\Core\LMS\Admin\CoursesPage;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Bootstraps the ProfilePress course builder (LMS).
 *
 * Courses and lessons are custom post types. A course's curriculum (sections and the ordering of lessons) is stored on the
 * course, access to paid courses is granted by active subscriptions to the membership plans attached to the course,
 * and per-user enrollment and lesson progress live in custom tables.
 */
class Init
{
    public function __construct()
    {
        PostTypes::get_instance();
        Enrollment::get_instance();
        Ajax::get_instance();
        Frontend::get_instance();
        Shortcodes::get_instance();
        Settings::get_instance();

        Certificates\Certificates::get_instance();
        Emails\CourseEmails::get_instance();
        Privacy\Privacy::get_instance();
        VideoProgress\VideoProgress::get_instance();
        Quizzes\QuizAttempts::get_instance();
        Blocks\Blocks::get_instance();
        AccessRules\AccessRules::get_instance();
        ContentProtection\ContentProtection::get_instance();
        Downloads\Downloads::get_instance();
        CourseTools\CourseTools::get_instance();
        Catalog\Catalog::get_instance();
        Community\Community::get_instance();
        Elementor\Elementor::get_instance();
        Bundles\Bundles::get_instance();

        if (is_admin()) {
            CoursesPage::get_instance();
            Reports\ReportsPage::get_instance();
            Admin\IntroNotice::get_instance();
        }

        do_action('ppress_lms_loaded');
    }

    /**
     * With courses off, lesson Q&A (comments on paid lessons) would show in comment feeds, the Latest Comments block and
     * the Recent Comments widget, since none of the guards in Frontend are loaded. Keep them out on the front end, except
     * for moderators.
     */
    public static function hide_lesson_comments()
    {
        $exclude = function () {
            global $wpdb;

            return $wpdb->prepare(" AND $wpdb->comments.comment_post_ID NOT IN (SELECT ID FROM $wpdb->posts WHERE post_type = %s)", PostTypes::LESSON);
        };

        add_filter('comment_feed_where', function ($where) use ($exclude) {
            return $where . $exclude();
        });

        add_filter('comments_clauses', function ($clauses) use ($exclude) {
            // moderators keep seeing them, e.g. on the comment screens and in the REST API; nobody else does, the
            // Dashboard's Activity widget included.
            if ( ! current_user_can('moderate_comments')) {
                $clauses['where'] = trim($clauses['where']) === '' ? substr($exclude(), 5) : $clauses['where'] . $exclude();
            }

            return $clauses;
        });
    }

    public static function is_enabled()
    {
        return apply_filters('ppress_lms_enabled', ! Settings::is_disabled());
    }

    /**
     * @return self|void
     */
    public static function get_instance()
    {
        if ( ! self::is_enabled()) {
            static $disabled_settings = false;
            if ( ! $disabled_settings) {
                $disabled_settings = true;
                Settings::register_disabled_settings();
                self::hide_lesson_comments();
                ContentProtection\ContentProtection::close_course_rules_while_off();
            }

            return;
        }

        static $instance = null;

        if (is_null($instance)) {
            $instance = new self();
        }

        return $instance;
    }
}
