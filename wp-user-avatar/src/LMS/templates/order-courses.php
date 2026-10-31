<?php
/**
 * The courses a purchase unlocked, on the payment success page and the order in My Account.
 *
 * Override in your-theme/profilepress/lms/order-courses.php
 *
 * @var \ProfilePress\Core\LMS\Course[] $courses
 * @var int $user_id
 */

use ProfilePress\Core\LMS\Progress;

if ( ! defined('ABSPATH')) {
    exit;
}
?>
<div class="ppress-lms ppress-lms-order-courses">
    <h3><?php echo esc_html(_n('Start your course', 'Start your courses', count($courses), 'wp-user-avatar')); ?></h3>
    <ul>
        <?php foreach ($courses as $course) :
            $progress = Progress::get_course_progress($user_id, $course);
            $started = $progress['completed'] > 0;
            ?>
            <li>
                <a class="ppress-lms-order-course-title" href="<?php echo esc_url($course->get_permalink()); ?>"><?php echo esc_html($course->get_title()); ?></a>
                <a class="ppress-lms-btn ppress-lms-btn-primary" href="<?php echo esc_url($course->get_permalink()); ?>"><?php echo $started ? esc_html__('Continue course', 'wp-user-avatar') : esc_html__('Start course', 'wp-user-avatar'); ?></a>
            </li>
        <?php endforeach; ?>
    </ul>
</div>
