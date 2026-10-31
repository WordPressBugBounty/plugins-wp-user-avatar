<?php
/**
 * Lesson content: video, text, downloadable resources and quiz.
 *
 * @var \ProfilePress\Core\LMS\Lesson $lesson
 * @var string $content
 * @var int $user_id
 */

use ProfilePress\Core\LMS\Downloads\Downloads;
use ProfilePress\Core\LMS\Frontend;

if ( ! defined('ABSPATH')) {
    exit;
}

$video       = $lesson->get_video_url();
$attachments = $lesson->get_attachments();
?>
<div class="ppress-lms-lesson-body">

    <?php if ($video) : ?>
        <div class="ppress-lms-video"><?php echo Frontend::video_embed($video); ?></div>
    <?php endif; ?>

    <?php if (trim($content) !== '') : ?>
        <div class="ppress-lms-lesson-content entry-content"><?php echo $content; ?></div>
    <?php endif; ?>

    <?php if ($lesson->is_quiz()) : ?>
        <?php echo Frontend::render('quiz', ['lesson' => $lesson, 'user_id' => $user_id]); ?>
    <?php endif; ?>

    <?php
    // e.g. the submission form of an assignment lesson.
    do_action('ppress_lms_lesson_body_after_content', $lesson, $user_id);
    ?>

    <?php if ( ! empty($attachments)) : ?>
        <div class="ppress-lms-resources">
            <h2 class="ppress-lms-h3"><?php esc_html_e('Resources', 'wp-user-avatar'); ?></h2>
            <ul>
                <?php foreach ($attachments as $index => $attachment) : ?>
                    <?php $title = ! empty($attachment['title']) ? $attachment['title'] : wp_basename(wp_parse_url($attachment['url'], PHP_URL_PATH)); ?>
                    <li>
                        <a href="<?php echo esc_url(Downloads::get_url($lesson, $index)); ?>" rel="nofollow">
                            <?php echo Frontend::icon('paperclip', 18); ?>
                            <span><?php echo esc_html($title); ?></span>
                            <?php echo Frontend::icon('download', 18); ?>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
</div>
