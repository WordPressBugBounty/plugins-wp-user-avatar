<?php

namespace ProfilePress\Core\LMS\Reports;

use ProfilePress\Core\Base;
use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\Repository;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Aggregate queries behind the course reports.
 */
class Stats
{
    const ACTIVE_DAYS = 30;

    private static function active_since()
    {
        return gmdate('Y-m-d H:i:s', time() - self::ACTIVE_DAYS * DAY_IN_SECONDS);
    }

    /**
     * @return array course ID => ['students' => int, 'completed' => int, 'active' => int]
     */
    public static function enrollment_counts()
    {
        global $wpdb;

        $table = Base::lms_enrollments_db_table();

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT course_id, COUNT(*) AS students, SUM(status = %s) AS completed, SUM(last_activity >= %s) AS active
            FROM $table GROUP BY course_id",
            Repository::STATUS_COMPLETED,
            self::active_since()
        ));

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int)$row->course_id] = [
                'students'  => (int)$row->students,
                'completed' => (int)$row->completed,
                'active'    => (int)$row->active,
            ];
        }

        return $counts;
    }

    /**
     * @param int[]|null $course_ids limit to these courses; null for every course.
     */
    public static function totals($course_ids = null)
    {
        global $wpdb;

        $table = Base::lms_enrollments_db_table();

        $where = '1=1';

        if (is_array($course_ids)) {
            $course_ids = array_filter(array_map('absint', $course_ids)) ?: [0];
            $where      = 'course_id IN (' . implode(',', $course_ids) . ')';
        }

        return [
            'students'    => (int)$wpdb->get_var("SELECT COUNT(DISTINCT user_id) FROM $table WHERE $where"),
            'enrollments' => (int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE $where"),
            'completed'   => (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE $where AND status = %s", Repository::STATUS_COMPLETED)),
            'active'      => (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT user_id) FROM $table WHERE $where AND last_activity >= %s", self::active_since())),
        ];
    }

    /**
     * @return array lesson ID => number of students who completed it.
     */
    public static function lesson_completions($course_id)
    {
        global $wpdb;

        $table = Base::lms_progress_db_table();

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT lesson_id, COUNT(*) AS total FROM $table WHERE course_id = %d AND status = 'completed' GROUP BY lesson_id",
            $course_id
        ));

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int)$row->lesson_id] = (int)$row->total;
        }

        return $counts;
    }

    /**
     * @return array lesson ID => ['takers' => int, 'passed' => int, 'average' => float]
     */
    public static function quiz_stats($course_id)
    {
        global $wpdb;

        $table = Base::lms_progress_db_table();

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT lesson_id, COUNT(*) AS takers, SUM(status = 'completed') AS passed, AVG(score) AS average
            FROM $table WHERE course_id = %d AND score IS NOT NULL GROUP BY lesson_id",
            $course_id
        ));

        $stats = [];

        foreach ($rows as $row) {
            $stats[(int)$row->lesson_id] = [
                'takers'  => (int)$row->takers,
                'passed'  => (int)$row->passed,
                'average' => round((float)$row->average, 1),
            ];
        }

        return $stats;
    }

    /**
     * Average progress across a course's students, from the per-lesson completion counts.
     */
    public static function average_progress(Course $course, $students, $lesson_completions = null)
    {
        $lesson_ids = $course->get_lesson_ids();

        if ($students < 1 || empty($lesson_ids)) return 0;

        $lesson_completions = is_array($lesson_completions) ? $lesson_completions : self::lesson_completions($course->get_id());

        $completed = 0;
        foreach ($lesson_ids as $lesson_id) {
            $completed += min($students, $lesson_completions[$lesson_id] ?? 0);
        }

        return (int)round($completed / ($students * count($lesson_ids)) * 100);
    }

    public static function average_quiz_score($course_id)
    {
        global $wpdb;

        $table = Base::lms_progress_db_table();

        $avg = $wpdb->get_var($wpdb->prepare("SELECT AVG(score) FROM $table WHERE course_id = %d AND score IS NOT NULL", $course_id));

        return is_null($avg) ? null : round((float)$avg, 1);
    }

    /**
     * @return array user ID => number of visible lessons completed.
     */
    public static function completed_lessons_by_user($course_id, $lesson_ids, $user_ids)
    {
        global $wpdb;

        $lesson_ids = array_map('absint', $lesson_ids);
        $user_ids   = array_map('absint', $user_ids);

        if (empty($lesson_ids) || empty($user_ids)) return [];

        $table = Base::lms_progress_db_table();

        $lesson_in = implode(',', $lesson_ids);
        $user_in   = implode(',', $user_ids);

        // the IN lists only contain integers cast with absint() above.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT user_id, COUNT(*) AS total FROM $table
            WHERE course_id = %d AND status = 'completed' AND lesson_id IN ($lesson_in) AND user_id IN ($user_in)
            GROUP BY user_id",
            $course_id
        ));

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int)$row->user_id] = (int)$row->total;
        }

        return $counts;
    }

    public static function count_course_students($course_id, $search = '')
    {
        global $wpdb;

        $table = Base::lms_enrollments_db_table();

        $sql  = "SELECT COUNT(*) FROM $table e INNER JOIN $wpdb->users u ON u.ID = e.user_id WHERE e.course_id = %d";
        $args = [$course_id];

        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $sql  .= " AND (u.user_login LIKE %s OR u.user_email LIKE %s OR u.display_name LIKE %s)";
            array_push($args, $like, $like, $like);
        }

        return (int)$wpdb->get_var($wpdb->prepare($sql, $args));
    }
}
