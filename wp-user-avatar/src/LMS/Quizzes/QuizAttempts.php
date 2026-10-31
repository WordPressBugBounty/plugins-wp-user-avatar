<?php

namespace ProfilePress\Core\LMS\Quizzes;

use ProfilePress\Core\LMS\Access;
use ProfilePress\Core\LMS\Ajax;
use ProfilePress\Core\LMS\Lesson;
use ProfilePress\Core\LMS\Progress;
use ProfilePress\Core\LMS\Repository;
use ProfilePress\Core\LMS\UserMeta;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Quiz attempts.
 *
 * Starting a quiz creates an attempt that fixes which questions the student gets (a random subset when the quiz draws
 * from a question bank) and when it started. Questions are only sent to the browser when an attempt starts, the
 * attempt survives page reloads so random questions can't be re-rolled and timers keep running, and submissions are
 * graded against the attempt's questions only.
 */
class QuizAttempts
{
    const USER_META_PREFIX = '_ppress_lms_quiz_';

    /** lesson progress status of a submitted quiz with answers waiting to be marked by hand. */
    const STATUS_PENDING = 'pending';

    /** seconds allowed after the time limit for the submission to arrive. */
    const GRACE_PERIOD = 60;

    public function __construct()
    {
        add_action('wp_ajax_ppress_lms_quiz_start', [$this, 'start']);
        add_action('wp_ajax_ppress_lms_submit_quiz', [$this, 'submit']);
    }

    /**
     * @return array ['attempts' => int, 'current' => array|null]
     */
    public static function get_state($user_id, $lesson_id)
    {
        $state = UserMeta::get($user_id, self::USER_META_PREFIX . $lesson_id, true);

        return wp_parse_args(is_array($state) ? $state : [], ['attempts' => 0, 'current' => null]);
    }

