<?php

namespace ProfilePress\Core\LMS\Elementor\Widgets;

if ( ! defined('ABSPATH')) {
    exit;
}

class CourseProgress extends AbstractWidget
{
    public function get_name()
    {
        return 'ppress-course-progress';
    }

    public function get_title()
    {
        return esc_html__('Course Progress', 'wp-user-avatar');
    }

    public function get_icon()
    {
        return 'eicon-skill-bar';
    }

    protected function register_controls()
    {
        $this->start_controls_section('content', ['label' => esc_html__('Course Progress', 'wp-user-avatar')]);
        $this->add_course_control();
        $this->end_controls_section();
    }

    protected function render_html($settings)
    {
        return self::blocks()->render_progress([
            'courseId' => absint($settings['courseId'] ?? 0),
        ]);
    }
}
