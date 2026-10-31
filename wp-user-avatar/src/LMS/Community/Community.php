<?php

namespace ProfilePress\Core\LMS\Community;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Student community features: course reviews and lesson Q&A.
 */
class Community
{
    public function __construct()
    {
        Reviews::get_instance();
        QA::get_instance();

        add_filter('ppress_settings_page_args', [$this, 'settings'], 25);
    }

    public function settings($args)
    {
        if ( ! isset($args['ppress_lms_settings'])) return $args;

        $args['ppress_lms_settings']['lms_reviews_heading'] = [
            'type'        => 'subheading',
            'label'       => esc_html__('Reviews', 'wp-user-avatar'),
            'description' => esc_html__('Enrolled students leave their rating and review at the bottom of the course page. Admins and the course’s instructors don’t see the form, as they can’t review courses they manage.', 'wp-user-avatar'),
        ];

        $args['ppress_lms_settings']['lms_reviews'] = [
            'type'           => 'checkbox',
            'label'          => esc_html__('Course Reviews', 'wp-user-avatar'),
            'checkbox_label' => esc_html__('Enable', 'wp-user-avatar'),
            'value'          => 'yes',
            'default_value'  => 'yes',
            'description'    => esc_html__('Enrolled students can rate and review courses. Reviews are moderated under Comments.', 'wp-user-avatar'),
        ];

        return $args;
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
