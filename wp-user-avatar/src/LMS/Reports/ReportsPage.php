<?php

namespace ProfilePress\Core\LMS\Reports;

use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\Lesson;
use ProfilePress\Core\LMS\PostTypes;
use ProfilePress\Core\LMS\Progress;
use ProfilePress\Core\LMS\Repository;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * ProfilePress → Courses → Reports.
 */
class ReportsPage
{
    // "reports" is already used by the membership dashboard's view hook.
    const VIEW = 'course-reports';

    const PER_PAGE = 50;

    public function __construct()
    {
        add_filter('ppress_lms_admin_tabs', [$this, 'add_tab']);
        add_action('ppress_admin_settings_page_' . self::VIEW, [$this, 'render']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue']);
        add_action('admin_init', [$this, 'export_csv']);
        add_action('ppress_lms_builder_student_row_actions', [$this, 'builder_student_link'], 5, 2);
    }

    public static function url($args = [])
    {
        return add_query_arg(array_merge(['view' => self::VIEW], $args), PPRESS_LMS_COURSES_SETTINGS_PAGE);
    }

    public function add_tab($tabs)
    {
        $tabs[8] = ['id' => self::VIEW, 'url' => self::url(), 'label' => esc_html__('Reports', 'wp-user-avatar')];

        ksort($tabs);

        return $tabs;
    }

    private function is_reports_page()
    {
        return ppressGET_var('page') == PPRESS_LMS_COURSES_SETTINGS_SLUG && ppressGET_var('view') == self::VIEW;
    }

    public function enqueue()
    {
        if ( ! $this->is_reports_page()) return;

        wp_enqueue_style('ppress-lms-reports', PPRESS_ASSETS_URL . '/css/admin/lms-reports.css', [], PPRESS_VERSION_NUMBER);
    }

    /**
     * Site managers see every course; instructors see the courses they can edit.
     */
    public static function can_view_reports($course_id = 0)
    {
        if (current_user_can(PostTypes::manage_capability())) return true;

        if ( ! current_user_can(PostTypes::teach_capability())) return false;

        return ! $course_id || current_user_can('edit_post', $course_id);
    }

    public function builder_student_link($user_id, $course)
    {
        if ( ! self::can_view_reports($course->get_id())) return;

        printf(
            '<a href="%s">%s</a> ',
            esc_url(self::url(['course' => $course->get_id(), 'student' => $user_id])),
            esc_html__('Progress', 'wp-user-avatar')
        );
    }

    public function render()
    {
        $course_id  = absint(ppressGET_var('course'));
        $student_id = absint(ppressGET_var('student'));

        if ( ! self::can_view_reports($course_id)) {
            printf('<div class="wrap"><div class="notice notice-error"><p>%s</p></div></div>', esc_html__('You are not allowed to view this report.', 'wp-user-avatar'));

            return;
        }

        // admin notices are moved after .wp-header-end, keep them above the report.
        echo '<div class="wrap ppress-lms-reports"><hr class="wp-header-end">';

        if ($course_id && (new Course($course_id))->exists()) {

            $course = new Course($course_id);

            // only students of the course, so a report can't be used to look up other users.
            if ($student_id && get_userdata($student_id) && Repository::get_enrollment($student_id, $course_id)) {
                $this->student_view($course, get_userdata($student_id));
            } else {
                $this->course_view($course);
            }

        } else {
            $this->overview();
        }

        echo '</div>';
    }

    private function overview()
    {
        $courses = Course::all(['publish', 'draft', 'private', 'pending']);

        $is_manager = current_user_can(PostTypes::manage_capability());

        if ( ! $is_manager) {
            $courses = array_values(array_filter($courses, function (Course $course) {
                return current_user_can('edit_post', $course->get_id());
            }));
        }

        $totals = Stats::totals($is_manager ? null : array_map(function (Course $course) {
            return $course->get_id();
        }, $courses));
        $counts = Stats::enrollment_counts();

        $rows = [];

        foreach ($courses as $course) {
            $c        = $counts[$course->get_id()] ?? ['students' => 0, 'completed' => 0, 'active' => 0];
            $rows[]   = [
                'course'     => $course,
                'students'   => $c['students'],
                'active'     => $c['active'],
                'completed'  => $c['completed'],
                'rate'       => $c['students'] > 0 ? (int)round($c['completed'] / $c['students'] * 100) : 0,
                'progress'   => Stats::average_progress($course, $c['students']),
                'quiz_score' => Stats::average_quiz_score($course->get_id()),
            ];
        }

        usort($rows, function ($a, $b) {
            return $b['students'] <=> $a['students'];
        });

        require dirname(__FILE__) . '/views/overview.php';
    }

    private function course_view(Course $course)
    {
        $counts      = Stats::enrollment_counts()[$course->get_id()] ?? ['students' => 0, 'completed' => 0, 'active' => 0];
        $completions = Stats::lesson_completions($course->get_id());
        $quizzes     = Stats::quiz_stats($course->get_id());
        $lessons     = $course->get_lessons();
        $lesson_ids  = $course->get_lesson_ids();

        $search = sanitize_text_field(ppressGET_var('student_search', ''));
        $paged  = max(1, absint(ppressGET_var('paged', 1)));
        $total  = Stats::count_course_students($course->get_id(), $search);

        $enrollments = Repository::get_course_enrollments($course->get_id(), self::PER_PAGE, ($paged - 1) * self::PER_PAGE, $search);

        $completed_by_user = Stats::completed_lessons_by_user(
            $course->get_id(),
            $lesson_ids,
            wp_list_pluck($enrollments, 'user_id')
        );

        $average_progress = Stats::average_progress($course, $counts['students'], $completions);
        $average_quiz     = Stats::average_quiz_score($course->get_id());
        $completion_rate  = $counts['students'] > 0 ? (int)round($counts['completed'] / $counts['students'] * 100) : 0;

        $export_url = wp_nonce_url(self::url(['course' => $course->get_id(), 'ppress_lms_export' => 'students']), 'ppress_lms_export_' . $course->get_id());

        require dirname(__FILE__) . '/views/course.php';
    }

    private function student_view(Course $course, \WP_User $student)
    {
        $progress   = Progress::get_course_progress($student->ID, $course);
        $rows       = Repository::get_user_course_progress($student->ID, $course->get_id());
        $enrollment = Repository::get_enrollment($student->ID, $course->get_id());
        $sections   = $course->get_public_curriculum();

        require dirname(__FILE__) . '/views/student.php';
    }

    public function export_csv()
    {
        if ( ! $this->is_reports_page() || ppressGET_var('ppress_lms_export') != 'students') return;

        $course = new Course(absint(ppressGET_var('course')));

        if ( ! $course->exists()) return;

        check_admin_referer('ppress_lms_export_' . $course->get_id());

        if ( ! self::can_view_reports($course->get_id())) {
            wp_die(esc_html__('You are not allowed to export course data.', 'wp-user-avatar'));
        }

        $lessons = $course->get_lessons();
        $quizzes = array_values(array_filter($lessons, function (Lesson $lesson) {
            return $lesson->is_quiz();
        }));

        $filename = sanitize_file_name($course->post->post_name . '-students-' . gmdate('Y-m-d') . '.csv');

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $out = fopen('php://output', 'w');

        // UTF-8 BOM so spreadsheet apps detect the encoding.
        fwrite($out, "\xEF\xBB\xBF");

        $header = [
            __('Name', 'wp-user-avatar'),
            __('Email', 'wp-user-avatar'),
            __('Enrolled', 'wp-user-avatar'),
            __('Source', 'wp-user-avatar'),
            __('Last activity', 'wp-user-avatar'),
            __('Lessons completed', 'wp-user-avatar'),
            __('Progress (%)', 'wp-user-avatar'),
            __('Completed on', 'wp-user-avatar'),
        ];

        foreach ($quizzes as $quiz) {
            /* translators: %s: quiz title */
            $header[] = sprintf(__('%s (score %%)', 'wp-user-avatar'), $quiz->get_title());
        }

        fputcsv($out, array_map([__CLASS__, 'csv_safe'], $header));

        $offset = 0;
        $batch  = 200;

        do {
            $enrollments = Repository::get_course_enrollments($course->get_id(), $batch, $offset);

            foreach ($enrollments as $enrollment) {

                $user = get_userdata($enrollment->user_id);
                if ( ! $user) continue;

                $progress = Progress::get_course_progress($user->ID, $course);
                $rows     = Repository::get_user_course_progress($user->ID, $course->get_id());

                $line = [
                    $user->display_name,
                    $user->user_email,
                    $enrollment->enrolled_at,
                    $enrollment->source,
                    $enrollment->last_activity,
                    $progress['completed'],
                    $progress['percent'],
                    $enrollment->status == Repository::STATUS_COMPLETED ? $enrollment->completed_at : '',
                ];

                foreach ($quizzes as $quiz) {
                    $line[] = isset($rows[$quiz->get_id()]) && ! is_null($rows[$quiz->get_id()]->score) ? round((float)$rows[$quiz->get_id()]->score, 1) : '';
                }

                fputcsv($out, array_map([__CLASS__, 'csv_safe'], $line));
            }

            $offset += $batch;

        } while (count($enrollments) == $batch);

        fclose($out);
        exit;
    }

    /**
     * Neutralizes spreadsheet formula injection (values starting with =, +, - or @).
     */
    public static function csv_safe($value)
    {
        $value = (string)$value;

        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($value)) {
            $value = "'" . $value;
        }

        return $value;
    }

    public static function bar($value, $max, $label)
    {
        $percent = $max > 0 ? max(0, min(100, round($value / $max * 100))) : 0;

        return sprintf(
            '<span class="plr-bar" title="%1$s"><span style="width:%2$s%%"></span></span>',
            esc_attr($label), esc_attr($percent)
        );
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
