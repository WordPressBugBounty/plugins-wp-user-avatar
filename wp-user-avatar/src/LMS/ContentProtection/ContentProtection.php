<?php

namespace ProfilePress\Core\LMS\ContentProtection;

use ProfilePress\Core\ContentProtection\Frontend\PostContent;
use ProfilePress\Core\LMS\Access;
use ProfilePress\Core\LMS\AccessRules\AccessRules;
use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\Lesson;
use ProfilePress\Core\LMS\PaidStatus;
use ProfilePress\Core\LMS\Repository;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Connects courses with Content Protection.
 *
 * 1. Content Protection rules keep applying to courses and lessons, and take precedence over the course's own access
 *    settings: a lesson blocked by a rule is locked for the student even when the course would let them in, and the
 *    rule's restricted message is shown. A rule that targets a course also covers the course's lessons. Rules only
 *    ever restrict; matching a rule's audience doesn't grant access to a course.
 *
 * 2. Rules can grant access to students of selected courses ("Enrolled in" or "Completed"), so any page, post or file
 *    can be offered to a course's students.
 */
class ContentProtection
{
    const FIELD_COURSES = 'access_lms_courses';
    const FIELD_COURSE_STATUS = 'access_lms_course_status';

    const STATUS_ENROLLED = 'enrolled';
    const STATUS_COMPLETED = 'completed';

    /** @var array per-request cache of restrictions by user and post */
    private static $restriction_cache = [];

    public function __construct()
    {
        // runs after the course's own rules so Content Protection has the final say.
        add_filter('ppress_lms_lesson_access', [$this, 'apply_protection_rules'], PHP_INT_MAX - 1, 4);
        add_filter('ppress_lms_lock_message', [$this, 'lock_message'], 10, 4);

        add_filter('ppress_content_protection_extra_access', [$this, 'course_student_access'], 10, 3);
        add_action('ppress_content_protection_access_condition_rows', [$this, 'access_condition_row'], 10, 2);
    }

    /**
     * The access condition of the Content Protection rule blocking the current user from a post.
     *
     * Content Protection rules are matched against the global $post when filtering content, so the post is swapped
     * in for the check. That makes it work anywhere lesson access is checked: the course outline, AJAX requests etc.
     *
     * @return array|false
     */
    public static function get_restriction(\WP_Post $target)
    {
        global $post;

        $key = get_current_user_id() . '_' . $target->ID;

        if ( ! array_key_exists($key, self::$restriction_cache)) {

            $original = $post;
            $post     = $target;

            self::$restriction_cache[$key] = PostContent::get_instance()->is_post_content_restricted(true);

            $post = $original;
        }

        return self::$restriction_cache[$key];
    }

    public function apply_protection_rules($result, $user_id, Lesson $lesson, Course $course)
    {
        // rules are evaluated for the visitor; they can't be checked on behalf of other users (e.g. in reports).
        if ( ! $lesson->exists() || (int)$user_id !== get_current_user_id()) return $result;

        if ( ! apply_filters('ppress_lms_apply_content_protection', true, $lesson, $course)) return $result;

        $restriction = self::get_restriction($lesson->post);
        $matched     = $lesson->post;

        if (false === $restriction && $course->exists()) {
            $restriction = self::get_restriction($course->post);
            $matched     = $course->post;
        }

        if (false === $restriction) return $result;

        return [
            'access'       => false,
            'reason'       => Access::LOCK_PROTECTED,
            'available_at' => 0,
            'protection'   => $restriction,
            // the post the rule is on: an excerpt in its message comes from that post, so a course rule never
            // excerpts the (paid) lesson being viewed.
            'protected_id' => (int)$matched->ID,
        ];
    }

    public function lock_message($message, $access, Course $course, $user_id)
    {
        if ($access['reason'] != Access::LOCK_PROTECTED) return $message;

        $condition = (array)($access['protection'] ?? []);

        $content = PostContent::get_instance();

        // excerpts are taken from the global post, so it's the post the rule is on while the message is built.
        global $post;

        $original  = $post;
        $protected = ! empty($access['protected_id']) ? get_post($access['protected_id']) : null;

        if ($protected) $post = $protected;

        $message['html'] = $content->get_restricted_message(
            $post ? $post->post_content : '',
            ppress_var($condition, 'noaccess_action_message_type', 'global'),
            ppress_var($condition, 'noaccess_action_message_custom', ''),
            ppress_var($condition, 'noaccess_action_message_style', 'none'),
            PostContent::restricting_plan_ids($condition)
        );

        $post = $original;

        return $message;
    }