    /**
     * Ends the attempt in progress and counts it, atomically: only one request can claim a given attempt.
     *
     * @return array|false [the claimed attempt, the new state], or false when there is no attempt to claim.
     */
    public static function claim_attempt($user_id, $lesson_id)
    {
        global $wpdb;

        $key = UserMeta::key(self::USER_META_PREFIX . $lesson_id);
        $raw = $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s LIMIT 1", $user_id, $key));

        if (is_null($raw)) return false;

        $state = wp_parse_args((array)maybe_unserialize($raw), ['attempts' => 0, 'current' => null]);

        if (empty($state['current']['questions'])) return false;

        $attempt           = $state['current'];
        $state['attempts'] = (int)$state['attempts'] + 1;
        $state['current']  = null;

        // compare-and-swap on the stored value.
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE $wpdb->usermeta SET meta_value = %s WHERE user_id = %d AND meta_key = %s AND meta_value = %s",
            maybe_serialize($state), $user_id, $key, $raw
        ));

        wp_cache_delete($user_id, 'user_meta');

        return $updated ? [$attempt, $state] : false;
    }

    private static function save_state($user_id, $lesson_id, $state)
    {
        UserMeta::update($user_id, self::USER_META_PREFIX . $lesson_id, $state);
    }

    /**
     * Whether the student may start (or resume) an attempt, and why not.
     *
     * @return array ['can_start' => bool, 'reason' => string, 'attempts_used' => int, 'attempts_left' => int|null, 'passed' => bool,
     *               'in_progress' => bool, 'pending' => bool (answers waiting to be marked by hand)]
     */
    public static function status($user_id, Lesson $lesson)
    {
        $quiz     = $lesson->get_quiz();
        $state    = self::get_state($user_id, $lesson->get_id());
        $progress = Repository::get_lesson_progress($user_id, $lesson->get_id());
        $passed   = $progress && $progress->status == 'completed';
        $pending  = $progress && $progress->status == self::STATUS_PENDING;
        $max      = (int)$quiz['max_attempts'];

        $status = [
            'can_start'     => true,
            'reason'        => '',
            'attempts_used' => (int)$state['attempts'],
            'attempts_left' => $max > 0 ? max(0, $max - (int)$state['attempts']) : null,
            'passed'        => $passed,
            'in_progress'   => ! empty($state['current']) && ! self::is_expired($state['current'], $quiz),
            'pending'       => $pending,
        ];

        if ($status['in_progress']) return $status;

        if ($pending) {
            $status['can_start'] = false;
            $status['reason']    = __('Your answers are waiting to be graded. You\'ll be emailed when they are.', 'wp-user-avatar');
        } elseif ($passed && $quiz['allow_retake'] != 'yes') {
            $status['can_start'] = false;
            $status['reason']    = __('You have already passed this quiz.', 'wp-user-avatar');
        } elseif ($max > 0 && $state['attempts'] >= $max) {
            $status['can_start'] = false;
            $status['reason']    = __('You have used all your attempts for this quiz.', 'wp-user-avatar');
        }

        return apply_filters('ppress_lms_quiz_attempt_status', $status, $user_id, $lesson);
    }

    private static function is_expired($attempt, $quiz)
    {
        $limit = (int)$quiz['time_limit'] * MINUTE_IN_SECONDS;

        return $limit > 0 && time() > (int)$attempt['started'] + $limit + self::GRACE_PERIOD;
    }

    /**
     * @return Lesson
     */
    private function verify_request()
    {
        check_ajax_referer(Ajax::FRONTEND_NONCE, 'nonce');

        $user_id = get_current_user_id();
        $lesson  = new Lesson(absint($_POST['lesson_id'] ?? 0));

        if ( ! $lesson->exists() || ! $lesson->is_quiz()) {
            wp_send_json_error(['message' => esc_html__('Quiz not found.', 'wp-user-avatar')], 404);
        }

        // free previews can be viewed by anyone, but only students with course access take quizzes.
        if ( ! Access::can_view_lesson($user_id, $lesson) || ! Access::has_course_access($user_id, $lesson->get_course()) || ! Access::lesson_password_ok($user_id, $lesson)) {
            wp_send_json_error(['message' => esc_html__('You do not have access to this lesson.', 'wp-user-avatar')], 403);
        }

        return $lesson;
    }

    /**
     * @return array questions of the quiz keyed by ID.
     */
    private static function questions_by_id($quiz)
    {
        $questions = [];

        foreach ($quiz['questions'] as $question) {
            $questions[$question['id']] = $question;
        }

        return $questions;
    }

    public function start()
    {
        $lesson  = $this->verify_request();
        $user_id = get_current_user_id();
        $quiz    = $lesson->get_quiz();

        if (empty($quiz['questions'])) {
            wp_send_json_error(['message' => esc_html__('This quiz has no questions yet.', 'wp-user-avatar')]);
        }

        $status = self::status($user_id, $lesson);

        if ( ! $status['can_start']) {
            wp_send_json_error(['message' => $status['reason']]);
        }

        $state     = self::get_state($user_id, $lesson->get_id());
        $by_id     = self::questions_by_id($quiz);
        $attempt   = $state['current'];
        $is_resume = $status['in_progress'] && ! empty($attempt['questions']);

        if ( ! $is_resume) {

            // an attempt left to run out of time counts as used, so starting again can't re-roll the questions for free.
            if ( ! empty($attempt['questions'])) {
                $state['attempts'] = (int)$state['attempts'] + 1;

                $max = (int)$quiz['max_attempts'];
                if ($max > 0 && $state['attempts'] >= $max) {
                    $state['current'] = null;
                    self::save_state($user_id, $lesson->get_id(), $state);
                    wp_send_json_error(['message' => esc_html__('You have used all your attempts for this quiz.', 'wp-user-avatar')]);
                }
            }

            $ids = array_keys($by_id);

            $count = (int)$quiz['random_count'];

            if ($count > 0 && $count < count($ids)) {
                shuffle($ids);
                $ids = array_slice($ids, 0, $count);
            }

            $attempt = [
                'questions' => array_values($ids),
                'started'   => time(),
                // ids the player gets for matching choices and ordering items, so they don't reveal the answer.
                'tokens'    => [],
            ];

            foreach ($attempt['questions'] as $id) {
                $tokens = Quiz::answer_tokens($by_id[$id]);
                if ($tokens) $attempt['tokens'][$id] = $tokens;
            }

            $state['current'] = $attempt;
            self::save_state($user_id, $lesson->get_id(), $state);
        }

        $questions = [];

        foreach ($attempt['questions'] as $id) {
            if (isset($by_id[$id])) {
                $questions[] = Quiz::public_question($by_id[$id], $quiz['shuffle'] == 'yes', $attempt['tokens'][$id] ?? []);
            }
        }

        $limit = (int)$quiz['time_limit'] * MINUTE_IN_SECONDS;

        wp_send_json_success([
            'questions'     => $questions,
            'pass_mark'     => (int)$quiz['pass_mark'],
            'time_limit'    => $limit,
            'time_left'     => $limit > 0 ? max(0, $attempt['started'] + $limit - time()) : 0,
            'resumed'       => $is_resume,
            'attempt'       => (int)$state['attempts'] + 1,
            'max_attempts'  => (int)$quiz['max_attempts'],
        ]);
    }

    public function submit()
    {
        $lesson  = $this->verify_request();
        $user_id = get_current_user_id();
        $course  = $lesson->get_course();
        $quiz    = $lesson->get_quiz();
        // claim the attempt before grading, so parallel submissions of one attempt can't each be graded.
        $claimed = self::claim_attempt($user_id, $lesson->get_id());

        if ( ! $claimed) {
            wp_send_json_error(['message' => esc_html__('Your quiz session has ended. Please start the quiz again.', 'wp-user-avatar')]);
        }

        [$attempt, $state] = $claimed;

        $by_id     = self::questions_by_id($quiz);
        $questions = [];

        foreach ($attempt['questions'] as $id) {
            if (isset($by_id[$id])) $questions[] = $by_id[$id];
        }

        $answers = json_decode(wp_unslash($_POST['answers'] ?? '{}'), true);
        $answers = is_array($answers) ? $answers : [];

        foreach ($questions as $question) {
            if (isset($answers[$question['id']], $attempt['tokens'][$question['id']])) {
                $answers[$question['id']] = Quiz::untokenize_answer($question, $answers[$question['id']], $attempt['tokens'][$question['id']]);
            }
        }

        $timed_out = self::is_expired($attempt, $quiz);

        // a submission arriving well after the time limit is graded as unanswered.
        $grade = Quiz::grade($questions, $timed_out ? [] : $answers, $quiz['pass_mark']);

        // answers marked by hand later leave the quiz pending: no score yet, and the lessons after it stay locked in
        // courses taken in order. Whoever marks them saves the final result (see the WrittenAnswers module).
        $is_pending = $grade['pending'] > 0;

        Progress::mark_complete(
            $user_id,
            $lesson,
            $is_pending ? null : $grade['score'],
            ['answers' => $answers, 'correct' => $grade['correct'], 'total' => $grade['total'], 'attempt' => $state['attempts']],
            $is_pending ? self::STATUS_PENDING : ($grade['passed'] ? 'completed' : 'failed')
        );

        do_action('ppress_lms_quiz_submitted', $user_id, $lesson, $grade, (int)$state['attempts'], $questions);

        $status = self::status($user_id, $lesson);

        $response = [
            'score'         => $grade['score'],
            'correct'       => $grade['correct'],
            'total'         => $grade['total'],
            'pending'       => $grade['pending'],
            'passed'        => $grade['passed'],
            'pass_mark'     => (int)$quiz['pass_mark'],
            'timed_out'     => $timed_out,
            'progress'      => Progress::get_course_progress($user_id, $course),
            'can_retake'    => $status['can_start'],
            'attempts_left' => $status['attempts_left'],
        ];

        // per-question results would let students solve the quiz by resubmitting, so they're only revealed
        // after a pass and only when the quiz is set to show answers.
        if ($quiz['show_answers'] == 'yes' && $grade['passed']) {
            $response['results'] = self::review($questions, $grade['results']);
        }

        $next                 = $course->get_adjacent_lesson($lesson->get_id());
        $response['next_url'] = $next ? $next->get_permalink() : '';

        wp_send_json_success($response);
    }

    /**
     * Review data for the results screen, with answers expressed as text so the player doesn't need the key.
     */
    private static function review($questions, $results)
    {
        $review = [];

        foreach ($questions as $question) {

            $result = $results[$question['id']];

            $item = [
                'correct'     => $result['correct'],
                'explanation' => $result['explanation'],
                'given'       => $result['given'],
                'expected'    => $result['expected'],
            ];

            switch ($question['type']) {
                case 'fill_blank':
                    $item['answer_text'] = [$question['answers'][0]];
                    break;
                case 'matching':
                    $item['answer_text'] = array_map(function ($pair) {
                        return $pair['left'] . ' → ' . $pair['right'];
                    }, $question['pairs']);
                    break;
                case 'ordering':
                    $item['answer_text'] = $question['items'];
                    break;
            }

            $review[$question['id']] = $item;
        }

        return $review;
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
