<?php
/**
 * Distraction-free lesson view.
 *
 * Override by copying to your-theme/profilepress/lms/focus-mode.php
 */

use ProfilePress\Core\LMS\Access;
use ProfilePress\Core\LMS\Frontend;
use ProfilePress\Core\LMS\Lesson;
use ProfilePress\Core\LMS\Progress;
use ProfilePress\Core\LMS\Settings;

if ( ! defined('ABSPATH')) {
    exit;
}

the_post();

$lesson   = new Lesson(get_the_ID());
$course   = $lesson->get_course();
$user_id  = get_current_user_id();
$access   = Access::lesson_access($user_id, $lesson, $course);
$progress = Progress::get_course_progress($user_id, $course);

$section_title = '';
foreach ($course->get_public_curriculum() as $section) {
    foreach ($section['lessons'] as $section_lesson) {
        if ($section_lesson->get_id() == $lesson->get_id()) {
            $section_title = $section['title'];
            break 2;
        }
    }
}

$lesson_ids   = $course->get_lesson_ids();
$lesson_index = array_search($lesson->get_id(), $lesson_ids, true);
?><!DOCTYPE html>
<html <?php language_attributes(); ?> data-ppress-lms-theme="<?php echo esc_attr(Settings::focus_theme()); ?>">
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <script>
        // apply the student's saved theme before the page paints, so it doesn't flash.
        try {
            var ppressLmsTheme = localStorage.getItem('ppress_lms_theme');
            if (ppressLmsTheme === 'dark' || ppressLmsTheme === 'light') document.documentElement.setAttribute('data-ppress-lms-theme', ppressLmsTheme);
        } catch (e) {}
    </script>
    <?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<div class="ppress-lms ppress-lms-focus" data-lesson-id="<?php echo esc_attr($lesson->get_id()); ?>" data-course-id="<?php echo esc_attr($course->get_id()); ?>">

    <header class="ppress-lms-focus-header">
        <button type="button" class="ppress-lms-icon-btn ppress-lms-sidebar-toggle" aria-controls="ppress-lms-sidebar" aria-expanded="true">
            <?php echo Frontend::icon('sidebar', 20); ?>
            <span class="screen-reader-text"><?php esc_html_e('Toggle course outline', 'wp-user-avatar'); ?></span>
        </button>

        <a class="ppress-lms-focus-course" href="<?php echo esc_url($course->get_permalink()); ?>">
            <span class="ppress-lms-eyebrow"><?php esc_html_e('Course', 'wp-user-avatar'); ?></span>
            <strong><?php echo esc_html($course->get_title()); ?></strong>
        </a>

        <?php if ($user_id && Access::has_course_access($user_id, $course)) : ?>
            <div class="ppress-lms-focus-progress" aria-live="polite">
                <span class="ppress-lms-progress-text" data-ppress-lms-progress-text>
                    <?php printf(esc_html__('%1$s of %2$s lessons complete', 'wp-user-avatar'), $progress['completed'], $progress['total']); ?>
                </span>
                <div class="ppress-lms-progress" data-ppress-lms-progress-bar><span style="width:<?php echo esc_attr($progress['percent']); ?>%"></span></div>
            </div>
        <?php endif; ?>

        <?php do_action('ppress_lms_focus_header_actions', $lesson, $course, $user_id, $access); ?>

        <button type="button" class="ppress-lms-icon-btn ppress-lms-theme-toggle" data-ppress-lms-theme-toggle>
            <?php echo Frontend::icon('moon', 20); ?><?php echo Frontend::icon('sun', 20); ?>
            <span class="screen-reader-text"><?php esc_html_e('Switch between light and dark', 'wp-user-avatar'); ?></span>
        </button>

        <a class="ppress-lms-btn ppress-lms-btn-ghost ppress-lms-focus-exit" href="<?php echo esc_url($course->get_permalink()); ?>">
            <?php echo Frontend::icon('x', 18); ?>
            <span><?php esc_html_e('Exit', 'wp-user-avatar'); ?></span>
        </a>
    </header>

    <div class="ppress-lms-focus-body">

        <aside id="ppress-lms-sidebar" class="ppress-lms-focus-sidebar" aria-label="<?php esc_attr_e('Course outline', 'wp-user-avatar'); ?>">
            <div class="ppress-lms-sidebar-head">
                <div>
                    <strong><?php esc_html_e('Course outline', 'wp-user-avatar'); ?></strong>
                    <?php if ($user_id && Access::has_course_access($user_id, $course)) : ?>
                        <span class="ppress-lms-muted" data-ppress-lms-progress-percent><?php printf(esc_html__('%s%% complete', 'wp-user-avatar'), $progress['percent']); ?></span>
                    <?php endif; ?>
                </div>
                <button type="button" class="ppress-lms-icon-btn ppress-lms-sidebar-close">
                    <?php echo Frontend::icon('x', 20); ?>
                    <span class="screen-reader-text"><?php esc_html_e('Close course outline', 'wp-user-avatar'); ?></span>
                </button>
            </div>
            <?php echo Frontend::render('curriculum', ['course' => $course, 'user_id' => $user_id, 'current_lesson_id' => $lesson->get_id(), 'context' => 'sidebar']); ?>
        </aside>
        <div class="ppress-lms-sidebar-overlay" hidden></div>

        <main class="ppress-lms-focus-main" id="ppress-lms-main">
            <article class="ppress-lms-lesson-article">
                <header class="ppress-lms-lesson-header">
                    <p class="ppress-lms-eyebrow">
                        <?php if ($section_title) : ?>
                            <span><?php echo esc_html($section_title); ?></span>
                        <?php endif; ?>
                        <?php if ($lesson_index !== false) : ?>
                            <span><?php printf(esc_html__('Lesson %1$s of %2$s', 'wp-user-avatar'), $lesson_index + 1, count($lesson_ids)); ?></span>
                        <?php endif; ?>
                    </p>
                    <h1 class="ppress-lms-lesson-title-heading"><?php echo esc_html($lesson->get_title()); ?></h1>
                    <ul class="ppress-lms-meta">
                        <li><?php echo Frontend::lesson_icon($lesson); ?><?php echo esc_html(Frontend::lesson_type_label($lesson)); ?></li>
                        <?php if ($lesson->get_duration()) : ?>
                            <li><?php echo Frontend::icon('clock', 16); ?><?php echo esc_html(Frontend::format_duration($lesson->get_duration())); ?></li>
                        <?php endif; ?>
                    </ul>
                </header>

                <?php if ($access['access']) : ?>
                    <?php echo Frontend::lesson_body($lesson); ?>
                <?php else : ?>
                    <?php echo Frontend::render('lesson-locked', ['access' => $access, 'course' => $course, 'user_id' => $user_id]); ?>
                <?php endif; ?>

                <?php $discussion = $access['access'] ? apply_filters('ppress_lms_lesson_discussion_html', '', $lesson, $course, $user_id) : ''; ?>
                <?php if ($discussion !== '') : ?>
                    <?php echo $discussion; ?>
                <?php elseif ($access['access'] && (comments_open() || get_comments_number())) : ?>
                    <div class="ppress-lms-comments">
                        <?php
                        // block themes ship no comments.php, so use the core Comments block there.
                        if (function_exists('wp_is_block_theme') && wp_is_block_theme()) {
                            echo do_blocks('<!-- wp:comments {"legacy":true} /-->');
                        } else {
                            comments_template();
                        }
                        ?>
                    </div>
                <?php endif; ?>
            </article>

            <?php echo Frontend::render('lesson-actions', ['lesson' => $lesson, 'course' => $course, 'user_id' => $user_id, 'access' => $access]); ?>
        </main>
    </div>
</div>
<?php wp_footer(); ?>
</body>
</html>
