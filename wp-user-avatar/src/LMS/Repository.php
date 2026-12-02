<?php

namespace ProfilePress\Core\LMS;

use ProfilePress\Core\Base;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Database access for course enrollments and lesson progress.
 */
class Repository
{
    const STATUS_ACTIVE = 'active';
    const STATUS_COMPLETED = 'completed';

    const SOURCE_PLAN = 'plan';
    const SOURCE_MANUAL = 'manual';
    const SOURCE_FREE = 'free';

    /** @var array per-request cache of user course progress */
    private static $progress_cache = [];

    /** @var array per-request cache of enrollment rows */
    private static $enrollment_cache = [];

    private static function now()
    {
        return current_time('mysql', true);
    }

    /**
     * @return object|null
     */
    public static function get_enrollment($user_id, $course_id)
    {
        global $wpdb;

        $key = absint($user_id) . '_' . absint($course_id);

        if ( ! array_key_exists($key, self::$enrollment_cache)) {

            $table = Base::lms_enrollments_db_table();

            self::$enrollment_cache[$key] = $wpdb->get_row(
                $wpdb->prepare("SELECT * FROM $table WHERE user_id = %d AND course_id = %d", $user_id, $course_id)
            );
        }

        return self::$enrollment_cache[$key];
    }

    /**
     * Creates an enrollment if one doesn't exist yet.
     *
     * @return bool true if a new enrollment was created.
     */
    public static function enroll($user_id, $course_id, $source = self::SOURCE_PLAN)
    {
        global $wpdb;

        self::$enrollment_cache = [];

        $user_id   = absint($user_id);
        $course_id = absint($course_id);

        if ( ! $user_id || ! $course_id) return false;

        $existing = self::get_enrollment($user_id, $course_id);

        if ($existing) {
            // a manual enrollment granted by an admin is the stronger record, keep it.
            if ($source == self::SOURCE_MANUAL && $existing->source != self::SOURCE_MANUAL) {
                $wpdb->update(Base::lms_enrollments_db_table(), ['source' => self::SOURCE_MANUAL], ['id' => $existing->id], ['%s'], ['%d']);
                self::$enrollment_cache = [];
            }

            do_action('ppress_lms_user_reenrolled', $user_id, $course_id, $source);

            return false;
        }

        $result = $wpdb->insert(
            Base::lms_enrollments_db_table(),
            [
                'user_id'       => $user_id,
                'course_id'     => $course_id,
                'status'        => self::STATUS_ACTIVE,
                'source'        => sanitize_key($source),
                'enrolled_at'   => self::now(),
                'last_activity' => self::now()
            ],
            ['%d', '%d', '%s', '%s', '%s', '%s']
        );

        self::$enrollment_cache = [];

        if ($result) {
            do_action('ppress_lms_user_enrolled', $user_id, $course_id, $source);
        }

        return (bool)$result;
    }

    public static function unenroll($user_id, $course_id, $delete_progress = false)
    {
        global $wpdb;

        self::$enrollment_cache = [];

        self::$progress_cache = [];

        $wpdb->delete(Base::lms_enrollments_db_table(), ['user_id' => $user_id, 'course_id' => $course_id], ['%d', '%d']);

        if ($delete_progress) {
            $wpdb->delete(Base::lms_progress_db_table(), ['user_id' => $user_id, 'course_id' => $course_id], ['%d', '%d']);
        }

        do_action('ppress_lms_user_unenrolled', $user_id, $course_id);
    }

    public static function touch_enrollment($user_id, $course_id)
    {
        global $wpdb;

        self::$enrollment_cache = [];

        $wpdb->update(
            Base::lms_enrollments_db_table(),
            ['last_activity' => self::now()],
            ['user_id' => $user_id, 'course_id' => $course_id],
            ['%s'],
            ['%d', '%d']
        );
    }

    /**
     * @return bool whether the status changed. Only one of two requests completing the course at the same time gets
     *              true, so what follows a completion happens once.
     */
    public static function set_enrollment_completed($user_id, $course_id, $completed = true)
    {
        global $wpdb;

        self::$enrollment_cache = [];

        $table = Base::lms_enrollments_db_table();

        if ($completed) {
            $changed = $wpdb->query($wpdb->prepare(
                "UPDATE $table SET status = %s, completed_at = %s WHERE user_id = %d AND course_id = %d AND status != %s",
                self::STATUS_COMPLETED, self::now(), $user_id, $course_id, self::STATUS_COMPLETED
            ));
        } else {
            $changed = $wpdb->update($table, ['status' => self::STATUS_ACTIVE, 'completed_at' => null], ['user_id' => $user_id, 'course_id' => $course_id], ['%s', '%s'], ['%d', '%d']);
        }

        self::$enrollment_cache = [];

        return $changed > 0;
    }

    public static function count_enrollments($course_id)
    {
        global $wpdb;

        $table = Base::lms_enrollments_db_table();

        return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(id) FROM $table WHERE course_id = %d", $course_id));
    }

    /**
     * @return object[]
     */
    public static function get_course_enrollments($course_id, $limit = 50, $offset = 0, $search = '')
    {
        global $wpdb;

        $table = Base::lms_enrollments_db_table();

        $sql  = "SELECT e.* FROM $table e INNER JOIN $wpdb->users u ON u.ID = e.user_id WHERE e.course_id = %d";
        $args = [$course_id];

        if ( ! empty($search)) {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $sql  .= " AND (u.user_login LIKE %s OR u.user_email LIKE %s OR u.display_name LIKE %s)";
            array_push($args, $like, $like, $like);
        }

        $sql .= " ORDER BY e.enrolled_at DESC LIMIT %d OFFSET %d";
        array_push($args, $limit, $offset);

        return $wpdb->get_results($wpdb->prepare($sql, $args));
    }

