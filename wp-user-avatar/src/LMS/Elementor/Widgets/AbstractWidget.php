<?php

namespace ProfilePress\Core\LMS\Elementor\Widgets;

use Elementor\Controls_Manager;
use Elementor\Widget_Base;
use ProfilePress\Core\LMS\Blocks\Blocks;
use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\Elementor\Elementor;
use ProfilePress\Core\LMS\Frontend;

if ( ! defined('ABSPATH')) {
    exit;
}

abstract class AbstractWidget extends Widget_Base
{
    /**
     * HTML from the matching block's renderer.
     *
     * @param array $settings the widget's settings.
     *
     * @return string
     */
    abstract protected function render_html($settings);

    /**
     * Shown in the Elementor editor when the widget has nothing to display, e.g. no course selected.
     */
    protected function placeholder()
    {
        return esc_html__('Select a course in the widget settings.', 'wp-user-avatar');
    }

    public function get_categories()
    {
        return [Elementor::CATEGORY];
    }

    public function get_keywords()
    {
        return ['course', 'courses', 'lms', 'profilepress'];
    }

    public function get_style_depends()
    {
        return ['ppress-lms'];
    }

    public function get_script_depends()
    {
        return ['ppress-lms'];
    }

    protected static function blocks()
    {
        Frontend::register_assets();

        return Blocks::get_instance();
    }

    protected function add_course_control()
    {
        $options = [0 => esc_html__('Current course (on course pages)', 'wp-user-avatar')];

        foreach (Course::all(['publish', 'draft', 'private']) as $course) {
            // unpublished courses only for the people who can edit them.
            if ( ! $course->is_published() && ! current_user_can('edit_post', $course->get_id())) continue;
            $options[$course->get_id()] = $course->get_title() . ($course->is_published() ? '' : ' (' . $course->post->post_status . ')');
        }

        $this->add_control('courseId', [
            'label'   => esc_html__('Course', 'wp-user-avatar'),
            'type'    => Controls_Manager::SELECT,
            'options' => $options,
            'default' => 0,
        ]);
    }

    protected static function is_edit_mode()
    {
        return class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance->editor) && \Elementor\Plugin::$instance->editor->is_edit_mode();
    }

    protected function render()
    {
        $html = $this->render_html($this->get_settings_for_display());

        if ($html === '' && self::is_edit_mode()) {
            $html = '<div class="ppress-lms ppress-lms-empty"><p>' . $this->placeholder() . '</p></div>';
        }

        echo $html;
    }
}
