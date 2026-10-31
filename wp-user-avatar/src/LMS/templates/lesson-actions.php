<?php
/**
 * Previous / complete / next navigation shown below a lesson.
 *
 * @var \ProfilePress\Core\LMS\Lesson $lesson
 * @var \ProfilePress\Core\LMS\Course $course
 * @var int $user_id
 * @var array $access
 */

use ProfilePress\Core\LMS\Access;
use ProfilePress\Core\LMS\Frontend;
use ProfilePress\Core\LMS\Progress;

if ( ! defined('ABSPATH')) {
    exit;
}

$prev         = $course->get_adjacent_lesson($lesson->get_id(), -1);
$next         = $course->get_adjacent_lesson($lesson->get_id(), 1);
$is_completed = $user_id && Progress::is_lesson_completed($user_id, $lesson->get_id(), $course->get_id());

// students without course access (e.g. on a free preview) can't record progress.
$can_track = $user_id && $access['access'] && Access::has_course_access($user_id, $course);

// quizzes, and lesson types such as assignments, are completed by their own flow rather than this button.
$show_complete = apply_filters('ppress_lms_show_complete_button', $can_track && ! $lesson->is_quiz(), $lesson, $user_id);
?>
<nav class="ppress-lms-lesson-actions" aria-label="<?php esc_attr_e('Lesson navigation', 'wp-user-avatar'); ?>">
    <div class="ppress-lms-lesson-actions-inner">
        <?php if ($prev) : ?>
            <a class="ppress-lms-btn ppress-lms-btn-ghost ppress-lms-nav-prev" href="<?php echo esc_url($prev->get_permalink()); ?>" title="<?php echo esc_attr($prev->get_title()); ?>">
                <?php echo Frontend::icon('arrow-left', 18); ?>
                <span><?php esc_html_e('Previous', 'wp-user-avatar'); ?></span>
            </a>
        <?php else : ?>
            <span class="ppress-lms-nav-spacer"></span>
        <?php endif; ?>

        <?php if ($show_complete) : ?>
            <button type="button"
                    class="ppress-lms-btn <?php echo $is_completed ? 'ppress-lms-btn-success' : 'ppress-lms-btn-primary'; ?> ppress-lms-complete-btn"
                    data-lesson-id="<?php echo esc_attr($lesson->get_id()); ?>"
                    data-completed="<?php echo $is_completed ? '1' : '0'; ?>"
                    data-next-url="<?php echo esc_url($next ? $next->get_permalink() : ''); ?>"
                    aria-pressed="<?php echo $is_completed ? 'true' : 'false'; ?>">
                <?php echo Frontend::icon('check', 18); ?>
                <span><?php
                    if ($is_completed) {
                        esc_html_e('Completed', 'wp-user-avatar');
                    } elseif ($next) {
                        esc_html_e('Complete & continue', 'wp-user-avatar');
                    } else {
                        esc_html_e('Mark as complete', 'wp-user-avatar');
                    }
                    ?></span>
            </button>
        <?php endif; ?>

        <?php if ($next) : ?>
            <a class="ppress-lms-btn ppress-lms-btn-ghost ppress-lms-nav-next" href="<?php echo esc_url($next->get_permalink()); ?>" title="<?php echo esc_attr($next->get_title()); ?>">
                <span><?php esc_html_e('Next', 'wp-user-avatar'); ?></span>
                <?php echo Frontend::icon('arrow-right', 18); ?>
            </a>
        <?php else : ?>
            <a class="ppress-lms-btn ppress-lms-btn-ghost ppress-lms-nav-next" href="<?php echo esc_url($course->get_permalink()); ?>">
                <span><?php esc_html_e('Finish', 'wp-user-avatar'); ?></span>
                <?php echo Frontend::icon('award', 18); ?>
            </a>
        <?php endif; ?>
    </div>
</nav>
