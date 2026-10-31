<?php
/**
 * A course card in course grids.
 *
 * @var \ProfilePress\Core\LMS\Course $course
 * @var int $user_id
 * @var bool $show_progress
 */

use ProfilePress\Core\LMS\Access;
use ProfilePress\Core\LMS\Frontend;
use ProfilePress\Core\LMS\Progress;

if ( ! defined('ABSPATH')) {
    exit;
}

$has_access = Access::has_course_access($user_id, $course);
$progress   = $user_id && $has_access ? Progress::get_course_progress($user_id, $course) : false;
$cta        = Frontend::course_cta($user_id, $course);
$thumbnail  = $course->get_thumbnail_url('medium_large');
$duration   = Frontend::format_duration($course->get_total_duration());
$url        = ! empty($show_progress) && ! empty($cta['url']) && $has_access ? $cta['url'] : $course->get_permalink();
?>
<article class="ppress-lms-course-card">
    <a class="ppress-lms-course-card-media" href="<?php echo esc_url($course->get_permalink()); ?>" tabindex="-1" aria-hidden="true">
        <?php if ($thumbnail) : ?>
            <img src="<?php echo esc_url($thumbnail); ?>" alt="" loading="lazy">
        <?php else : ?>
            <span class="ppress-lms-course-card-placeholder"><?php echo Frontend::icon('book', 40); ?></span>
        <?php endif; ?>
    </a>
    <div class="ppress-lms-course-card-body">
        <h3 class="ppress-lms-course-card-title"><a href="<?php echo esc_url($course->get_permalink()); ?>"><?php echo esc_html($course->get_title()); ?></a></h3>
        <?php if (empty($show_progress) && $course->get_excerpt()) : ?>
            <p class="ppress-lms-course-card-excerpt"><?php echo esc_html(wp_trim_words($course->get_excerpt(), 20)); ?></p>
        <?php endif; ?>

        <ul class="ppress-lms-meta">
            <li><?php echo Frontend::icon('book', 14); ?><?php printf(esc_html(_n('%d lesson', '%d lessons', $course->get_lesson_count(), 'wp-user-avatar')), $course->get_lesson_count()); ?></li>
            <?php if ($duration) : ?>
                <li><?php echo Frontend::icon('clock', 14); ?><?php echo esc_html($duration); ?></li>
            <?php endif; ?>
            <?php do_action('ppress_lms_course_card_meta', $course, $user_id); ?>
        </ul>

        <div class="ppress-lms-course-card-footer">
            <?php if ($progress) : ?>
                <div class="ppress-lms-progress-summary">
                    <div class="ppress-lms-progress"><span style="width:<?php echo esc_attr($progress['percent']); ?>%"></span></div>
                    <span class="ppress-lms-muted"><?php printf(esc_html__('%s%% complete', 'wp-user-avatar'), $progress['percent']); ?></span>
                </div>
                <?php if ( ! empty($show_progress) && ! empty($cta['url'])) : ?>
                    <a class="ppress-lms-btn ppress-lms-btn-primary ppress-lms-btn-block" href="<?php echo esc_url($url); ?>"><?php echo esc_html($cta['label']); ?></a>
                <?php endif; ?>
                <?php do_action('ppress_lms_course_card_after_progress', $course, $user_id); ?>
            <?php else : ?>
                <span class="ppress-lms-course-card-price">
                    <?php echo wp_kses_post($cta['price'] ?: ''); ?>
                    <?php if ( ! empty($cta['billing'])) : ?><small><?php echo esc_html($cta['billing']); ?></small><?php endif; ?>
                </span>
                <a class="ppress-lms-link-arrow" href="<?php echo esc_url($course->get_permalink()); ?>"><?php esc_html_e('View course', 'wp-user-avatar'); ?><?php echo Frontend::icon('arrow-right', 16); ?></a>
            <?php endif; ?>
        </div>
    </div>
</article>
