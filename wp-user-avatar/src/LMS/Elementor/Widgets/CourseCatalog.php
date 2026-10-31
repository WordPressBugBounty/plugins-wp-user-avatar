<?php

namespace ProfilePress\Core\LMS\Elementor\Widgets;

use Elementor\Controls_Manager;
use ProfilePress\Core\LMS\PostTypes;

if ( ! defined('ABSPATH')) {
    exit;
}

class CourseCatalog extends AbstractWidget
{
    public function get_name()
    {
        return 'ppress-course-catalog';
    }

    public function get_title()
    {
        return esc_html__('Course Catalog', 'wp-user-avatar');
    }

    public function get_icon()
    {
        return 'eicon-gallery-grid';
    }

    protected function register_controls()
    {
        $this->start_controls_section('content', ['label' => esc_html__('Catalog', 'wp-user-avatar')]);

        $categories = ['' => esc_html__('All categories', 'wp-user-avatar')];
        foreach ((array)get_terms(['taxonomy' => PostTypes::COURSE_CATEGORY, 'hide_empty' => false]) as $term) {
            if ($term instanceof \WP_Term) $categories[$term->slug] = $term->name;
        }

        $this->add_control('columns', ['label' => esc_html__('Columns', 'wp-user-avatar'), 'type' => Controls_Manager::NUMBER, 'min' => 1, 'max' => 4, 'default' => 3]);
        $this->add_control('limit', ['label' => esc_html__('Courses per page', 'wp-user-avatar'), 'type' => Controls_Manager::NUMBER, 'min' => 1, 'max' => 48, 'default' => 12]);
        $this->add_control('category', ['label' => esc_html__('Category', 'wp-user-avatar'), 'type' => Controls_Manager::SELECT, 'options' => $categories, 'default' => '']);
        $this->add_control('orderby', [
            'label'   => esc_html__('Order by', 'wp-user-avatar'),
            'type'    => Controls_Manager::SELECT,
            'options' => [
                'date'       => esc_html__('Newest first', 'wp-user-avatar'),
                'title'      => esc_html__('Title', 'wp-user-avatar'),
                'modified'   => esc_html__('Recently updated', 'wp-user-avatar'),
                'menu_order' => esc_html__('Custom order', 'wp-user-avatar'),
            ],
            'default' => 'date',
        ]);
        $this->add_control('showFilters', [
            'label'        => esc_html__('Show search and filters', 'wp-user-avatar'),
            'type'         => Controls_Manager::SWITCHER,
            'return_value' => 'yes',
            'default'      => 'yes',
        ]);

        $this->end_controls_section();
    }

    protected function render_html($settings)
    {
        return self::blocks()->render_catalog([
            'columns'     => absint($settings['columns'] ?? 3),
            'limit'       => absint($settings['limit'] ?? 12),
            'category'    => (string)($settings['category'] ?? ''),
            'orderby'     => (string)($settings['orderby'] ?? 'date'),
            'showFilters' => ($settings['showFilters'] ?? '') === 'yes',
        ]);
    }
}
