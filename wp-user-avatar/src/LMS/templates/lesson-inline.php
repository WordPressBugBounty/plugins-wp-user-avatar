<?php
/**
 * Lesson rendered inside the theme layout when focus mode is disabled.
 *
 * @var \ProfilePress\Core\LMS\Lesson $lesson
 * @var \ProfilePress\Core\LMS\Course $course
 * @var int $user_id
 * @var string $content
 */

use ProfilePress\Core\LMS\Access;
use ProfilePress\Core\LMS\Frontend;
use ProfilePress\Core\LMS\Progress;

if ( ! defined('ABSPATH')) {
    exit;
}

$access = Access::lesson_access($user_id, $lesson, $course);
?>
<div class="ppress-lms ppress-lms-lesson-inline" data-lesson-id="<?php echo esc_attr($lesson->get_id()); ?>" data-course-id="<?php echo esc_attr($course->get_id()); ?>">

    <?php if ($course->exists()) : ?>
        <p class="ppress-lms-breadcrumb">
            <a href="<?php echo esc_url($course->get_permalink()); ?>"><?php echo Frontend::icon('chevron-left', 16); ?><?php echo esc_html($course->get_title()); ?></a>
        </p>
    <?php endif; ?>

    <?php if ($access['access']) : ?>
        <?php echo Frontend::lesson_body($lesson, $content); ?>
    <?php else : ?>
        <?php echo Frontend::render('lesson-locked', ['access' => $access, 'course' => $course, 'user_id' => $user_id]); ?>
    <?php endif; ?>

    <?php if ($course->exists()) : ?>
        <?php echo Frontend::render('lesson-actions', ['lesson' => $lesson, 'course' => $course, 'user_id' => $user_id, 'access' => $access]); ?>

        <div class="ppress-lms-box">
            <h2 class="ppress-lms-h3"><?php esc_html_e('Course content', 'wp-user-avatar'); ?></h2>
            <?php echo Frontend::render('curriculum', ['course' => $course, 'user_id' => $user_id, 'current_lesson_id' => $lesson->get_id(), 'context' => 'sidebar']); ?>
        </div>
    <?php endif; ?>
</div>
