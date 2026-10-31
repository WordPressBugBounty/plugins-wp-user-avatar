<?php

namespace ProfilePress\Core\LMS;

use ProfilePress\Core\LMS\AccessRules\AccessRules;
use ProfilePress\Core\Membership\Models\Customer\CustomerFactory;

if ( ! defined('ABSPATH')) {
    exit;
}

class Access
{
    const LOCK_LOGIN = 'login';
    const LOCK_PURCHASE = 'purchase';
    const LOCK_DRIP = 'drip';
    const LOCK_SEQUENTIAL = 'sequential';
    const LOCK_PREREQUISITE = 'prerequisite';
    const LOCK_EXPIRED = 'expired';
    const LOCK_NOT_STARTED = 'not_started';
    /** the lesson needs a module that isn't running, see Lesson::is_unavailable(). */
    const LOCK_UNAVAILABLE = 'unavailable';
    /** blocked by a Content Protection rule */
    const LOCK_PROTECTED = 'protected';

    /** @var array per-request cache of active plan IDs by user ID */
    private static $plan_ids_cache = [];

    public static function can_manage($user_id, $course_id)
    {
        if ( ! $user_id) return false;

        $can_manage = user_can($user_id, 'manage_options') || user_can($user_id, 'edit_post', $course_id);

        // e.g. false while a course editor previews the course as a student.
        return (bool)apply_filters('ppress_lms_can_manage', $can_manage, $user_id, $course_id);
    }

    /**
     * @param int $user_id
     *
     * @return int[] IDs of plans the user has an active subscription to.
     */
    public static function get_user_active_plan_ids($user_id)
    {
        if ( ! $user_id) return [];

        if ( ! isset(self::$plan_ids_cache[$user_id])) {

            self::$plan_ids_cache[$user_id] = [];

            $customer = CustomerFactory::fromUserId($user_id);

            // not only customers: add-ons can grant access to other users (e.g. a seat on a team plan).
            if ($customer->user_exists()) {
                foreach ($customer->get_active_subscriptions() as $sub) {
                    self::$plan_ids_cache[$user_id][] = (int)$sub->plan_id;
                }
            }
        }

        return self::$plan_ids_cache[$user_id];
    }

    /**
     * Whether the user has access to the course content (not taking drip or sequential locks into account).
     *
     * @param int $user_id
     * @param Course $course
     *
     * @return bool
     */
    public static function has_course_access($user_id, Course $course)
    {
        if ( ! $course->exists()) return false;

        $user_id = absint($user_id);

        $access = false;

        if (self::can_manage($user_id, $course->get_id())) {
            $access = true;
        } else {

            switch ($course->get_access_type()) {
                case Course::ACCESS_FREE:
                    $access = true;
                    break;
                case Course::ACCESS_REGISTERED:
                    $access = $user_id > 0;
                    break;
                default:
                    if ($user_id > 0) {

                        $enrollment = Repository::get_enrollment($user_id, $course->get_id());

                        if ($enrollment && $enrollment->source == Repository::SOURCE_MANUAL) {
                            $access = true;
                        } else {
                            $access = ! empty(array_intersect($course->get_plan_ids(), self::get_user_active_plan_ids($user_id)));
                        }
                    }
            }
        }

        return (bool)apply_filters('ppress_lms_has_course_access', $access, $user_id, $course);
    }

