<?php
/**
 * Quiz intro. Questions are loaded by lms.js when the student starts an attempt, so neither the question bank nor the
 * correct answers are ever embedded in the page.
 *
 * @var \ProfilePress\Core\LMS\Lesson $lesson
 * @var int $user_id
 */

use ProfilePress\Core\LMS\Access;
use ProfilePress\Core\LMS\Frontend;
use ProfilePress\Core\LMS\Quizzes\QuizAttempts;
use ProfilePress\Core\LMS\Repository;

if ( ! defined('ABSPATH')) {
    exit;
}

$quiz     = $lesson->get_quiz();
$course   = $lesson->get_course();
$count    = $lesson->get_quiz_question_count();
$previous = $user_id ? Repository::get_lesson_progress($user_id, $lesson->get_id()) : null;

$can_submit = $user_id && Access::has_course_access($user_id, $course);
$status     = $can_submit ? QuizAttempts::status($user_id, $lesson) : null;

if ($count < 1) {
    printf('<p class="ppress-lms-muted">%s</p>', esc_html__('This quiz has no questions yet.', 'wp-user-avatar'));

    return;
}

$facts   = [];
$facts[] = sprintf(_n('%d question', '%d questions', $count, 'wp-user-avatar'), $count);
$facts[] = sprintf(__('%d%% to pass', 'wp-user-avatar'), $quiz['pass_mark']);
if ($quiz['time_limit'] > 0) {
    $facts[] = sprintf(_n('%d minute time limit', '%d minute time limit', $quiz['time_limit'], 'wp-user-avatar'), $quiz['time_limit']);
}
if ($status && ! is_null($status['attempts_left'])) {
    $facts[] = sprintf(_n('%d attempt left', '%d attempts left', $status['attempts_left'], 'wp-user-avatar'), $status['attempts_left']);
}
?>
<div class="ppress-lms-quiz"
     data-lesson-id="<?php echo esc_attr($lesson->get_id()); ?>"
     data-can-submit="<?php echo $can_submit ? '1' : '0'; ?>"
     data-course-url="<?php echo esc_url($course->get_permalink()); ?>">

    <div class="ppress-lms-quiz-intro ppress-lms-card">
        <div class="ppress-lms-quiz-intro-icon"><?php echo Frontend::icon('quiz', 28); ?></div>
        <div>
            <h2 class="ppress-lms-h3"><?php echo esc_html($lesson->get_title()); ?></h2>
            <p class="ppress-lms-muted"><?php echo esc_html(implode(' • ', $facts)); ?></p>
            <?php if ($previous && $previous->score !== null) : ?>
                <p class="ppress-lms-quiz-last <?php echo $previous->status == 'completed' ? 'is-passed' : 'is-failed'; ?>">
                    <?php
                    printf(
                        $previous->status == 'completed' ? esc_html__('You passed with %s%%.', 'wp-user-avatar') : esc_html__('Your last score was %s%%.', 'wp-user-avatar'),
                        esc_html(round((float)$previous->score))
                    );
                    ?>
                </p>
            <?php endif; ?>
            <?php if ($status && ! $status['can_start'] && ! $status['passed']) : ?>
                <p class="ppress-lms-quiz-last <?php echo ! empty($status['pending']) ? 'is-pending' : 'is-failed'; ?>"><?php echo esc_html($status['reason']); ?></p>
            <?php endif; ?>
            <?php
            /**
             * Below the quiz summary, e.g. the grader's feedback on answers marked by hand.
             *
             * @param \ProfilePress\Core\LMS\Lesson $lesson
             * @param int $user_id
             */
            do_action('ppress_lms_quiz_intro_after', $lesson, $user_id);
            ?>
        </div>
        <?php if ($can_submit && $status['can_start']) : ?>
            <button type="button" class="ppress-lms-btn ppress-lms-btn-primary ppress-lms-quiz-start">
                <?php
                if ($status['in_progress']) {
                    esc_html_e('Resume quiz', 'wp-user-avatar');
                } elseif ($previous) {
                    esc_html_e('Retake quiz', 'wp-user-avatar');
                } else {
                    esc_html_e('Start quiz', 'wp-user-avatar');
                }
                ?>
            </button>
        <?php elseif ( ! $user_id) : ?>
            <a class="ppress-lms-btn ppress-lms-btn-primary" href="<?php echo esc_url(ppress_login_url(get_permalink($lesson->get_id()))); ?>"><?php esc_html_e('Sign in to take the quiz', 'wp-user-avatar'); ?></a>
        <?php endif; ?>
    </div>

    <div class="ppress-lms-quiz-stage" hidden></div>
</div>
