<?php

namespace ProfilePress\Core\LMS\AccessRules;

use ProfilePress\Core\LMS\Access;
use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\Frontend;
use ProfilePress\Core\LMS\Lesson;
use ProfilePress\Core\LMS\PostTypes;
use ProfilePress\Core\LMS\Repository;
use ProfilePress\Core\LMS\UserMeta;
use ProfilePress\Core\Membership\Models\Customer\CustomerFactory;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Course access rules that depend on a student's enrollment and progress:
 *
 * - Prerequisites: other courses that must be completed before the course's lessons unlock.
 * - Access duration: access ends a number of days after enrollment. Buying or enrolling again restarts the clock.
 *   Access through a recurring subscription isn't limited; the subscription's own term controls it.
 * - Start date: lessons unlock on a date (cohorts). Drip days count from the start date when it's after enrollment.
 * - Drip: a lesson unlocks a number of days after enrollment (Lesson::META_DRIP_DAYS).
 *
 * The rules are enforced by Access::lesson_access(), so they apply everywhere lesson access is checked.
 */
class AccessRules
{
    const META_PREREQUISITES = '_ppress_course_prerequisites';
    const META_ACCESS_DAYS = '_ppress_course_access_days';
    const META_START_DATE = '_ppress_course_start_date';

    /** user meta, suffixed with the course ID: when access was last renewed (UTC MySQL datetime). */
    const USER_META_RENEWED_PREFIX = '_ppress_lms_renewed_';

    public function __construct()
    {
        add_action('ppress_lms_builder_access_rules', [$this, 'builder_card']);
        add_action('ppress_lms_course_saved', [$this, 'save_course'], 10, 2);

        add_filter('ppress_lms_lock_message', [$this, 'lock_message'], 10, 4);
        add_filter('ppress_lms_course_cta', [$this, 'course_cta'], 5, 3);
        add_action('ppress_lms_enroll_card_notes', [$this, 'enroll_card_notes'], 10, 3);

        add_action('ppress_lms_user_reenrolled', [$this, 'on_reenroll'], 10, 3);
        add_filter('ppress_checkout_allow_repurchase', [$this, 'allow_renewal_purchase'], 10, 3);
        add_action('ppress_lms_user_unenrolled', [$this, 'on_unenroll'], 10, 2);
    }

    /* ------------------------------------------------------------------ settings */

    /**
     * @return int[]
     */
    public static function get_prerequisite_ids(Course $course)
    {
        $val = get_post_meta($course->get_id(), self::META_PREREQUISITES, true);

        if ( ! is_array($val)) return [];

        return array_values(array_diff(array_unique(array_filter(array_map('absint', $val))), [$course->get_id()]));
    }

    /**
     * @return int number of days access lasts after enrollment. 0 means lifetime access.
     */
    public static function get_access_days(Course $course)
    {
        return absint(get_post_meta($course->get_id(), self::META_ACCESS_DAYS, true));
    }

    /**
     * @return string Y-m-d or empty string.
     */
    public static function get_start_date(Course $course)
    {
        return self::sanitize_date(get_post_meta($course->get_id(), self::META_START_DATE, true));
    }

    /**
     * @return int timestamp of the start of the course's start date in the site's timezone, 0 if none.
     */
    public static function get_start_timestamp(Course $course)
    {
        return self::date_to_timestamp(self::get_start_date($course));
    }

