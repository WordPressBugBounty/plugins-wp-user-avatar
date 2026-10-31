<?php

namespace ProfilePress\Core\LMS;

if ( ! defined('ABSPATH')) {
    exit;
}

class Progress
{
    /**
     * @return int[]
     */
    public static function get_completed_lesson_ids($user_id, $course_id)
    {
        if ( ! $user_id) return [];

        $ids = [];

        foreach (Repository::get_user_course_progress($user_id, $course_id) as $lesson_id => $row) {
            if ($row->status == 'completed') {
                $ids[] = (int)$lesson_id;
            }
        }

        return $ids;
    }

    public static function is_lesson_completed($user_id, $lesson_id, $course_id)
    {
        return in_array((int)$lesson_id, self::get_completed_lesson_ids($user_id, $course_id), true);
    }

    /**
     * @param int $user_id
     * @param Course $course
     *
     * @return array ['completed' => int, 'total' => int, 'percent' => int]
     */
    public static function get_course_progress($user_id, Course $course)
    {
        $lesson_ids = $course->get_lesson_ids();
        $total      = count($lesson_ids);

        $completed = count(array_intersect($lesson_ids, self::get_completed_lesson_ids($user_id, $course->get_id())));

        return [
            'completed' => $completed,
            'total'     => $total,
            'percent'   => $total > 0 ? (int)floor(($completed / $total) * 100) : 0
        ];
    }

    /**
     * The lesson a student should continue from: the first lesson not yet completed.
     *
     * @return Lesson|false
     */
    public static function get_resume_lesson($user_id, Course $course)
    {
        $completed = self::get_completed_lesson_ids($user_id, $course->get_id());

        foreach ($course->get_lessons() as $lesson) {
            if ( ! in_array($lesson->get_id(), $completed, true)) {
                return $lesson;
            }
        }

        return $course->get_first_lesson();
    }

    public static function mark_complete($user_id, Lesson $lesson, $score = null, $data = [], $status = 'completed')
    {
        $course = $lesson->get_course();

        if ( ! $user_id || ! $course->exists()) return;

        $was_completed = self::is_lesson_completed($user_id, $lesson->get_id(), $course->get_id());

        // only the first time: enrolling again counts as a repurchase and would restart a time-limited access period.
        if ( ! Repository::get_enrollment($user_id, $course->get_id())) {
            Repository::enroll($user_id, $course->get_id(), self::enrollment_source($course));
        }

        Repository::save_lesson_progress($user_id, $course->get_id(), $lesson->get_id(), $status, $score, $data);

        Repository::touch_enrollment($user_id, $course->get_id());

        if ($status != 'completed' || $was_completed) return;

        do_action('ppress_lms_lesson_completed', $user_id, $lesson, $course);

        $progress = self::get_course_progress($user_id, $course);

        if ($progress['total'] > 0 && $progress['completed'] >= $progress['total']) {

            $enrollment = Repository::get_enrollment($user_id, $course->get_id());

            // the update only succeeds once, so the hook fires once even when two lessons are completed at the same time.
            if ($enrollment && $enrollment->status != Repository::STATUS_COMPLETED && Repository::set_enrollment_completed($user_id, $course->get_id())) {
                do_action('ppress_lms_course_completed', $user_id, $course);
            }
        }
    }

    public static function mark_incomplete($user_id, Lesson $lesson)
    {
        $course = $lesson->get_course();

        Repository::delete_lesson_progress_for_user($user_id, $lesson->get_id());

        $enrollment = Repository::get_enrollment($user_id, $course->get_id());

        if ($enrollment && $enrollment->status == Repository::STATUS_COMPLETED) {
            Repository::set_enrollment_completed($user_id, $course->get_id(), false);
        }

        do_action('ppress_lms_lesson_uncompleted', $user_id, $lesson, $course);
    }

    public static function enrollment_source(Course $course)
    {
        return $course->get_access_type() == Course::ACCESS_PAID ? Repository::SOURCE_PLAN : Repository::SOURCE_FREE;
    }
}
