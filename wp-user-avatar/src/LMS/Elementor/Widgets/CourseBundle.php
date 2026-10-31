<?php

namespace ProfilePress\Core\LMS\Elementor\Widgets;

use Elementor\Controls_Manager;
use ProfilePress\Core\LMS\Bundles\Bundles;

if ( ! defined('ABSPATH')) {
    exit;
}

class CourseBundle extends AbstractWidget
{
    public function get_name()
    {
        return 'ppress-course-bundle';
    }

    public function get_title()
    {
        return esc_html__('Course Bundle', 'wp-user-avatar');
    }

    public function get_icon()
    {
        return 'eicon-products';
    }

    protected function register_controls()
    {
        $options = [0 => esc_html__('Choose a bundle', 'wp-user-avatar')];

        foreach (Bundles::get_bundles() as $plan) {
            $options[$plan->get_id()] = $plan->get_name();
        }

        $this->start_controls_section('content', ['label' => esc_html__('Course Bundle', 'wp-user-avatar')]);
        $this->add_control('planId', [
            'label'       => esc_html__('Bundle', 'wp-user-avatar'),
            'type'        => Controls_Manager::SELECT,
            'options'     => $options,
            'default'     => 0,
            'description' => esc_html__('A bundle is a membership plan that unlocks two or more courses.', 'wp-user-avatar'),
        ]);
        $this->add_control('columns', [
            'label'   => esc_html__('Columns', 'wp-user-avatar'),
            'type'    => Controls_Manager::NUMBER,
            'min'     => 1,
            'max'     => 4,
            'default' => 3,
        ]);
        $this->end_controls_section();
    }

    protected function render_html($settings)
    {
        return Bundles::render(absint($settings['planId'] ?? 0), ['columns' => absint($settings['columns'] ?? 3)]);
    }
}
