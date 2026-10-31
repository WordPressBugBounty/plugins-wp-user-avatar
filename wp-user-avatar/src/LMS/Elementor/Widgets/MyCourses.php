<?php

namespace ProfilePress\Core\LMS\Elementor\Widgets;

use Elementor\Controls_Manager;

if ( ! defined('ABSPATH')) {
    exit;
}

class MyCourses extends AbstractWidget
{
    public function get_name()
    {
        return 'ppress-my-courses';
    }

    public function get_title()
    {
        return esc_html__('My Courses', 'wp-user-avatar');
    }

    public function get_icon()
    {
        return 'eicon-person';
    }

    protected function register_controls()
    {
        $this->start_controls_section('content', ['label' => esc_html__('My Courses', 'wp-user-avatar')]);
        $this->add_control('columns', ['label' => esc_html__('Columns', 'wp-user-avatar'), 'type' => Controls_Manager::NUMBER, 'min' => 1, 'max' => 4, 'default' => 3]);
        $this->end_controls_section();
    }

    protected function render_html($settings)
    {
        return self::blocks()->render_my_courses(['columns' => absint($settings['columns'] ?? 3)]);
    }
}
