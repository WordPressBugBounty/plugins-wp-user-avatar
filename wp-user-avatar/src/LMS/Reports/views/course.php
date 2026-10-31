<?php
/**
 * @var \ProfilePress\Core\LMS\Course $course
 * @var array $counts
 * @var array $completions
 * @var array $quizzes
 * @var \ProfilePress\Core\LMS\Lesson[] $lessons
 * @var object[] $enrollments
 * @var array $completed_by_user
 * @var int $average_progress
 * @var float|null $average_quiz
 * @var int $completion_rate
 * @var int $total
 * @var int $paged
 * @var string $search
 * @var string $export_url
 */

use ProfilePress\Core\LMS\Reports\ReportsPage;
use ProfilePress\Core\LMS\Reports\Stats;
use ProfilePress\Core\LMS\Repository;

if ( ! defined('ABSPATH')) {
    exit;
}

$lesson_count = count($lessons);
$pages        = (int)ceil($total / ReportsPage::PER_PAGE);
?>
<p class="plr-breadcrumb"><a href="<?php echo esc_url(ReportsPage::url()); ?>">&lsaquo; <?php esc_html_e('All courses', 'wp-user-avatar'); ?></a></p>

<div class="plr-heading">
    <h1 class="plr-title"><?php echo esc_html($course->get_title()); ?></h1>
    <div class="plr-heading-actions">
        <a class="button" href="<?php echo esc_url($course->get_builder_url()); ?>"><?php esc_html_e('Edit course', 'wp-user-avatar'); ?></a>
        <a class="button button-primary" href="<?php echo esc_url($export_url); ?>"><?php esc_html_e('Export students (CSV)', 'wp-user-avatar'); ?></a>
    </div>
</div>

<div class="plr-tiles">
    <div class="plr-tile">
        <span class="plr-tile-label"><?php esc_html_e('Students', 'wp-user-avatar'); ?></span>
        <strong class="plr-tile-value"><?php echo esc_html(number_format_i18n($counts['students'])); ?></strong>
        <span class="plr-tile-note"><?php printf(esc_html__('%1$s active in the last %2$d days', 'wp-user-avatar'), esc_html(number_format_i18n($counts['active'])), Stats::ACTIVE_DAYS); ?></span>
    </div>
    <div class="plr-tile">
        <span class="plr-tile-label"><?php esc_html_e('Completion rate', 'wp-user-avatar'); ?></span>
        <strong class="plr-tile-value"><?php echo esc_html($completion_rate); ?>%</strong>
        <span class="plr-tile-note"><?php printf(esc_html__('%s students completed', 'wp-user-avatar'), esc_html(number_format_i18n($counts['completed']))); ?></span>
    </div>
    <div class="plr-tile">
        <span class="plr-tile-label"><?php esc_html_e('Average progress', 'wp-user-avatar'); ?></span>
        <strong class="plr-tile-value"><?php echo esc_html($average_progress); ?>%</strong>
        <span class="plr-tile-note"><?php printf(esc_html(_n('across %d lesson', 'across %d lessons', $lesson_count, 'wp-user-avatar')), $lesson_count); ?></span>
    </div>
    <div class="plr-tile">
        <span class="plr-tile-label"><?php esc_html_e('Average quiz score', 'wp-user-avatar'); ?></span>
        <strong class="plr-tile-value"><?php echo is_null($average_quiz) ? '&mdash;' : esc_html($average_quiz) . '%'; ?></strong>
        <span class="plr-tile-note"><?php esc_html_e('Latest attempt per student', 'wp-user-avatar'); ?></span>
    </div>
</div>

