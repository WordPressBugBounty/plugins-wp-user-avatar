<?php
/**
 * @var \ProfilePress\Core\LMS\Course $course
 * @var \WP_User $student
 * @var array $progress
 * @var array $rows lesson ID => progress row
 * @var object|null $enrollment
 * @var array $sections
 */

use ProfilePress\Core\LMS\Frontend;
use ProfilePress\Core\LMS\Reports\ReportsPage;

if ( ! defined('ABSPATH')) {
    exit;
}
?>
<p class="plr-breadcrumb">
    <a href="<?php echo esc_url(ReportsPage::url()); ?>"><?php esc_html_e('All courses', 'wp-user-avatar'); ?></a> &rsaquo;
    <a href="<?php echo esc_url(ReportsPage::url(['course' => $course->get_id()])); ?>"><?php echo esc_html($course->get_title()); ?></a>
</p>

<div class="plr-card plr-student-header">
    <?php echo get_avatar($student->ID, 64); ?>
    <div class="plr-student-info">
        <h1 class="plr-title"><?php echo esc_html($student->display_name); ?></h1>
        <p>
            <a href="mailto:<?php echo esc_attr($student->user_email); ?>"><?php echo esc_html($student->user_email); ?></a>
            &middot; <a href="<?php echo esc_url(get_edit_user_link($student->ID)); ?>"><?php esc_html_e('Edit user', 'wp-user-avatar'); ?></a>
        </p>
        <p class="description">
            <?php if ($enrollment) : ?>
                <?php printf(esc_html__('Enrolled %s', 'wp-user-avatar'), esc_html(wp_date(get_option('date_format'), strtotime($enrollment->enrolled_at . ' UTC')))); ?>
                <?php if ($enrollment->last_activity) : ?>
                    &middot; <?php printf(esc_html__('Last active %s ago', 'wp-user-avatar'), esc_html(human_time_diff(strtotime($enrollment->last_activity . ' UTC')))); ?>
                <?php endif; ?>
            <?php else : ?>
                <?php esc_html_e('Not enrolled in this course.', 'wp-user-avatar'); ?>
            <?php endif; ?>
        </p>
    </div>
    <div class="plr-student-progress">
        <strong><?php echo esc_html($progress['percent']); ?>%</strong>
        <?php echo ReportsPage::bar($progress['completed'], $progress['total'], sprintf(__('%1$s of %2$s lessons', 'wp-user-avatar'), $progress['completed'], $progress['total'])); ?>
        <span class="description"><?php printf(esc_html__('%1$s of %2$s lessons complete', 'wp-user-avatar'), $progress['completed'], $progress['total']); ?></span>
    </div>
</div>

<div class="plr-card">
    <table class="widefat plr-table">
        <thead>
        <tr>
            <th><?php esc_html_e('Lesson', 'wp-user-avatar'); ?></th>
            <th><?php esc_html_e('Type', 'wp-user-avatar'); ?></th>
            <th><?php esc_html_e('Status', 'wp-user-avatar'); ?></th>
            <th class="num"><?php esc_html_e('Quiz score', 'wp-user-avatar'); ?></th>
            <th><?php esc_html_e('Date', 'wp-user-avatar'); ?></th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($sections as $section) : ?>
            <tr class="plr-section-row"><td colspan="5"><?php echo esc_html($section['title']); ?></td></tr>
            <?php foreach ($section['lessons'] as $lesson) : ?>
                <?php $row = $rows[$lesson->get_id()] ?? null; ?>
                <tr>
                    <td><?php echo esc_html($lesson->get_title()); ?></td>
                    <td><?php echo esc_html(Frontend::lesson_type_label($lesson)); ?></td>
                    <td>
                        <?php if ($row && $row->status == 'completed') : ?>
                            <span class="plr-pill plr-pill-success"><?php echo $lesson->is_quiz() ? esc_html__('Passed', 'wp-user-avatar') : esc_html__('Completed', 'wp-user-avatar'); ?></span>
                        <?php elseif ($row) : ?>
                            <span class="plr-pill plr-pill-danger"><?php esc_html_e('Not passed', 'wp-user-avatar'); ?></span>
                        <?php else : ?>
                            <span class="plr-pill"><?php esc_html_e('Not started', 'wp-user-avatar'); ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="num"><?php echo $row && ! is_null($row->score) ? esc_html(round((float)$row->score, 1)) . '%' : '&mdash;'; ?></td>
                    <td><?php echo $row ? esc_html(wp_date(get_option('date_format'), strtotime($row->completed_at . ' UTC'))) : '&mdash;'; ?></td>
                </tr>
            <?php endforeach; ?>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
