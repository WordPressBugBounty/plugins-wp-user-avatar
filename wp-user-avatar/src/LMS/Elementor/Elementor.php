<?php

namespace ProfilePress\Core\LMS\Elementor;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Elementor widgets for courses, matching the Gutenberg blocks: Course Catalog, My Courses, Course Enroll,
 * Course Progress and Course Outline. They render with the blocks' server-side renderers, so both always look and
 * behave the same.
 *
 * The widget classes extend Elementor's Widget_Base, so they're only loaded once Elementor registers its widgets.
 */
class Elementor
{
    const CATEGORY = 'profilepress-courses';

    public function __construct()
    {
        add_action('elementor/elements/categories_registered', [$this, 'category']);
        add_action('elementor/widgets/register', [$this, 'register_widgets']);
    }

    /**
     * @return string[] widget class names.
     */
    public static function widgets()
    {
        return apply_filters('ppress_lms_elementor_widgets', [
            Widgets\CourseCatalog::class,
            Widgets\MyCourses::class,
            Widgets\CourseEnroll::class,
            Widgets\CourseProgress::class,
            Widgets\CourseOutline::class,
            Widgets\CourseBundle::class,
        ]);
    }

    public function category($elements_manager)
    {
        $elements_manager->add_category(self::CATEGORY, [
            'title' => esc_html__('ProfilePress Courses', 'wp-user-avatar'),
            'icon'  => 'eicon-library-open',
        ]);
    }

    public function register_widgets($widgets_manager)
    {
        foreach (self::widgets() as $class) {
            $widgets_manager->register(new $class());
        }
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