<div class="plr-card">
    <h2><?php esc_html_e('Lesson completion', 'wp-user-avatar'); ?></h2>
    <p class="description"><?php esc_html_e('Share of enrolled students who completed each lesson. A sharp drop between two lessons shows where students lose momentum.', 'wp-user-avatar'); ?></p>
    <table class="widefat plr-table plr-funnel">
        <thead>
        <tr>
            <th class="num">#</th>
            <th><?php esc_html_e('Lesson', 'wp-user-avatar'); ?></th>
            <th class="plr-funnel-bar-col"><?php esc_html_e('Students who completed it', 'wp-user-avatar'); ?></th>
        </tr>
        </thead>
        <tbody>
        <?php if (empty($lessons)) : ?>
            <tr><td colspan="3" class="plr-empty"><?php esc_html_e('This course has no published lessons yet.', 'wp-user-avatar'); ?></td></tr>
        <?php endif; ?>
        <?php foreach ($lessons as $index => $lesson) : ?>
            <?php
            $done    = min($counts['students'], $completions[$lesson->get_id()] ?? 0);
            $percent = $counts['students'] > 0 ? (int)round($done / $counts['students'] * 100) : 0;
            ?>
            <tr>
                <td class="num"><?php echo esc_html($index + 1); ?></td>
                <td><?php echo esc_html($lesson->get_title()); ?><?php if ($lesson->is_quiz()) : ?> <span class="plr-pill"><?php esc_html_e('Quiz', 'wp-user-avatar'); ?></span><?php endif; ?></td>
                <td>
                    <div class="plr-bar-cell">
                        <?php echo ReportsPage::bar($done, $counts['students'], sprintf(__('%1$s of %2$s students (%3$s%%)', 'wp-user-avatar'), $done, $counts['students'], $percent)); ?>
                        <span><?php echo esc_html($percent); ?>% <small>(<?php echo esc_html(number_format_i18n($done)); ?>)</small></span>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php
