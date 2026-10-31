<?php

namespace ProfilePress\Core\LMS\Admin;

use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\Frontend;
use ProfilePress\Core\LMS\PostTypes;

if ( ! defined('ABSPATH')) {
    exit;
}

if ( ! class_exists('WP_List_Table')) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class CourseListTable extends \WP_List_Table
{
    public function __construct()
    {
        parent::__construct([
            'singular' => 'ppress-course',
            'plural'   => 'ppress-courses',
            'ajax'     => false
        ]);
    }

    public function no_items()
    {
        printf(
            '%s <a href="%s">%s</a>',
            esc_html__('No courses found.', 'wp-user-avatar'),
            esc_url(CoursesPage::new_course_url()),
            esc_html__('Create your first course', 'wp-user-avatar')
        );
    }

    public function get_columns()
    {
        return [
            'title'    => esc_html__('Course', 'wp-user-avatar'),
            'lessons'  => esc_html__('Lessons', 'wp-user-avatar'),
            'students' => esc_html__('Students', 'wp-user-avatar'),
            'access'   => esc_html__('Access', 'wp-user-avatar'),
            'status'   => esc_html__('Status', 'wp-user-avatar'),
            'date'     => esc_html__('Last Modified', 'wp-user-avatar'),
        ];
    }

    protected function get_views()
    {
        $counts  = apply_filters('ppress_lms_course_list_counts', wp_count_posts(PostTypes::COURSE));
        $current = ppressGET_var('post_status', 'all', true);

        $statuses = [
            'all'     => [esc_html__('All', 'wp-user-avatar'), (int)$counts->publish + (int)$counts->draft + (int)$counts->private + (int)$counts->pending + (int)$counts->future],
            'publish' => [esc_html__('Published', 'wp-user-avatar'), (int)$counts->publish],
            'pending' => [esc_html__('Pending review', 'wp-user-avatar'), (int)$counts->pending],
            'draft'   => [esc_html__('Draft', 'wp-user-avatar'), (int)$counts->draft],
            'trash'   => [esc_html__('Trash', 'wp-user-avatar'), (int)$counts->trash],
        ];

        $views = [];

        foreach ($statuses as $status => $data) {
            if ($status != 'all' && $data[1] < 1) continue;
            $url            = $status == 'all' ? PPRESS_LMS_COURSES_SETTINGS_PAGE : add_query_arg('post_status', $status, PPRESS_LMS_COURSES_SETTINGS_PAGE);
            $views[$status] = sprintf(
                '<a href="%s"%s>%s <span class="count">(%d)</span></a>',
                esc_url($url), $current == $status ? ' class="current"' : '', esc_html($data[0]), $data[1]
            );
        }

        return $views;
    }

    public function prepare_items()
    {
        $per_page = $this->get_items_per_page('ppress_courses_per_page', 20);
        $status   = ppressGET_var('post_status', 'all', true);

        $query = new \WP_Query(apply_filters('ppress_lms_course_list_query_args', [
            'post_type'      => PostTypes::COURSE,
            'post_status'    => $status == 'all' ? ['publish', 'draft', 'private', 'pending', 'future'] : sanitize_key($status),
            'posts_per_page' => $per_page,
            'paged'          => $this->get_pagenum(),
            's'              => sanitize_text_field(ppressGET_var('s', '')),
            'orderby'        => 'modified',
            'order'          => 'DESC',
        ]));

        $this->items = array_map(function ($post) {
            return new Course($post);
        }, $query->posts);

        $this->_column_headers = [$this->get_columns(), [], []];

        $this->set_pagination_args([
            'total_items' => $query->found_posts,
            'per_page'    => $per_page
        ]);
    }

    public function column_title(Course $course)
    {
        $thumb = $course->get_thumbnail_url('thumbnail');

        $actions = [];

        if ($course->post->post_status == 'trash') {
            $actions['untrash'] = sprintf('<a href="%s">%s</a>', esc_url(wp_nonce_url(admin_url(sprintf('post.php?post=%d&action=untrash', $course->get_id())), 'untrash-post_' . $course->get_id())), esc_html__('Restore', 'wp-user-avatar'));
            $actions['delete']  = sprintf('<a class="submitdelete" href="%s">%s</a>', esc_url(get_delete_post_link($course->get_id(), '', true)), esc_html__('Delete Permanently', 'wp-user-avatar'));
        } else {
            $actions['edit']  = sprintf('<a href="%s">%s</a>', esc_url($course->get_builder_url()), esc_html__('Edit', 'wp-user-avatar'));
            $actions['view']  = sprintf('<a href="%s" target="_blank">%s</a>', esc_url($course->get_permalink()), $course->is_published() ? esc_html__('View', 'wp-user-avatar') : esc_html__('Preview', 'wp-user-avatar'));
            if (current_user_can('delete_post', $course->get_id())) {
                $actions['trash'] = sprintf('<a class="submitdelete" href="%s">%s</a>', esc_url(get_delete_post_link($course->get_id())), esc_html__('Trash', 'wp-user-avatar'));
            }
            $actions = apply_filters('ppress_lms_course_row_actions', $actions, $course);
        }

        $title = $course->post->post_status == 'trash' ? esc_html($course->get_title()) : sprintf('<a class="row-title" href="%s">%s</a>', esc_url($course->get_builder_url()), esc_html($course->get_title()));

        return sprintf(
            '<div class="ppress-lms-list-course">%s<div><strong>%s</strong>%s%s</div></div>',
            $thumb ? sprintf('<img src="%s" alt="">', esc_url($thumb)) : '<span class="ppress-lms-list-thumb">' . Frontend::icon('book', 20) . '</span>',
            $title,
            $course->get_subtitle() ? '<p class="description">' . esc_html($course->get_subtitle()) . '</p>' : '',
            $this->row_actions($actions)
        );
    }

    public function column_lessons(Course $course)
    {
        return esc_html($course->get_lesson_count());
    }

    public function column_students(Course $course)
    {
        return sprintf(
            '<a href="%s">%d</a>',
            esc_url(add_query_arg('tab', 'students', $course->get_builder_url())),
            $course->get_student_count()
        );
    }

    public function column_access(Course $course)
    {
        switch ($course->get_access_type()) {
            case Course::ACCESS_FREE:
                return esc_html__('Free (open to everyone)', 'wp-user-avatar');
            case Course::ACCESS_REGISTERED:
                return esc_html__('Free (registered users)', 'wp-user-avatar');
        }

        $plans = $course->get_plans();

        if (empty($plans)) {
            return '<span class="ppress-lms-warning">' . esc_html__('Paid — no plan attached', 'wp-user-avatar') . '</span>';
        }

        $can_edit_plans = current_user_can('manage_options');

        return implode('<br>', array_map(function ($plan) use ($can_edit_plans) {
            $name = $can_edit_plans ? sprintf('<a href="%s">%s</a>', esc_url($plan->get_edit_plan_url()), esc_html($plan->get_name())) : esc_html($plan->get_name());

            return $name . ' &mdash; ' . wp_kses_post(ppress_display_amount($plan->get_price()));
        }, $plans));
    }

    public function column_status(Course $course)
    {
        $statuses = get_post_statuses();
        $status   = $course->post->post_status;
        $label    = $statuses[$status] ?? ucfirst($status);

        return sprintf('<span class="ppress-lms-status ppress-lms-status-%s">%s</span>', esc_attr($status), esc_html($label));
    }

    public function column_date(Course $course)
    {
        return esc_html(get_the_modified_date('', $course->post));
    }
}
