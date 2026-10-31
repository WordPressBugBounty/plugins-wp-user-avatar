<?php
/**
 * @var array $totals
 * @var array $rows
 */

use ProfilePress\Core\LMS\Reports\ReportsPage;
use ProfilePress\Core\LMS\Reports\Stats;

if ( ! defined('ABSPATH')) {
    exit;
}
?>
<h1 class="plr-title"><?php esc_html_e('Course Reports', 'wp-user-avatar'); ?></h1>

<div class="plr-tiles">
    <div class="plr-tile">
        <span class="plr-tile-label"><?php esc_html_e('Students', 'wp-user-avatar'); ?></span>
        <strong class="plr-tile-value"><?php echo esc_html(number_format_i18n($totals['students'])); ?></strong>
        <span class="plr-tile-note"><?php printf(esc_html__('%s enrollments', 'wp-user-avatar'), esc_html(number_format_i18n($totals['enrollments']))); ?></span>
    </div>
    <div class="plr-tile">
        <span class="plr-tile-label"><?php printf(esc_html__('Active in the last %d days', 'wp-user-avatar'), Stats::ACTIVE_DAYS); ?></span>
        <strong class="plr-tile-value"><?php echo esc_html(number_format_i18n($totals['active'])); ?></strong>
        <span class="plr-tile-note"><?php esc_html_e('Students who opened a lesson', 'wp-user-avatar'); ?></span>
    </div>
    <div class="plr-tile">
        <span class="plr-tile-label"><?php esc_html_e('Course completions', 'wp-user-avatar'); ?></span>
        <strong class="plr-tile-value"><?php echo esc_html(number_format_i18n($totals['completed'])); ?></strong>
        <span class="plr-tile-note"><?php
            printf(
                esc_html__('%s%% of enrollments', 'wp-user-avatar'),
                esc_html($totals['enrollments'] > 0 ? round($totals['completed'] / $totals['enrollments'] * 100) : 0)
            ); ?></span>
    </div>
</div>

<div class="plr-card">
    <h2><?php esc_html_e('Courses', 'wp-user-avatar'); ?></h2>
    <table class="widefat plr-table">
        <thead>
        <tr>
            <th><?php esc_html_e('Course', 'wp-user-avatar'); ?></th>
            <th class="num"><?php esc_html_e('Students', 'wp-user-avatar'); ?></th>
            <th class="num"><?php printf(esc_html__('Active (%dd)', 'wp-user-avatar'), Stats::ACTIVE_DAYS); ?></th>
            <th><?php esc_html_e('Completion rate', 'wp-user-avatar'); ?></th>
            <th><?php esc_html_e('Average progress', 'wp-user-avatar'); ?></th>
            <th class="num"><?php esc_html_e('Avg. quiz score', 'wp-user-avatar'); ?></th>
            <th></th>
        </tr>
        </thead>
        <tbody>
        <?php if (empty($rows)) : ?>
            <tr><td colspan="7" class="plr-empty"><?php esc_html_e('No courses yet.', 'wp-user-avatar'); ?></td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $row) : ?>
            <?php $url = ReportsPage::url(['course' => $row['course']->get_id()]); ?>
            <tr>
                <td>
                    <a class="plr-strong" href="<?php echo esc_url($url); ?>"><?php echo esc_html($row['course']->get_title()); ?></a>
                    <?php if ( ! $row['course']->is_published()) : ?><span class="plr-pill"><?php esc_html_e('Draft', 'wp-user-avatar'); ?></span><?php endif; ?>
                </td>
                <td class="num"><?php echo esc_html(number_format_i18n($row['students'])); ?></td>
                <td class="num"><?php echo esc_html(number_format_i18n($row['active'])); ?></td>
                <td>
                    <div class="plr-bar-cell">
                        <?php echo ReportsPage::bar($row['rate'], 100, sprintf(__('%1$s of %2$s students completed', 'wp-user-avatar'), $row['completed'], $row['students'])); ?>
                        <span><?php echo esc_html($row['rate']); ?>%</span>
                    </div>
                </td>
                <td>
                    <div class="plr-bar-cell">
                        <?php echo ReportsPage::bar($row['progress'], 100, sprintf(__('Average progress: %s%%', 'wp-user-avatar'), $row['progress'])); ?>
                        <span><?php echo esc_html($row['progress']); ?>%</span>
                    </div>
                </td>
                <td class="num"><?php echo is_null($row['quiz_score']) ? '&mdash;' : esc_html($row['quiz_score']) . '%'; ?></td>
                <td class="plr-actions"><a href="<?php echo esc_url($url); ?>"><?php esc_html_e('View report', 'wp-user-avatar'); ?> &rsaquo;</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
