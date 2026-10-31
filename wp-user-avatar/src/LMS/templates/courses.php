<?php
/**
 * Course catalog grid.
 *
 * @var \ProfilePress\Core\LMS\Course[] $courses
 * @var int $columns
 * @var int $user_id
 */

use ProfilePress\Core\LMS\Frontend;

if ( ! defined('ABSPATH')) {
    exit;
}

if (empty($courses)) {
    printf('<p class="ppress-lms-muted">%s</p>', esc_html__('No courses available yet.', 'wp-user-avatar'));

    return;
}
?>
<div class="ppress-lms ppress-lms-course-grid alignwide" style="--ppress-lms-columns:<?php echo esc_attr($columns); ?>">
    <?php foreach ($courses as $course) : ?>
        <?php echo Frontend::render('course-card', ['course' => $course, 'user_id' => $user_id, 'show_progress' => false]); ?>
    <?php endforeach; ?>
</div>