    /**
     * @param int $user_id
     * @param Lesson $lesson
     * @param Course|null $course
     *
     * @return array ['access' => bool, 'reason' => string, 'available_at' => int timestamp]
     */
    public static function lesson_access($user_id, Lesson $lesson, $course = null)
    {
        $course  = $course instanceof Course ? $course : $lesson->get_course();
        $user_id = absint($user_id);

        $result = ['access' => true, 'reason' => '', 'available_at' => 0];

        $is_manager = $course->exists() && self::can_manage($user_id, $course->get_id());

        $course_visible = $course->exists() && ($course->is_published() || apply_filters('ppress_lms_show_unpublished_course', false, $user_id, $course));

        // lessons of unpublished courses and unpublished lessons are only visible to course managers.
        if ( ! $course->exists() || ( ! $is_manager && ( ! $lesson->is_visible_to_students() || ! $course_visible))) {
            $result = ['access' => false, 'reason' => self::LOCK_PURCHASE, 'available_at' => 0];

            return apply_filters('ppress_lms_lesson_access', $result, $user_id, $lesson, $course);
        }

        if ($is_manager) {
            return apply_filters('ppress_lms_lesson_access', $result, $user_id, $lesson, $course);
        }

        // e.g. an assignment while the add-on that grades it is off: completing it would skip the work.
        if ($lesson->is_unavailable()) {
            $result = ['access' => false, 'reason' => self::LOCK_UNAVAILABLE, 'available_at' => 0];

            return apply_filters('ppress_lms_lesson_access', $result, $user_id, $lesson, $course);
        }

        if ( ! self::has_course_access($user_id, $course)) {

            if ( ! $lesson->is_preview()) {
                $result['access'] = false;
                $result['reason'] = $user_id > 0 || $course->get_access_type() == Course::ACCESS_PAID ? self::LOCK_PURCHASE : self::LOCK_LOGIN;

                if ($course->get_access_type() == Course::ACCESS_REGISTERED) {
                    $result['reason'] = self::LOCK_LOGIN;
                }
            }

            return apply_filters('ppress_lms_lesson_access', $result, $user_id, $lesson, $course);
        }

        if ($lesson->is_preview()) {
            return apply_filters('ppress_lms_lesson_access', $result, $user_id, $lesson, $course);
        }

        $lock = function ($reason, $available_at = 0) use ($result, $user_id, $lesson, $course) {
            $result['access']       = false;
            $result['reason']       = $reason;
            $result['available_at'] = $available_at;

            return apply_filters('ppress_lms_lesson_access', $result, $user_id, $lesson, $course);
        };

        // a course's access days count from enrolling, so the clock starts the first time a student with access reaches a
        // lesson by any route (a feed, the REST API, a download), not only by opening its page.
        if ($user_id && $user_id === get_current_user_id() && AccessRules::get_access_days($course) > 0 &&
            ! self::can_manage($user_id, $course->get_id()) && ! Repository::get_enrollment($user_id, $course->get_id())) {
            Repository::enroll($user_id, $course->get_id(), Progress::enrollment_source($course));
        }

        if (AccessRules::is_expired($user_id, $course)) return $lock(self::LOCK_EXPIRED);

        if ( ! empty(AccessRules::get_missing_prerequisites($user_id, $course))) {
            // guests can't have completed anything, so they need to sign in first.
            return $lock($user_id ? self::LOCK_PREREQUISITE : self::LOCK_LOGIN);
        }

        $start = AccessRules::get_start_timestamp($course);

        if ($start > time()) return $lock(self::LOCK_NOT_STARTED, $start);

        $schedule = AccessRules::get_lesson_schedule($lesson, $course);

        // drip-by-days schedules and sequential progress are per student, so guests must sign in.
        if ( ! $user_id && ($schedule['type'] == 'days' || $course->is_sequential())) return $lock(self::LOCK_LOGIN);

        $available_at = AccessRules::get_lesson_available_at($user_id, $lesson, $course);

        if ($available_at > time()) return $lock(self::LOCK_DRIP, $available_at);

        if ($course->is_sequential()) {

            $completed = Progress::get_completed_lesson_ids($user_id, $course->get_id());

            foreach ($course->get_lesson_ids() as $lesson_id) {

                if ($lesson_id == $lesson->get_id()) break;

                if (in_array($lesson_id, $completed, true)) continue;

                // lets a lesson type open the next lessons before it's completed, e.g. an assignment waiting to be graded.
                if (apply_filters('ppress_lms_lesson_unlocks_next', false, $user_id, $lesson_id, $course)) continue;

                return $lock(self::LOCK_SEQUENTIAL);
            }
        }

        return apply_filters('ppress_lms_lesson_access', $result, $user_id, $lesson, $course);
    }

    public static function can_view_lesson($user_id, Lesson $lesson, $course = null)
    {
        return self::lesson_access($user_id, $lesson, $course)['access'];
    }

    /**
     * Whether a password-protected lesson's password has been entered (the post password cookie). Its files, quiz and
     * completion need it as much as its content does, so every handler acting on a lesson checks this too. Course
     * managers don't need it.
     */
    public static function lesson_password_ok($user_id, Lesson $lesson)
    {
        if ( ! $lesson->exists() || ! post_password_required($lesson->post)) return true;

        $course = $lesson->get_course();

        return $course->exists() && self::can_manage(absint($user_id), $course->get_id());
    }
}