$quiz_lessons = array_filter($lessons, function ($lesson) {
    return $lesson->is_quiz();
});
if ( ! empty($quiz_lessons)) : ?>
    <div class="plr-card">
        <h2><?php esc_html_e('Quizzes', 'wp-user-avatar'); ?></h2>
        <table class="widefat plr-table">
            <thead>
            <tr>
                <th><?php esc_html_e('Quiz', 'wp-user-avatar'); ?></th>
                <th class="num"><?php esc_html_e('Students who took it', 'wp-user-avatar'); ?></th>
                <th><?php esc_html_e('Pass rate', 'wp-user-avatar'); ?></th>
                <th class="num"><?php esc_html_e('Average score', 'wp-user-avatar'); ?></th>
                <th class="num"><?php esc_html_e('Passing score', 'wp-user-avatar'); ?></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($quiz_lessons as $quiz) : ?>
                <?php
                $q         = $quizzes[$quiz->get_id()] ?? ['takers' => 0, 'passed' => 0, 'average' => null];
                $pass_rate = $q['takers'] > 0 ? (int)round($q['passed'] / $q['takers'] * 100) : 0;
                ?>
                <tr>
                    <td><?php echo esc_html($quiz->get_title()); ?></td>
                    <td class="num"><?php echo esc_html(number_format_i18n($q['takers'])); ?></td>
                    <td>
                        <div class="plr-bar-cell">
                            <?php echo ReportsPage::bar($q['passed'], $q['takers'], sprintf(__('%1$s of %2$s passed', 'wp-user-avatar'), $q['passed'], $q['takers'])); ?>
                            <span><?php echo $q['takers'] ? esc_html($pass_rate) . '%' : '&mdash;'; ?></span>
                        </div>
                    </td>
                    <td class="num"><?php echo is_null($q['average']) ? '&mdash;' : esc_html($q['average']) . '%'; ?></td>
                    <td class="num"><?php echo esc_html((int)$quiz->get_quiz()['pass_mark']); ?>%</td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<div class="plr-card">
    <div class="plr-heading">
        <h2><?php esc_html_e('Students', 'wp-user-avatar'); ?></h2>
        <form method="get" class="plr-search">
            <input type="hidden" name="page" value="<?php echo esc_attr(PPRESS_LMS_COURSES_SETTINGS_SLUG); ?>">
            <input type="hidden" name="view" value="<?php echo esc_attr(ReportsPage::VIEW); ?>">
            <input type="hidden" name="course" value="<?php echo esc_attr($course->get_id()); ?>">
            <input type="search" name="student_search" value="<?php echo esc_attr($search); ?>" placeholder="<?php esc_attr_e('Search students', 'wp-user-avatar'); ?>">
        </form>
    </div>
    <table class="widefat plr-table">
        <thead>
        <tr>
            <th><?php esc_html_e('Student', 'wp-user-avatar'); ?></th>
            <th><?php esc_html_e('Progress', 'wp-user-avatar'); ?></th>
            <th><?php esc_html_e('Enrolled', 'wp-user-avatar'); ?></th>
            <th><?php esc_html_e('Last activity', 'wp-user-avatar'); ?></th>
            <th><?php esc_html_e('Status', 'wp-user-avatar'); ?></th>
            <th></th>
        </tr>
        </thead>
        <tbody>
        <?php if (empty($enrollments)) : ?>
            <tr><td colspan="6" class="plr-empty"><?php esc_html_e('No students found.', 'wp-user-avatar'); ?></td></tr>
        <?php endif; ?>
        <?php foreach ($enrollments as $enrollment) : ?>
            <?php
            $student = get_userdata($enrollment->user_id);
            if ( ! $student) continue;
            $done     = $completed_by_user[(int)$enrollment->user_id] ?? 0;
            $percent  = $lesson_count > 0 ? (int)floor($done / $lesson_count * 100) : 0;
            $finished = $enrollment->status == Repository::STATUS_COMPLETED && $done >= $lesson_count;
            $url      = ReportsPage::url(['course' => $course->get_id(), 'student' => $student->ID]);
            ?>
            <tr>
                <td class="plr-student">
                    <?php echo get_avatar($student->ID, 28); ?>
                    <div>
                        <a class="plr-strong" href="<?php echo esc_url($url); ?>"><?php echo esc_html($student->display_name); ?></a>
                        <span><?php echo esc_html($student->user_email); ?></span>
                    </div>
                </td>
                <td>
                    <div class="plr-bar-cell">
                        <?php echo ReportsPage::bar($done, $lesson_count, sprintf(__('%1$s of %2$s lessons', 'wp-user-avatar'), $done, $lesson_count)); ?>
                        <span><?php echo esc_html($percent); ?>%</span>
                    </div>
                </td>
                <td><?php echo esc_html(wp_date(get_option('date_format'), strtotime($enrollment->enrolled_at . ' UTC'))); ?></td>
                <td><?php echo $enrollment->last_activity ? esc_html(sprintf(__('%s ago', 'wp-user-avatar'), human_time_diff(strtotime($enrollment->last_activity . ' UTC')))) : '&mdash;'; ?></td>
                <td>
                    <?php if ($finished) : ?>
                        <span class="plr-pill plr-pill-success"><?php esc_html_e('Completed', 'wp-user-avatar'); ?></span>
                    <?php elseif ($done > 0) : ?>
                        <span class="plr-pill plr-pill-info"><?php esc_html_e('In progress', 'wp-user-avatar'); ?></span>
                    <?php else : ?>
                        <span class="plr-pill"><?php esc_html_e('Not started', 'wp-user-avatar'); ?></span>
                    <?php endif; ?>
                </td>
                <td class="plr-actions"><a href="<?php echo esc_url($url); ?>"><?php esc_html_e('Details', 'wp-user-avatar'); ?> &rsaquo;</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if ($pages > 1) : ?>
        <div class="tablenav"><div class="tablenav-pages">
            <?php
            echo paginate_links([
                'base'    => add_query_arg('paged', '%#%'),
                'format'  => '',
                'current' => $paged,
                'total'   => $pages,
            ]);
            ?>
        </div></div>
    <?php endif; ?>
</div>