    /**
     * Enrollments of a course in ID order, for walking through every student in batches.
     *
     * @return object[]
     */
    public static function get_course_enrollments_after($course_id, $after_id = 0, $limit = 50)
    {
        global $wpdb;

        $table = Base::lms_enrollments_db_table();

        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $table WHERE course_id = %d AND id > %d ORDER BY id ASC LIMIT %d",
            $course_id, $after_id, $limit
        ));
    }

    /**
     * @return object[]
     */
    /**
     * Turns a course's free enrollments into manual ones, so the students keep access when the course becomes paid.
     *
     * @return int number of enrollments kept.
     */
    public static function keep_free_enrollments($course_id)
    {
        global $wpdb;

        self::$enrollment_cache = [];

        return (int)$wpdb->update(
            Base::lms_enrollments_db_table(),
            ['source' => self::SOURCE_MANUAL],
            ['course_id' => absint($course_id), 'source' => self::SOURCE_FREE],
            ['%s'],
            ['%d', '%s']
        );
    }

    /**
     * A subscription's orders, read fresh. (OrderRepository keeps results for the request too, but forgets them when an
     * order is saved through it; this also sees changes written another way.)
     *
     * @return object[] rows with status and total.
     */
    public static function get_subscription_orders($subscription_id)
    {
        global $wpdb;

        $table = Base::orders_db_table();

        return $wpdb->get_results($wpdb->prepare("SELECT status, total FROM $table WHERE subscription_id = %d", $subscription_id));
    }

    public static function get_user_enrollments($user_id)
    {
        global $wpdb;

        $table = Base::lms_enrollments_db_table();

        return $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM $table WHERE user_id = %d ORDER BY last_activity DESC, enrolled_at DESC", $user_id)
        );
    }

    /**
     * @return array lesson ID => progress row.
     */
    public static function get_user_course_progress($user_id, $course_id)
    {
        global $wpdb;

        $key = $user_id . '_' . $course_id;

        if ( ! isset(self::$progress_cache[$key])) {

            $table = Base::lms_progress_db_table();

            $rows = $wpdb->get_results(
                $wpdb->prepare("SELECT * FROM $table WHERE user_id = %d AND course_id = %d", $user_id, $course_id)
            );

            self::$progress_cache[$key] = [];

            foreach ($rows as $row) {
                self::$progress_cache[$key][(int)$row->lesson_id] = $row;
            }
        }

        return self::$progress_cache[$key];
    }

    /**
     * @return object|null
     */
    public static function get_lesson_progress($user_id, $lesson_id)
    {
        global $wpdb;

        $table = Base::lms_progress_db_table();

        return $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM $table WHERE user_id = %d AND lesson_id = %d", $user_id, $lesson_id)
        );
    }

    /**
     * @param string $status "completed" or "failed" (quiz not passed).
     * @param float|null $score
     * @param array $data
     */
    public static function save_lesson_progress($user_id, $course_id, $lesson_id, $status = 'completed', $score = null, $data = [])
    {
        global $wpdb;

        $table = Base::lms_progress_db_table();

        self::$progress_cache = [];

        $existing = self::get_lesson_progress($user_id, $lesson_id);

        $row = [
            'user_id'      => absint($user_id),
            'course_id'    => absint($course_id),
            'lesson_id'    => absint($lesson_id),
            'status'       => sanitize_key($status),
            'score'        => $score,
            'data'         => ! empty($data) ? wp_json_encode($data) : null,
            'completed_at' => self::now()
        ];

        $formats = ['%d', '%d', '%d', '%s', '%f', '%s', '%s'];

        if ($existing) {
            // never downgrade a completed lesson (e.g. a passed quiz retaken and failed).
            if ($existing->status == 'completed' && $status != 'completed') {
                return;
            }

            // keep the best score when a passed quiz is retaken and passed again.
            if ($existing->status == 'completed' && ! is_null($score) && ! is_null($existing->score) && (float)$existing->score > (float)$score) {
                $row['score'] = $existing->score;
                $row['data']  = $existing->data;
            }

            $wpdb->update($table, $row, ['id' => $existing->id], $formats, ['%d']);
        } else {
            $wpdb->insert($table, $row, $formats);
        }
    }

    public static function delete_lesson_progress_for_user($user_id, $lesson_id)
    {
        global $wpdb;

        self::$progress_cache = [];

        $wpdb->delete(Base::lms_progress_db_table(), ['user_id' => $user_id, 'lesson_id' => $lesson_id], ['%d', '%d']);
    }

    public static function delete_lesson_progress($lesson_id)
    {
        global $wpdb;

        $wpdb->delete(Base::lms_progress_db_table(), ['lesson_id' => $lesson_id], ['%d']);
    }

    public static function delete_course_data($course_id)
    {
        global $wpdb;

        self::$enrollment_cache = [];

        $wpdb->delete(Base::lms_progress_db_table(), ['course_id' => $course_id], ['%d']);
        $wpdb->delete(Base::lms_enrollments_db_table(), ['course_id' => $course_id], ['%d']);
    }

    public static function delete_user_data($user_id)
    {
        global $wpdb;

        self::$enrollment_cache = [];

        $wpdb->delete(Base::lms_progress_db_table(), ['user_id' => $user_id], ['%d']);
        $wpdb->delete(Base::lms_enrollments_db_table(), ['user_id' => $user_id], ['%d']);
    }
}
