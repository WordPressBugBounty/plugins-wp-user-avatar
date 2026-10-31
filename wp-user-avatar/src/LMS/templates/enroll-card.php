<?php
/**
 * Price, call to action and what the course includes. Used on the course page and by the Course Enroll block.
 *
 * Override by copying to your-theme/profilepress/lms/enroll-card.php
 *
 * @var \ProfilePress\Core\LMS\Course $course
 * @var int $user_id
 * @var bool $show_media whether to show the course image.
 */

use ProfilePress\Core\LMS\Access;
use ProfilePress\Core\LMS\Frontend;
use ProfilePress\Core\LMS\Lesson;
use ProfilePress\Core\LMS\Progress;

if ( ! defined('ABSPATH')) {
    exit;
}

$cta        = Frontend::course_cta($user_id, $course);
$has_access = Access::has_course_access($user_id, $course);
$progress   = $user_id && $has_access ? Progress::get_course_progress($user_id, $course) : false;
$lessons    = $course->get_lessons();
$duration   = Frontend::format_duration($course->get_total_duration());

$quiz_count     = count(array_filter($lessons, function (Lesson $lesson) {
    return $lesson->is_quiz();
}));
$resource_count = array_sum(array_map(function (Lesson $lesson) {
    return count($lesson->get_attachments());
}, $lessons));
?>
<div class="ppress-lms-card ppress-lms-enroll-card">
    <?php if ( ! empty($show_media) && $course->get_thumbnail_url()) : ?>
        <div class="ppress-lms-enroll-card-media">
            <img src="<?php echo esc_url($course->get_thumbnail_url()); ?>" alt="">
        </div>
    <?php endif; ?>

    <div class="ppress-lms-enroll-card-body">

        <?php if ($progress) : ?>
            <div class="ppress-lms-progress-summary">
                <div class="ppress-lms-progress-label">
                    <strong><?php echo esc_html($progress['percent']); ?>%</strong>
                    <span><?php printf(esc_html__('%1$s of %2$s lessons complete', 'wp-user-avatar'), $progress['completed'], $progress['total']); ?></span>
                </div>
                <div class="ppress-lms-progress"><span style="width:<?php echo esc_attr($progress['percent']); ?>%"></span></div>
            </div>
        <?php elseif ( ! empty($cta['price'])) : ?>
            <div class="ppress-lms-price">
                <span class="ppress-lms-price-amount"><?php echo wp_kses_post($cta['price']); ?></span>
                <?php if ( ! empty($cta['billing'])) : ?>
                    <span class="ppress-lms-price-billing"><?php echo esc_html($cta['billing']); ?></span>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ( ! empty($cta['url'])) : ?>
            <a class="ppress-lms-btn ppress-lms-btn-primary ppress-lms-btn-block ppress-lms-btn-lg" href="<?php echo esc_url($cta['url']); ?>">
                <?php echo esc_html($cta['label']); ?>
            </a>
        <?php else : ?>
            <span class="ppress-lms-btn ppress-lms-btn-block ppress-lms-btn-lg ppress-lms-btn-disabled"><?php echo esc_html($cta['label']); ?></span>
        <?php endif; ?>

        <?php if (count($cta['plans']) > 1) : ?>
            <div class="ppress-lms-plan-options">
                <span class="ppress-lms-muted"><?php esc_html_e('Or choose a plan', 'wp-user-avatar'); ?></span>
                <?php foreach ($cta['plans'] as $plan) : ?>
                    <a href="<?php echo esc_url($plan->get_checkout_url()); ?>">
                        <span><?php echo esc_html($plan->get_name()); ?></span>
                        <strong><?php echo wp_kses_post(ppress_display_amount($plan->get_price())); ?></strong>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php foreach ($cta['secondary'] as $secondary) : ?>
            <a class="ppress-lms-secondary-link" href="<?php echo esc_url($secondary['url']); ?>"><?php echo esc_html($secondary['label']); ?></a>
        <?php endforeach; ?>

        <?php do_action('ppress_lms_enroll_card_notes', $course, $user_id, $cta); ?>

        <div class="ppress-lms-includes">
            <strong><?php esc_html_e('This course includes', 'wp-user-avatar'); ?></strong>
            <ul>
                <li><?php echo Frontend::icon('book', 16); ?><?php printf(esc_html(_n('%d lesson', '%d lessons', count($lessons), 'wp-user-avatar')), count($lessons)); ?></li>
                <?php if ($duration) : ?>
                    <li><?php echo Frontend::icon('clock', 16); ?><?php printf(esc_html__('%s of content', 'wp-user-avatar'), esc_html($duration)); ?></li>
                <?php endif; ?>
                <?php if ($quiz_count) : ?>
                    <li><?php echo Frontend::icon('quiz', 16); ?><?php printf(esc_html(_n('%d quiz', '%d quizzes', $quiz_count, 'wp-user-avatar')), $quiz_count); ?></li>
                <?php endif; ?>
                <?php if ($resource_count) : ?>
                    <li><?php echo Frontend::icon('download', 16); ?><?php printf(esc_html(_n('%d downloadable resource', '%d downloadable resources', $resource_count, 'wp-user-avatar')), $resource_count); ?></li>
                <?php endif; ?>
                <li><?php echo Frontend::icon('smartphone', 16); ?><?php esc_html_e('Learn on any device', 'wp-user-avatar'); ?></li>
            </ul>
        </div>
    </div>
</div>
