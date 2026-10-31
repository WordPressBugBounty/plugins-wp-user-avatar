<?php

namespace ProfilePress\Core\LMS\Elementor\Widgets;

use Elementor\Controls_Manager;

if ( ! defined('ABSPATH')) {
    exit;
}

class CourseEnroll extends AbstractWidget
{
    public function get_name()
    {
        return 'ppress-course-enroll';
    }

    public function get_title()
    {
        return esc_html__('Course Enroll', 'wp-user-avatar');
    }

    public function get_icon()
    {
        return 'eicon-button';
    }

    protected function register_controls()
    {
        $this->start_controls_section('content', ['label' => esc_html__('Course Enroll', 'wp-user-avatar')]);
        $this->add_course_control();
        $this->add_control('showImage', [
            'label'        => esc_html__('Show course image', 'wp-user-avatar'),
            'type'         => Controls_Manager::SWITCHER,
            'return_value' => 'yes',
            'default'      => 'yes',
        ]);
        $this->end_controls_section();
    }

    protected function render_html($settings)
    {
        return self::blocks()->render_enroll([
            'courseId'  => absint($settings['courseId'] ?? 0),
            'showImage' => ($settings['showImage'] ?? '') === 'yes',
        ]);
    }
}
