<?php
/**
 * Courses the current student is enrolled in.
 *
 * @var int $user_id
 * @var int $columns
 */

use ProfilePress\Core\LMS\Frontend;
use ProfilePress\Core\LMS\PostTypes;
use ProfilePress\Core\LMS\Shortcodes;

if ( ! defined('ABSPATH')) {
    exit;
}

$courses = Shortcodes::get_user_courses($user_id);

if (empty($courses)) : ?>
    <div class="ppress-lms ppress-lms-empty">
        <?php echo Frontend::icon('book', 32); ?>
        <p><?php esc_html_e('You are not enrolled in any course yet.', 'wp-user-avatar'); ?></p>
        <a class="ppress-lms-btn ppress-lms-btn-primary" href="<?php echo esc_url(get_post_type_archive_link(PostTypes::COURSE)); ?>"><?php esc_html_e('Browse courses', 'wp-user-avatar'); ?></a>
    </div>
    <?php return; endif; ?>

<div class="ppress-lms ppress-lms-course-grid ppress-lms-my-courses" style="--ppress-lms-columns:<?php echo esc_attr($columns); ?>">
    <?php foreach ($courses as $course) : ?>
        <?php echo Frontend::render('course-card', ['course' => $course, 'user_id' => $user_id, 'show_progress' => true]); ?>
    <?php endforeach; ?>
</div>
