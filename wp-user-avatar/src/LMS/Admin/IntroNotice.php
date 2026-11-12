<?php

namespace ProfilePress\Core\LMS\Admin;

use ProfilePress\Core\LMS\PostTypes;
use ProfilePressVendor\PAnD;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Introduces courses to admins who haven't tried them: a dismissible notice on the Dashboard, the Plugins screen and
 * ProfilePress's admin pages, until the site has a course or the notice is dismissed.
 */
class IntroNotice
{
    // PAnD reads the part after the last "-" as how long a dismissal lasts.
    const DISMISS_KEY = 'ppress-courses-intro-notice-forever';

    const DOCS_URL = 'https://profilepress.com/article/lms-getting-started/?utm_source=liteplugin&utm_medium=admin-notice&utm_campaign=courses-intro';

    public function __construct()
    {
        add_action('ppress_admin_notices', [$this, 'notice']);
    }

    public static function should_show()
    {
        if ( ! current_user_can('manage_options')) return false;

        // fresh installs already have courses from day one; the announcement is for sites that upgraded.
        if ('true' === get_option('ppress_skip_courses_intro_notice')) return false;

        if (class_exists(PAnD::class) && ! PAnD::is_admin_notice_active(self::DISMISS_KEY)) return false;

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ( ! $screen) return false;

        // the Courses page itself needs no introduction.
        if (false !== strpos($screen->id, PPRESS_LMS_COURSES_SETTINGS_SLUG)) return false;

        if ( ! in_array($screen->id, ['dashboard', 'plugins'], true) && false === strpos($screen->id, 'ppress-')) return false;

        // a course, even a draft, means they've found it.
        $counts = (array)wp_count_posts(PostTypes::COURSE);
        unset($counts['auto-draft'], $counts['trash']);
        if (array_sum($counts) > 0) return false;

        return apply_filters('ppress_lms_show_intro_notice', true);
    }

    public function notice()
    {
        if ( ! self::should_show()) return;

        printf('<div data-dismissible="%s" class="notice notice-info is-dismissible ppress-courses-intro-notice">', esc_attr(self::DISMISS_KEY));
        printf(
            '<p style="font-size:14px;margin-bottom:4px"><span class="dashicons dashicons-welcome-learn-more" style="color:#2271b1;margin-right:4px" aria-hidden="true"></span><strong>%s</strong></p>',
            esc_html__('New in ProfilePress: create and sell online courses', 'wp-user-avatar')
        );
        printf(
            '<p>%s</p>',
            esc_html__('Build courses with video, text and quiz lessons, award certificates and track each student\'s progress. Sell them with your membership plans or give them away free. Courses are included in ProfilePress, so there\'s nothing extra to install.', 'wp-user-avatar')
        );
        printf(
            '<p><a href="%s" class="button button-primary">%s</a> <a href="%s" class="button" target="_blank" rel="noopener">%s</a></p>',
            esc_url(CoursesPage::new_course_url()),
            esc_html__('Create your first course', 'wp-user-avatar'),
            esc_url(self::DOCS_URL),
            esc_html__('Learn more', 'wp-user-avatar')
        );
        echo '</div>';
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
