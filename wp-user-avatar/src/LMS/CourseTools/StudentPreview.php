<?php

namespace ProfilePress\Core\LMS\CourseTools;

use ProfilePress\Core\LMS\Certificates\Certificates;
use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\Quizzes\QuizAttempts;
use ProfilePress\Core\LMS\Repository;
use ProfilePress\Core\LMS\UserMeta;
use ProfilePress\Core\LMS\VideoProgress\VideoProgress;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * "Preview as student": lets someone who can edit a course see it the way an enrolled student does, with drip,
 * sequential and prerequisite locks applied, instead of the everything-unlocked view course managers get.
 *
 * While previewing, the editor counts as a student with access to that one course (even when it's unpublished).
 * Progress made during the preview is removed when the preview ends, unless the editor was already enrolled.
 */
class StudentPreview
{
    const QUERY_VAR = 'ppress_lms_student_preview';
    const USER_META = '_ppress_lms_student_preview';

    /** previews end on their own after this long. */
    const LIFETIME = 12 * HOUR_IN_SECONDS;

    public function __construct()
    {
        add_action('init', [$this, 'handle_request'], 99);

        add_filter('ppress_lms_can_manage', [$this, 'not_a_manager'], 10, 3);
        add_filter('ppress_lms_has_course_access', [$this, 'has_access'], 10, 3);
        add_filter('ppress_lms_show_unpublished_course', [$this, 'show_unpublished'], 10, 3);

        add_action('wp_footer', [$this, 'banner']);

        add_filter('ppress_lms_send_course_email', [$this, 'no_emails'], 10, 4);
        add_filter('ppress_lms_can_review_course', [$this, 'no_reviews'], 10, 3);
        add_action('ppress_daily_recurring_job', [$this, 'end_expired_previews']);
    }

    public static function start_url(Course $course)
    {
        return wp_nonce_url(add_query_arg(self::QUERY_VAR, $course->get_id(), home_url('/')), self::QUERY_VAR . '_' . $course->get_id());
    }

    public static function exit_url()
    {
        return wp_nonce_url(add_query_arg(self::QUERY_VAR, 'exit', home_url('/')), self::QUERY_VAR . '_exit');
    }

    /**
     * @return array|false ['course_id' => int, 'started' => int, 'was_enrolled' => bool]
     */
    public static function get_session($user_id)
    {
        if ( ! $user_id) return false;

        $session = UserMeta::get($user_id, self::USER_META, true);

        if (empty($session)) return false;

        if ( ! is_array($session) || empty($session['course_id']) || (int)$session['started'] < time() - self::LIFETIME) {
            // an abandoned preview: remove what it left behind.
            self::end($user_id);

            return false;
        }

        return $session;
    }

    /**
     * Previews apply on the site and its AJAX requests, never on admin screens, so the builder keeps working.
     */
    public static function is_previewing($user_id, $course_id)
    {
        if (is_admin() && ! wp_doing_ajax()) return false;

        $session = self::get_session($user_id);

        // a co-instructor removed from the course loses the preview with their edit rights.
        return $session && (int)$session['course_id'] === (int)$course_id && user_can($user_id, 'edit_post', $course_id);
    }

    public function handle_request()
    {
        if ( ! isset($_GET[self::QUERY_VAR]) || ! is_user_logged_in()) return;

        $user_id = get_current_user_id();
        $value   = sanitize_key($_GET[self::QUERY_VAR]);

        if ($value == 'exit') {

            check_admin_referer(self::QUERY_VAR . '_exit');

            $session = self::get_session($user_id);

            self::end($user_id);

            wp_safe_redirect($session ? (new Course($session['course_id']))->get_builder_url() : PPRESS_LMS_COURSES_SETTINGS_PAGE);
            exit;
        }

        $course = new Course(absint($value));

        check_admin_referer(self::QUERY_VAR . '_' . $course->get_id());

        if ( ! $course->exists() || ! current_user_can('edit_post', $course->get_id())) {
            wp_die(esc_html__('You are not allowed to preview this course.', 'wp-user-avatar'), '', ['response' => 403]);
        }

        // only one preview at a time.
        self::end($user_id);

        UserMeta::update($user_id, self::USER_META, [
            'course_id'    => $course->get_id(),
            'started'      => time(),
            'was_enrolled' => (bool)Repository::get_enrollment($user_id, $course->get_id()),
        ]);

        wp_safe_redirect($course->is_published() ? $course->get_permalink() : get_preview_post_link($course->post));
        exit;
    }

    /**
     * Ends the preview and removes what the preview left behind.
     */
    public static function end($user_id)
    {
        $session = UserMeta::get($user_id, self::USER_META, true);

        UserMeta::delete($user_id, self::USER_META);

        if ( ! is_array($session) || empty($session['course_id']) || ! empty($session['was_enrolled'])) return;

        $course = new Course($session['course_id']);

        Repository::unenroll($user_id, $course->get_id(), true);

        foreach (Course::get_all_lesson_posts($course->get_id()) as $lesson) {
            UserMeta::delete($user_id, QuizAttempts::USER_META_PREFIX . $lesson->ID);
            UserMeta::delete($user_id, VideoProgress::USER_META_PREFIX . $lesson->ID);
        }

        UserMeta::delete($user_id, Certificates::USER_META_PREFIX . $course->get_id());

        // lets modules remove their own data, e.g. assignment submissions.
        do_action('ppress_lms_student_preview_ended', $user_id, $course);
    }

    /**
     * Enrollment and completion emails would otherwise reach the editor for what they did while previewing.
     */
    public function no_emails($send, $key, $user_id, $course)
    {
        $session = self::get_session($user_id);

        return $send && ! ($session && (int)$session['course_id'] === $course->get_id());
    }

    /**
     * A course's editors can't review it, previewing or not.
     */
    public function no_reviews($can_review, $user_id, $course)
    {
        return $can_review && ! self::is_previewing($user_id, $course->get_id());
    }

    /**
     * Cleans up previews whose editor never came back to end them.
     */
    public function end_expired_previews()
    {
        foreach (get_users(['meta_key' => UserMeta::key(self::USER_META), 'fields' => 'ID', 'number' => 200]) as $user_id) {
            self::get_session($user_id);
        }
    }

    public function not_a_manager($can_manage, $user_id, $course_id)
    {
        return $can_manage && ! self::is_previewing($user_id, $course_id);
    }

    public function has_access($access, $user_id, $course)
    {
        return $access || self::is_previewing($user_id, $course->get_id());
    }

    public function show_unpublished($show, $user_id, $course)
    {
        return $show || self::is_previewing($user_id, $course->get_id());
    }

    public function banner()
    {
        $session = self::get_session(get_current_user_id());

        if ( ! $session) return;

        $course = new Course($session['course_id']);

        if ( ! $course->exists()) return;
        ?>
        <div class="ppress-lms-preview-bar" role="status">
            <span>
                <?php
                printf(
                /* translators: %s: course title */
                    esc_html__('You’re previewing %s as a student.', 'wp-user-avatar'),
                    '<strong>' . esc_html($course->get_title()) . '</strong>'
                );
                ?>
            </span>
            <a href="<?php echo esc_url(self::exit_url()); ?>"><?php esc_html_e('Exit preview', 'wp-user-avatar'); ?></a>
        </div>
        <?php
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
