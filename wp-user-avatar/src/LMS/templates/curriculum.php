<?php
/**
 * Course outline: sections and their lessons with the student's status.
 *
 * @var \ProfilePress\Core\LMS\Course $course
 * @var int $user_id
 * @var int $current_lesson_id
 * @var string $context "course" or "sidebar"
 */

use ProfilePress\Core\LMS\Access;
use ProfilePress\Core\LMS\Frontend;
use ProfilePress\Core\LMS\Progress;

if ( ! defined('ABSPATH')) {
    exit;
}

$sections  = $course->get_public_curriculum();
$completed = Progress::get_completed_lesson_ids($user_id, $course->get_id());
$lesson_no = 0;

if (empty($sections)) {
    printf('<p class="ppress-lms-muted">%s</p>', esc_html__('Lessons are on their way. Check back soon.', 'wp-user-avatar'));

    return;
}
?>
<div class="ppress-lms-curriculum ppress-lms-curriculum-<?php echo esc_attr($context); ?>">
    <?php foreach ($sections as $section_index => $section) : ?>
        <?php
        $section_lesson_ids = array_map(function ($lesson) {
            return $lesson->get_id();
        }, $section['lessons']);

        $section_done = count(array_intersect($section_lesson_ids, $completed));

        $open = $context == 'sidebar' ? in_array((int)$current_lesson_id, $section_lesson_ids, true) || count($sections) == 1 : ($section_index == 0 || count($sections) <= 3);

        $section_duration = Frontend::format_duration(array_sum(array_map(function ($lesson) {
            return $lesson->get_duration();
        }, $section['lessons'])));
        ?>
        <details class="ppress-lms-section"<?php echo $open ? ' open' : ''; ?>>
            <summary class="ppress-lms-section-header">
                <span class="ppress-lms-section-title"><?php echo esc_html($section['title']); ?></span>
                <span class="ppress-lms-section-meta">
                    <?php if ($user_id && ! empty($completed)) : ?>
                        <?php printf(esc_html__('%1$s/%2$s', 'wp-user-avatar'), $section_done, count($section['lessons'])); ?>
                    <?php else : ?>
                        <?php printf(esc_html(_n('%d lesson', '%d lessons', count($section['lessons']), 'wp-user-avatar')), count($section['lessons'])); ?>
                    <?php endif; ?>
                    <?php if ($section_duration && $context == 'course') : ?>
                        &bull; <?php echo esc_html($section_duration); ?>
                    <?php endif; ?>
                </span>
                <?php echo Frontend::icon('chevron-down', 18); ?>
            </summary>
            <ol class="ppress-lms-lessons">
                <?php foreach ($section['lessons'] as $lesson) : ?>
                    <?php
                    $lesson_no++;
                    $access       = Access::lesson_access($user_id, $lesson, $course);
                    $is_completed = in_array($lesson->get_id(), $completed, true);
                    $is_current   = $lesson->get_id() == $current_lesson_id;

                    $classes = ['ppress-lms-lesson'];
                    if ($is_completed) $classes[] = 'is-completed';
                    if ($is_current) $classes[] = 'is-current';
                    if ( ! $access['access']) $classes[] = 'is-locked';

                    // locked lessons stay linked in the sidebar so students land on the lock screen with its call to action.
                    $linkable = $access['access'] || $context == 'sidebar';
                    $tag      = $linkable ? 'a' : 'div';
                    ?>
                    <li class="<?php echo esc_attr(implode(' ', $classes)); ?>" data-lesson-id="<?php echo esc_attr($lesson->get_id()); ?>">
                        <<?php echo $tag; ?> class="ppress-lms-lesson-link"<?php echo $linkable ? ' href="' . esc_url($lesson->get_permalink()) . '"' : ''; ?><?php echo $is_current ? ' aria-current="page"' : ''; ?>>
                            <span class="ppress-lms-lesson-status" aria-hidden="true">
                                <?php
                                if ($is_completed) {
                                    echo Frontend::icon('check', 14);
                                } elseif ( ! $access['access']) {
                                    echo Frontend::icon('lock', 14);
                                } else {
                                    echo '<span class="ppress-lms-lesson-number">' . esc_html($lesson_no) . '</span>';
                                }
                                ?>
                            </span>
                            <span class="ppress-lms-lesson-text">
                                <span class="ppress-lms-lesson-title"><?php echo esc_html($lesson->get_title()); ?></span>
                                <span class="ppress-lms-lesson-meta">
                                    <?php echo Frontend::lesson_icon($lesson); ?>
                                    <span><?php echo esc_html(Frontend::lesson_type_label($lesson)); ?></span>
                                    <?php if ($lesson->get_duration()) : ?>
                                        <span>&bull; <?php echo esc_html(Frontend::format_duration($lesson->get_duration())); ?></span>
                                    <?php endif; ?>
                                    <?php if ( ! $access['access'] && ! empty($access['available_at'])) : ?>
                                        <span>&bull; <?php printf(esc_html__('Available %s', 'wp-user-avatar'), esc_html(wp_date('M j', $access['available_at']))); ?></span>
                                    <?php endif; ?>
                                </span>
                            </span>
                            <?php if ($lesson->is_preview() && ! Access::has_course_access($user_id, $course)) : ?>
                                <span class="ppress-lms-badge"><?php esc_html_e('Preview', 'wp-user-avatar'); ?></span>
                            <?php endif; ?>
                            <?php if ($is_completed) : ?>
                                <span class="screen-reader-text"><?php esc_html_e('(completed)', 'wp-user-avatar'); ?></span>
                            <?php endif; ?>
                        </<?php echo $tag; ?>>
                    </li>
                <?php endforeach; ?>
            </ol>
        </details>
    <?php endforeach; ?>
</div>