    public static function sanitize_date($date)
    {
        $date = is_string($date) ? trim($date) : '';

        if ($date === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return '';

        $parts = array_map('intval', explode('-', $date));

        return checkdate($parts[1], $parts[2], $parts[0]) ? $date : '';
    }

    /**
     * Dates are days in the site's timezone; they begin at midnight there.
     */
    public static function date_to_timestamp($date)
    {
        if ($date === '') return 0;

        try {
            return (new \DateTimeImmutable($date . ' 00:00:00', wp_timezone()))->getTimestamp();
        } catch (\Exception $e) {
            return 0;
        }
    }

    /* ------------------------------------------------------------------ rules */

    /**
     * Prerequisite courses the student hasn't completed.
     *
     * @return Course[]
     */
    public static function get_missing_prerequisites($user_id, Course $course)
    {
        $missing = [];

        foreach (self::get_prerequisite_ids($course) as $prerequisite_id) {

            $prerequisite = new Course($prerequisite_id);

            // a deleted or unpublished prerequisite can't be completed, so it doesn't block students.
            if ( ! $prerequisite->exists() || ! $prerequisite->is_published()) continue;

            $enrollment = $user_id ? Repository::get_enrollment($user_id, $prerequisite_id) : null;

            if ( ! $enrollment || $enrollment->status != Repository::STATUS_COMPLETED) {
                $missing[] = $prerequisite;
            }
        }

        return apply_filters('ppress_lms_missing_prerequisites', $missing, $user_id, $course);
    }

    /**
     * When the student's access to the course ends.
     *
     * @return int timestamp, 0 if access doesn't expire.
     */
    public static function get_expiry($user_id, Course $course)
    {
        $days = self::get_access_days($course);

        if ( ! $days || ! $user_id) return 0;

        $enrollment = Repository::get_enrollment($user_id, $course->get_id());

        if ( ! $enrollment) return 0;

        if (self::has_recurring_access($user_id, $course)) return 0;

        $start = strtotime($enrollment->enrolled_at . ' UTC');

        $renewed = UserMeta::get($user_id, self::USER_META_RENEWED_PREFIX . $course->get_id(), true);

        if ( ! empty($renewed)) {
            $start = max($start, (int)strtotime($renewed . ' UTC'));
        }

        // for cohorts, the access period starts when the course does.
        $start = max($start, self::get_start_timestamp($course));

        return (int)apply_filters('ppress_lms_access_expiry', $start + ($days * DAY_IN_SECONDS), $user_id, $course);
    }

    public static function is_expired($user_id, Course $course)
    {
        $expiry = self::get_expiry($user_id, $course);

        return $expiry > 0 && $expiry <= time();
    }

    /**
     * Whether the student's access comes from an active recurring subscription, whose own term limits access.
     */
    public static function has_recurring_access($user_id, Course $course)
    {
        if ($course->get_access_type() != Course::ACCESS_PAID || empty($course->get_plan_ids())) return false;

        $customer = CustomerFactory::fromUserId($user_id);

        if ( ! $customer->user_exists()) return false;

        foreach ($customer->get_active_subscriptions() as $sub) {
            if (in_array((int)$sub->plan_id, $course->get_plan_ids(), true) && $sub->is_recurring() && ! $sub->is_lifetime()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The drip schedule that applies to a lesson.
     *
     * @return array ['type' => 'none'|'days', 'days' => int]
     */
    public static function get_lesson_schedule(Lesson $lesson, Course $course)
    {
        $days = $lesson->get_drip_days();

        $schedule = $days > 0 ? ['type' => 'days', 'days' => $days] : ['type' => 'none', 'days' => 0];

        return apply_filters('ppress_lms_lesson_schedule', $schedule, $lesson, $course);
    }

    /**
     * When a dripped lesson unlocks for a student.
     *
     * @return int timestamp, 0 if the lesson isn't dripped.
     */
    public static function get_lesson_available_at($user_id, Lesson $lesson, Course $course)
    {
        $schedule = self::get_lesson_schedule($lesson, $course);

        if ($schedule['type'] != 'days') return 0;

        $enrollment = $user_id ? Repository::get_enrollment($user_id, $course->get_id()) : null;

        $start = $enrollment ? strtotime($enrollment->enrolled_at . ' UTC') : time();

        // students who enroll before the course starts get their schedule from the start date.
        $start = max($start, self::get_start_timestamp($course));

        return $start + ($schedule['days'] * DAY_IN_SECONDS);
    }

    /* ------------------------------------------------------------------ renewals */

    public static function renew($user_id, Course $course)
    {
        UserMeta::update($user_id, self::USER_META_RENEWED_PREFIX . $course->get_id(), current_time('mysql', true));

        do_action('ppress_lms_access_renewed', $user_id, $course);
    }

    /**
     * Buying the course again or being enrolled by an admin restarts the access period. Enrolling again in a free
     * course only does so once access has expired.
     */
    public function on_reenroll($user_id, $course_id, $source)
    {
        $course = new Course($course_id);

        if ( ! $course->exists() || ! self::get_access_days($course)) return;

        if (in_array($source, [Repository::SOURCE_PLAN, Repository::SOURCE_MANUAL], true) || self::is_expired($user_id, $course)) {
            self::renew($user_id, $course);
        }
    }

    /**
     * Checkout refuses plans the customer already has, and a one-time purchase stays active forever. Let students buy
     * the plan again when it unlocks a course whose access period has ended for them.
     */
    public function allow_renewal_purchase($allow, $plan, $user_id)
    {
        if ($allow || $plan->is_recurring()) return $allow;

        foreach (Course::get_course_ids_by_plan($plan->get_id()) as $course_id) {

            $course = new Course($course_id);

            if ($course->is_published() && self::is_expired($user_id, $course)) return true;
        }

        return $allow;
    }

    public function on_unenroll($user_id, $course_id)
    {
        UserMeta::delete($user_id, self::USER_META_RENEWED_PREFIX . $course_id);
    }

    /* ------------------------------------------------------------------ frontend */

    public function lock_message($message, $access, Course $course, $user_id)
    {
        switch ($access['reason']) {

            case Access::LOCK_PREREQUISITE:

                $links = array_map(function (Course $prerequisite) {
                    return sprintf('<a href="%s">%s</a>', esc_url($prerequisite->get_permalink()), esc_html($prerequisite->get_title()));
                }, self::get_missing_prerequisites($user_id, $course));

                $first = self::get_missing_prerequisites($user_id, $course)[0] ?? null;

                return [
                    'title'   => esc_html__('Complete the prerequisites first', 'wp-user-avatar'),
                    'message' => sprintf(
                    /* translators: %s: list of course names */
                        esc_html__('This course builds on %s. Complete it to unlock these lessons.', 'wp-user-avatar'),
                        wp_sprintf_l('%l', $links)
                    ),
                    'cta'     => $first ? ['label' => sprintf(esc_html__('Go to %s', 'wp-user-avatar'), $first->get_title()), 'url' => $first->get_permalink()] : []
                ];

            case Access::LOCK_EXPIRED:

                $cta = Frontend::course_cta($user_id, $course);

                return [
                    'title'   => esc_html__('Your access to this course has ended', 'wp-user-avatar'),
                    'message' => sprintf(
                    /* translators: %s: date */
                        esc_html__('Your access ended on %s. Your progress is saved, so you can pick up where you left off when you renew.', 'wp-user-avatar'),
                        '<strong>' . esc_html(wp_date(get_option('date_format'), self::get_expiry($user_id, $course))) . '</strong>'
                    ),
                    'cta'     => ! empty($cta['url']) ? ['label' => $cta['label'], 'url' => $cta['url'], 'price' => $cta['price'], 'billing' => $cta['billing']] : []
                ];

            case Access::LOCK_NOT_STARTED:

                return [
                    'title'   => esc_html__('This course hasn’t started yet', 'wp-user-avatar'),
                    'message' => sprintf(
                    /* translators: %s: date */
                        esc_html__('Lessons unlock when the course starts on %s.', 'wp-user-avatar'),
                        '<strong>' . esc_html(wp_date(get_option('date_format'), $access['available_at'])) . '</strong>'
                    ),
                    'cta'     => []
                ];
        }

        return $message;
    }

    public function course_cta($cta, $user_id, Course $course)
    {
        // only students with access are affected; everyone else still sees how to get access.
        if ( ! in_array($cta['state'], ['start', 'in-progress', 'completed'], true)) return $cta;

        if (Access::can_manage($user_id, $course->get_id())) return $cta;

        if (self::is_expired($user_id, $course)) {

            $cta['state'] = 'expired';

            $enrollment = Repository::get_enrollment($user_id, $course->get_id());

            if ($course->get_access_type() == Course::ACCESS_PAID) {

                $plan = $course->get_primary_plan();

                // manual enrollments can only be renewed by an admin, unless the course is also sold.
                if ($plan) {
                    $cta['label']   = esc_html__('Renew access', 'wp-user-avatar');
                    $cta['url']     = $plan->get_checkout_url();
                    $cta['price']   = (float)$plan->get_price() > 0 ? ppress_display_amount($plan->get_price()) : esc_html__('Free', 'wp-user-avatar');
                    $cta['billing'] = '';
                    $cta['plans']   = $course->get_plans();
                } else {
                    $cta['label'] = esc_html__('Access expired', 'wp-user-avatar');
                    $cta['url']   = '';
                }

            } elseif ($enrollment && $enrollment->source == Repository::SOURCE_MANUAL) {
                $cta['label'] = esc_html__('Access expired', 'wp-user-avatar');
                $cta['url']   = '';
            } else {
                $cta['label'] = esc_html__('Renew access', 'wp-user-avatar');
                $cta['url']   = Frontend::enroll_url($course);
            }

            return $cta;
        }

        $missing = self::get_missing_prerequisites($user_id, $course);

        if ( ! empty($missing)) {
            $cta['state'] = 'prerequisite';
            // short, so it fits the button: the note under it names the course(s) to complete.
            $cta['label'] = esc_html__('Go to the required course', 'wp-user-avatar');
            $cta['url']   = $missing[0]->get_permalink();

            return $cta;
        }

        $start = self::get_start_timestamp($course);

        if ($start > time()) {
            $cta['state'] = 'not-started';

            // logged-in students enroll now to secure their place; lessons unlock on the start date.
            if ($user_id && ! Repository::get_enrollment($user_id, $course->get_id())) {
                $cta['label'] = esc_html__('Enroll', 'wp-user-avatar');
                $cta['url']   = Frontend::enroll_url($course);
            } else {
                $cta['label'] = sprintf(esc_html__('Starts %s', 'wp-user-avatar'), wp_date(get_option('date_format'), $start));
                $cta['url']   = '';
            }
        }

        return $cta;
    }

    public function enroll_card_notes(Course $course, $user_id, $cta)
    {
        $notes = [];

        $start = self::get_start_timestamp($course);

        // the button already says when the course starts.
        if ($start > time() && $cta['state'] != 'not-started') {
            $notes[] = ['calendar', sprintf(esc_html__('Starts on %s', 'wp-user-avatar'), '<strong>' . esc_html(wp_date(get_option('date_format'), $start)) . '</strong>')];
        }

        $prerequisites = array_filter(array_map(function ($id) {
            $prerequisite = new Course($id);

            return $prerequisite->exists() && $prerequisite->is_published() ? $prerequisite : null;
        }, self::get_prerequisite_ids($course)));

        if ( ! empty($prerequisites)) {
            $links   = array_map(function (Course $prerequisite) {
                return sprintf('<a href="%s">%s</a>', esc_url($prerequisite->get_permalink()), esc_html($prerequisite->get_title()));
            }, $prerequisites);
            $notes[] = ['lock', sprintf(esc_html__('Requires completing %s', 'wp-user-avatar'), wp_sprintf_l('%l', $links))];
        }

        $expiry = self::get_expiry($user_id, $course);

        if ($expiry > time()) {
            $notes[] = ['clock', sprintf(esc_html__('Access until %s', 'wp-user-avatar'), '<strong>' . esc_html(wp_date(get_option('date_format'), $expiry)) . '</strong>')];
        } elseif ( ! $expiry && ($days = self::get_access_days($course)) && ! Repository::get_enrollment($user_id, $course->get_id())) {
            $notes[] = ['clock', sprintf(esc_html(_n('%d day of access', '%d days of access', $days, 'wp-user-avatar')), $days)];
        }

        if (empty($notes)) return;

        echo '<ul class="ppress-lms-enroll-notes">';
        foreach ($notes as $note) {
            echo '<li>' . Frontend::icon($note[0], 16) . '<span>' . wp_kses_post($note[1]) . '</span></li>';
        }
        echo '</ul>';
    }

    /* ------------------------------------------------------------------ builder */

    /**
     * Courses the user can pick as prerequisites: site managers any course; others published courses and the ones they
     * can edit (instructors don't see other instructors' unpublished courses).
     *
     * @return Course[]
     */
    public static function prerequisite_choices(Course $course, $user_id)
    {
        $is_manager = user_can($user_id, PostTypes::manage_capability());

        return array_filter(Course::all(['publish', 'draft', 'private']), function (Course $other) use ($course, $user_id, $is_manager) {
            if ($other->get_id() == $course->get_id()) return false;

            return $is_manager || $other->post->post_status == 'publish' || user_can($user_id, 'edit_post', $other->get_id());
        });
    }

    public function builder_card(Course $course)
    {
        $prerequisites = self::get_prerequisite_ids($course);

        $courses = self::prerequisite_choices($course, get_current_user_id());
        ?>
        <div class="plb-card">
            <h3><?php esc_html_e('Access rules', 'wp-user-avatar'); ?></h3>

            <div class="plb-field">
                <label for="plb-prerequisites"><?php esc_html_e('Prerequisites', 'wp-user-avatar'); ?></label>
                <?php if (empty($courses)) : ?>
                    <p class="description"><?php esc_html_e('Create more courses to require one before this.', 'wp-user-avatar'); ?></p>
                <?php else : ?>
                    <div class="plb-checklist" id="plb-prerequisites">
                        <?php foreach ($courses as $other) : ?>
                            <label>
                                <input type="checkbox" name="prerequisites[]" value="<?php echo esc_attr($other->get_id()); ?>" <?php checked(in_array($other->get_id(), $prerequisites, true)); ?>>
                                <span><?php echo esc_html($other->get_title()); ?><?php if ( ! $other->is_published()) : ?> <em>(<?php echo esc_html(get_post_status_object($other->post->post_status)->label ?? ''); ?>)</em><?php endif; ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="description"><?php esc_html_e('Students must complete the selected courses before this course’s lessons unlock. Free previews stay open.', 'wp-user-avatar'); ?></p>
                <?php endif; ?>
            </div>

            <div class="plb-field">
                <label for="plb-access-days"><?php esc_html_e('Access duration', 'wp-user-avatar'); ?></label>
                <div class="plb-input-suffix">
                    <input type="number" min="0" id="plb-access-days" name="access_days" value="<?php echo esc_attr(self::get_access_days($course) ?: ''); ?>" placeholder="<?php esc_attr_e('Lifetime', 'wp-user-avatar'); ?>">
                    <span><?php esc_html_e('days', 'wp-user-avatar'); ?></span>
                </div>
                <p class="description"><?php esc_html_e('How long students keep access after enrolling. Leave empty for lifetime access. Buying again restarts the period. Access through a recurring subscription lasts as long as the subscription.', 'wp-user-avatar'); ?></p>
            </div>

            <div class="plb-field">
                <label for="plb-start-date"><?php esc_html_e('Start date', 'wp-user-avatar'); ?></label>
                <input type="date" id="plb-start-date" name="start_date" value="<?php echo esc_attr(self::get_start_date($course)); ?>">
                <p class="description"><?php esc_html_e('Students can enroll before this date, and lessons unlock on it. Drip schedules count from the start date.', 'wp-user-avatar'); ?></p>
            </div>
        </div>
        <?php
    }

    public function save_course($course_id, $data)
    {
        $prerequisites = array_values(array_diff(array_filter(array_map('absint', (array)($data['prerequisites'] ?? []))), [(int)$course_id]));

        // only courses the user could pick; ones set by someone else that this user can't see are kept.
        $course  = new Course($course_id);
        $choices = array_map(function (Course $c) {
            return $c->get_id();
        }, self::prerequisite_choices($course, get_current_user_id()));
        $hidden  = array_diff(self::get_prerequisite_ids($course), $choices);

        $prerequisites = array_values(array_unique(array_merge(array_intersect($prerequisites, $choices), $hidden)));

        update_post_meta($course_id, self::META_PREREQUISITES, $prerequisites);
        update_post_meta($course_id, self::META_ACCESS_DAYS, absint($data['access_days'] ?? 0));
        update_post_meta($course_id, self::META_START_DATE, self::sanitize_date($data['start_date'] ?? ''));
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
