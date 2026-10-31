<?php

namespace ProfilePress\Core\LMS\Privacy;

use ProfilePress\Core\Base;
use ProfilePress\Core\LMS\AccessRules\AccessRules;
use ProfilePress\Core\LMS\Certificates\Certificates;
use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\Lesson;
use ProfilePress\Core\LMS\Quizzes\QuizAttempts;
use ProfilePress\Core\LMS\Repository;
use ProfilePress\Core\LMS\UserMeta;
use ProfilePress\Core\LMS\VideoProgress\VideoProgress;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Adds course enrollments, lesson progress, quiz answers and certificates to WordPress' personal data export and
 * erasure tools (Tools → Export/Erase Personal Data).
 */
class Privacy
{
    const GROUP_ENROLLMENTS = 'profilepress-course-enrollments';
    const GROUP_PROGRESS = 'profilepress-course-progress';

    const BATCH = 100;

    public function __construct()
    {
        add_filter('wp_privacy_personal_data_exporters', [$this, 'register_exporters']);
        add_filter('wp_privacy_personal_data_erasers', [$this, 'register_erasers']);
        add_action('admin_init', [$this, 'privacy_policy_content']);
    }

    public function register_exporters($exporters)
    {
        $exporters['profilepress-course-enrollments'] = [
            'exporter_friendly_name' => __('ProfilePress Course Enrollments', 'wp-user-avatar'),
            'callback'               => [$this, 'export_enrollments'],
        ];

        $exporters['profilepress-course-progress'] = [
            'exporter_friendly_name' => __('ProfilePress Course Progress', 'wp-user-avatar'),
            'callback'               => [$this, 'export_progress'],
        ];

        return $exporters;
    }

    public function register_erasers($erasers)
    {
        $erasers['profilepress-course-data'] = [
            'eraser_friendly_name' => __('ProfilePress Course Data', 'wp-user-avatar'),
            'callback'             => [$this, 'erase'],
        ];

        return $erasers;
    }

    private static function date($mysql_date)
    {
        return $mysql_date ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), strtotime($mysql_date . ' UTC')) : '';
    }

    private static function course_title($course_id)
    {
        $course = new Course($course_id);

        /* translators: %d: course ID */
        return $course->exists() ? $course->get_title() : sprintf(__('Deleted course #%d', 'wp-user-avatar'), $course_id);
    }

    public function export_enrollments($email, $page = 1)
    {
        $user = get_user_by('email', $email);

        if ( ! $user) return ['data' => [], 'done' => true];

        $items = [];

        foreach (Repository::get_user_enrollments($user->ID) as $enrollment) {

            $data = [
                ['name' => __('Course', 'wp-user-avatar'), 'value' => self::course_title($enrollment->course_id)],
                ['name' => __('Status', 'wp-user-avatar'), 'value' => $enrollment->status],
                ['name' => __('Enrollment source', 'wp-user-avatar'), 'value' => $enrollment->source],
                ['name' => __('Enrolled on', 'wp-user-avatar'), 'value' => self::date($enrollment->enrolled_at)],
                ['name' => __('Completed on', 'wp-user-avatar'), 'value' => self::date($enrollment->completed_at)],
                ['name' => __('Last activity', 'wp-user-avatar'), 'value' => self::date($enrollment->last_activity)],
            ];

            $code = UserMeta::get($user->ID, Certificates::USER_META_PREFIX . $enrollment->course_id, true);

            if ( ! empty($code)) {
                $data[] = ['name' => __('Certificate', 'wp-user-avatar'), 'value' => add_query_arg(Certificates::QUERY_VAR, $code, home_url('/'))];
            }

            $items[] = [
                'group_id'    => self::GROUP_ENROLLMENTS,
                'group_label' => __('Course Enrollments', 'wp-user-avatar'),
                'item_id'     => 'ppress-lms-enrollment-' . $enrollment->id,
                'data'        => $data,
            ];
        }

        return ['data' => $items, 'done' => true];
    }

    public function export_progress($email, $page = 1)
    {
        global $wpdb;

        $user = get_user_by('email', $email);

        if ( ! $user) return ['data' => [], 'done' => true];

        $page  = max(1, (int)$page);
        $table = Base::lms_progress_db_table();

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $table WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d",
            $user->ID, self::BATCH, ($page - 1) * self::BATCH
        ));

        $items = [];

        foreach ($rows as $row) {

            $lesson = new Lesson($row->lesson_id);

            $data = [
                ['name' => __('Course', 'wp-user-avatar'), 'value' => self::course_title($row->course_id)],
                /* translators: %d: lesson ID */
                ['name' => __('Lesson', 'wp-user-avatar'), 'value' => $lesson->exists() ? $lesson->get_title() : sprintf(__('Deleted lesson #%d', 'wp-user-avatar'), $row->lesson_id)],
                ['name' => __('Status', 'wp-user-avatar'), 'value' => $row->status],
                ['name' => __('Date', 'wp-user-avatar'), 'value' => self::date($row->completed_at)],
            ];

            if ( ! is_null($row->score)) {
                $data[] = ['name' => __('Quiz score', 'wp-user-avatar'), 'value' => round((float)$row->score, 2) . '%'];
            }

            if ( ! empty($row->data)) {
                $data[] = ['name' => __('Quiz answers', 'wp-user-avatar'), 'value' => $row->data];
            }

            $items[] = [
                'group_id'    => self::GROUP_PROGRESS,
                'group_label' => __('Course Progress', 'wp-user-avatar'),
                'item_id'     => 'ppress-lms-progress-' . $row->id,
                'data'        => $data,
            ];
        }

        return ['data' => $items, 'done' => count($rows) < self::BATCH];
    }

    public function erase($email, $page = 1)
    {
        global $wpdb;

        $user = get_user_by('email', $email);

        if ( ! $user) {
            return ['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true];
        }

        $removed = count(Repository::get_user_enrollments($user->ID)) > 0;

        $certificates = $wpdb->query($wpdb->prepare(
            "DELETE FROM $wpdb->usermeta WHERE user_id = %d AND (meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s)",
            $user->ID,
            $wpdb->esc_like(UserMeta::key(Certificates::USER_META_PREFIX)) . '%',
            $wpdb->esc_like(UserMeta::key(VideoProgress::USER_META_PREFIX)) . '%',
            $wpdb->esc_like(UserMeta::key(QuizAttempts::USER_META_PREFIX)) . '%',
            $wpdb->esc_like(UserMeta::key(AccessRules::USER_META_RENEWED_PREFIX)) . '%'
        ));

        $progress = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . Base::lms_progress_db_table() . " WHERE user_id = %d", $user->ID));

        Repository::delete_user_data($user->ID);

        clean_user_cache($user->ID);

        return [
            'items_removed'  => $removed || $certificates > 0 || $progress > 0,
            'items_retained' => false,
            'messages'       => [],
            'done'           => true,
        ];
    }

    public function privacy_policy_content()
    {
        if ( ! function_exists('wp_add_privacy_policy_content')) return;

        wp_add_privacy_policy_content(
            'ProfilePress Courses',
            wp_kses_post(wpautop(__(
                'When you take a course, we store which courses you are enrolled in, when you enrolled, which lessons you have completed, your quiz answers and scores, and when you were last active. We use this to track your progress, unlock lessons and issue certificates of completion. Certificates can be viewed by anyone with their unique link.',
                'wp-user-avatar'
            )))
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
