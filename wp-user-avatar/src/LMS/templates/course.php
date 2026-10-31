<?php
/**
 * Course landing page. Replaces the content of a single course.
 *
 * Override by copying to your-theme/profilepress/lms/course.php
 *
 * @var \ProfilePress\Core\LMS\Course $course
 * @var int $user_id
 * @var string $description
 */

use ProfilePress\Core\LMS\Frontend;

if ( ! defined('ABSPATH')) {
    exit;
}

$lessons     = $course->get_lessons();
$duration    = Frontend::format_duration($course->get_total_duration());
$instructors = $course->get_instructors();
$outcomes    = $course->get_outcomes();
$intro       = $course->get_intro_video();
?>
<div class="ppress-lms ppress-lms-course alignwide" data-course-id="<?php echo esc_attr($course->get_id()); ?>">

    <div class="ppress-lms-course-hero">
        <?php if ($course->get_subtitle()) : ?>
            <p class="ppress-lms-course-subtitle"><?php echo esc_html($course->get_subtitle()); ?></p>
        <?php endif; ?>

        <ul class="ppress-lms-meta">
            <?php if ($course->get_level_label()) : ?>
                <li><?php echo Frontend::icon('bar-chart', 16); ?><?php echo esc_html($course->get_level_label()); ?></li>
            <?php endif; ?>
            <li><?php echo Frontend::icon('book', 16); ?><?php printf(esc_html(_n('%d lesson', '%d lessons', count($lessons), 'wp-user-avatar')), count($lessons)); ?></li>
            <?php if ($duration) : ?>
                <li><?php echo Frontend::icon('clock', 16); ?><?php echo esc_html($duration); ?></li>
            <?php endif; ?>
            <?php do_action('ppress_lms_course_hero_meta', $course, $user_id); ?>
            <?php if ( ! empty($instructors)) : ?>
                <li class="ppress-lms-instructor">
                    <span class="ppress-lms-avatar-stack">
                        <?php foreach (array_slice($instructors, 0, 3) as $instructor) echo get_avatar($instructor->ID, 24); ?>
                    </span>
                    <?php echo esc_html(wp_sprintf_l('%l', wp_list_pluck($instructors, 'display_name'))); ?>
                </li>
            <?php endif; ?>
        </ul>
    </div>

    <?php do_action('ppress_lms_course_before_layout', $course, $user_id); ?>

    <div class="ppress-lms-course-layout">

        <div class="ppress-lms-course-main">

            <?php if ($intro) : ?>
                <div class="ppress-lms-video"><?php echo Frontend::video_embed($intro); ?></div>
            <?php endif; ?>

            <?php if ( ! empty($outcomes)) : ?>
                <div class="ppress-lms-box ppress-lms-outcomes">
                    <h2 class="ppress-lms-h2"><?php esc_html_e('What you’ll learn', 'wp-user-avatar'); ?></h2>
                    <ul>
                        <?php foreach ($outcomes as $outcome) : ?>
                            <li><?php echo Frontend::icon('check', 18); ?><span><?php echo esc_html($outcome); ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if (trim(wp_strip_all_tags($description, true)) !== '' || strpos($description, '<img') !== false) : ?>
                <div class="ppress-lms-course-description">
                    <h2 class="ppress-lms-h2"><?php esc_html_e('About this course', 'wp-user-avatar'); ?></h2>
                    <?php echo $description; ?>
                </div>
            <?php endif; ?>

            <div class="ppress-lms-course-content">
                <div class="ppress-lms-course-content-header">
                    <h2 class="ppress-lms-h2"><?php esc_html_e('Course content', 'wp-user-avatar'); ?></h2>
                    <span class="ppress-lms-muted">
                        <?php
                        $parts   = [];
                        $parts[] = sprintf(_n('%d section', '%d sections', count($course->get_public_curriculum()), 'wp-user-avatar'), count($course->get_public_curriculum()));
                        $parts[] = sprintf(_n('%d lesson', '%d lessons', count($lessons), 'wp-user-avatar'), count($lessons));
                        if ($duration) $parts[] = $duration;
                        echo esc_html(implode(' • ', $parts));
                        ?>
                    </span>
                </div>
                <?php echo Frontend::render('curriculum', ['course' => $course, 'user_id' => $user_id, 'current_lesson_id' => 0, 'context' => 'course']); ?>
            </div>

            <?php if ( ! empty($instructors)) : ?>
                <div class="ppress-lms-course-instructors">
                    <h2 class="ppress-lms-h2"><?php echo esc_html(_n('Your instructor', 'Your instructors', count($instructors), 'wp-user-avatar')); ?></h2>
                    <?php foreach ($instructors as $instructor) : ?>
                        <div class="ppress-lms-instructor-card">
                            <?php echo get_avatar($instructor->ID, 64); ?>
                            <div>
                                <strong><?php echo esc_html($instructor->display_name); ?></strong>
                                <?php if ($instructor->description) : ?>
                                    <div class="ppress-lms-instructor-bio"><?php echo wp_kses_post(wpautop($instructor->description)); ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php do_action('ppress_lms_course_after_content', $course, $user_id); ?>
        </div>

        <aside class="ppress-lms-course-aside">
            <?php echo Frontend::render('enroll-card', ['course' => $course, 'user_id' => $user_id, 'show_media' => ! $intro]); ?>
        </aside>
    </div>
</div>