    /**
     * Grants access to students of the courses selected in a Content Protection rule.
     *
     * @param bool|null $access
     * @param array $rule
     * @param int $user_id
     *
     * @return bool|null null when the rule doesn't restrict by course.
     */
    /**
     * While courses are turned off nobody counts as a course student, so a rule limited to course students stays
     * closed to everyone outside its other audiences instead of opening to every logged-in user.
     */
    public static function close_course_rules_while_off()
    {
        add_filter('ppress_content_protection_extra_access', function ($access, $rule) {
            $condition = (array)ppress_var((array)$rule, 'access_condition', []);

            if ($access === true || ! array_filter(array_map('absint', (array)ppress_var($condition, self::FIELD_COURSES, [])))) return $access;

            return false;
        }, 10, 2);
    }

    public function course_student_access($access, $rule, $user_id)
    {
        $condition = (array)ppress_var((array)$rule, 'access_condition', []);

        $course_ids = array_filter(array_map('absint', (array)ppress_var($condition, self::FIELD_COURSES, [])));

        if (empty($course_ids)) return $access;

        if ($access === true) return true;

        if ( ! $user_id) return false;

        $status = ppress_var($condition, self::FIELD_COURSE_STATUS, self::STATUS_ENROLLED);

        foreach ($course_ids as $course_id) {
            if (self::is_course_student($user_id, new Course($course_id), $status)) return true;
        }

        return false;
    }

    /**
     * @param int $user_id
     * @param Course $course
     * @param string $status enrolled: currently has access to the course. completed: has completed it, even if their
     *                       access to the course has since ended.
     */
    public static function is_course_student($user_id, Course $course, $status = self::STATUS_ENROLLED)
    {
        if ( ! $course->exists()) return false;

        $enrollment = Repository::get_enrollment($user_id, $course->get_id());

        if ( ! $enrollment) return false;

        if ($status == self::STATUS_COMPLETED) {
            // like a certificate, what finishing gives outlasts access, so it waits for a payment: not a free trial
            // cancelled before paying, nor a refunded purchase.
            return $enrollment->status == Repository::STATUS_COMPLETED && PaidStatus::withheld_reason($user_id, $course) === '';
        }

        return Access::has_course_access($user_id, $course) && ! AccessRules::is_expired($user_id, $course);
    }

    public function access_condition_row($condition, $posted)
    {
        $selected = array_map('absint', (array)ppressPOST_var(self::FIELD_COURSES, ppress_var($condition, self::FIELD_COURSES, []), [], $posted));
        $status   = ppressPOST_var(self::FIELD_COURSE_STATUS, ppress_var($condition, self::FIELD_COURSE_STATUS, self::STATUS_ENROLLED), false, $posted);

        $courses = Course::all(['publish', 'draft', 'private']);
        ?>
        <tr id="pp-cc-access-lms-courses-row" class="pp-cc-login-only-row">
            <th>
                <label for="pp-cc-access-lms-courses"><?= esc_html__('Select courses whose students can access content', 'wp-user-avatar') ?></label>
            </th>
            <td>
                <select id="pp-cc-access-lms-courses" name="ppress_cc_data[access_condition][<?= self::FIELD_COURSES ?>][]" multiple style="min-width:300px">
                    <?php foreach ($courses as $course) : ?>
                        <option value="<?= esc_attr($course->get_id()) ?>"<?= in_array($course->get_id(), $selected, true) ? ' selected' : '' ?>><?= esc_html($course->get_title()) ?></option>
                    <?php endforeach; ?>
                </select>
                <p>
                    <label>
                        <input type="radio" name="ppress_cc_data[access_condition][<?= self::FIELD_COURSE_STATUS ?>]" value="<?= self::STATUS_ENROLLED ?>" <?php checked($status != self::STATUS_COMPLETED); ?>>
                        <?= esc_html__('Students currently enrolled', 'wp-user-avatar') ?>
                    </label>
                    &nbsp;
                    <label>
                        <input type="radio" name="ppress_cc_data[access_condition][<?= self::FIELD_COURSE_STATUS ?>]" value="<?= self::STATUS_COMPLETED ?>" <?php checked($status, self::STATUS_COMPLETED); ?>>
                        <?= esc_html__('Students who completed the course', 'wp-user-avatar') ?>
                    </label>
                </p>
                <p class="description"><?= esc_html__('Use this to offer bonus pages, downloads or communities to a course’s students. Students who completed a course keep this access even after their course access ends.', 'wp-user-avatar') ?></p>
                <script type="text/javascript">
                    jQuery(function ($) {
                        if ($.fn.select2) $('#pp-cc-access-lms-courses').select2();
                    });
                </script>
            </td>
        </tr>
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
