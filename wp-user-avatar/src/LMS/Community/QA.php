<?php

namespace ProfilePress\Core\LMS\Community;

use ProfilePress\Core\LMS\Access;
use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\Frontend;
use ProfilePress\Core\LMS\Lesson;
use ProfilePress\Core\LMS\PostTypes;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Lesson Q&A: students ask questions under a lesson and instructors (or other students) answer.
 *
 * Built on WordPress comments, so moderation, spam protection and the Comments screen work as usual. Turned on per
 * course in the builder. Only students who can open the lesson can read or post. Instructors' answers are badged,
 * instructors are emailed about new questions, and students are emailed when their question gets an answer.
 */
class QA
{
    const META_ENABLED = '_ppress_course_qa';

    public function __construct()
    {
        add_action('ppress_lms_builder_learning_experience', [$this, 'builder_setting'], 20);
        add_action('ppress_lms_course_saved', [$this, 'save_builder_setting'], 10, 2);

        // before Frontend::lesson_comments_open(), which then closes comments for students without access.
        add_filter('comments_open', [$this, 'open_comments'], 5, 2);
        // Q&A stays on for a duplicated or imported course.
        add_filter('ppress_lms_export_course_meta_keys', function ($keys) {
            $keys[self::META_ENABLED] = function ($value) {
                return $value == 'yes' ? 'yes' : 'no';
            };

            return $keys;
        });
        add_filter('preprocess_comment', [$this, 'check_reply_parent']);
        add_filter('ppress_lms_lesson_discussion_html', [$this, 'render'], 10, 4);

        add_filter('pre_comment_approved', [$this, 'approve_instructor_answers'], 20, 2);
        add_action('comment_post', [$this, 'notify'], 10, 3);
        add_action('transition_comment_status', [$this, 'notify_on_approval'], 10, 3);
    }

    public static function is_enabled_for_course(Course $course)
    {
        return $course->exists() && get_post_meta($course->get_id(), self::META_ENABLED, true) == 'yes';
    }

    public static function is_enabled_for_lesson($lesson_id)
    {
        if (get_post_type($lesson_id) != PostTypes::LESSON) return false;

        return self::is_enabled_for_course((new Lesson($lesson_id))->get_course());
    }

    public function builder_setting(Course $course)
    {
        ?>
        <label class="plb-toggle">
            <input type="checkbox" name="lesson_qa" value="yes" <?php checked(self::is_enabled_for_course($course)); ?>>
            <span class="plb-toggle-ui"></span>
            <span>
                <strong><?php esc_html_e('Lesson Q&A', 'wp-user-avatar'); ?></strong>
                <span class="description"><?php esc_html_e('Students can ask questions under each lesson. Instructors are emailed about new questions, and answers are marked “Instructor”.', 'wp-user-avatar'); ?></span>
            </span>
        </label>
        <?php
    }

    public function save_builder_setting($course_id, $data)
    {
        update_post_meta($course_id, self::META_ENABLED, ($data['lesson_qa'] ?? '') == 'yes' ? 'yes' : 'no');
    }

    /**
     * Q&A opens comments on lessons; Frontend::lesson_comments_open() then limits them to students with access.
     */
    public function open_comments($open, $post_id)
    {
        if ( ! self::is_enabled_for_lesson($post_id)) return $open;

        // Q&A is for signed-in students only, even on free courses and preview lessons.
        return is_user_logged_in();
    }

    /**
     * A reply must answer a question on the same lesson; otherwise it could be hung under any comment on the site and
     * email its author.
     */
    public function check_reply_parent($data)
    {
        $parent = ! empty($data['comment_parent']) ? get_comment($data['comment_parent']) : null;

        if ($parent && self::is_enabled_for_lesson($data['comment_post_ID'] ?? 0) && (int)$parent->comment_post_ID !== (int)$data['comment_post_ID']) {
            $data['comment_parent'] = 0;
        }

        return $data;
    }

    /**
     * Questions held for moderation are announced once they're approved.
     */
    public function notify_on_approval($new_status, $old_status, $comment)
    {
        if ($new_status == 'approved' && $old_status != 'approved') {
            $this->notify($comment->comment_ID, 1);
        }
    }

    public static function is_instructor($user_id, Course $course)
    {
        return $user_id && in_array((int)$user_id, array_map('intval', wp_list_pluck($course->get_instructors(), 'ID')), true);
    }

    public function render($html, Lesson $lesson, Course $course, $user_id)
    {
        if ( ! self::is_enabled_for_course($course)) return $html;

        // the lesson's discussion is part of it: hidden until its password is entered.
        if ( ! Access::lesson_password_ok($user_id, $lesson)) return $html;

        $args = [
            'post_id' => $lesson->get_id(),
            'status'  => 'approve',
            'type'    => 'comment',
            'orderby' => 'comment_date_gmt',
        ];

        // students see their own questions while they wait for moderation.
        if ($user_id) $args['include_unapproved'] = [$user_id];

        $questions = get_comments($args + ['parent' => 0, 'order' => 'DESC']);
        $replies   = [];

        foreach (get_comments($args + ['parent__not_in' => [0], 'order' => 'ASC']) as $reply) {
            $replies[(int)$reply->comment_parent][] = $reply;
        }

        $can_post = $user_id && comments_open($lesson->get_id());

        ob_start();
        ?>
        <section class="ppress-lms-qa" id="ppress-lms-qa">
            <h2 class="ppress-lms-h3"><?php echo Frontend::icon('message', 20); ?> <?php esc_html_e('Questions & answers', 'wp-user-avatar'); ?></h2>

            <?php if ($can_post) : ?>
                <?php self::form($lesson, 0, esc_html__('Ask a question about this lesson', 'wp-user-avatar'), esc_html__('Post question', 'wp-user-avatar')); ?>
            <?php endif; ?>

            <?php if (empty($questions)) : ?>
                <p class="ppress-lms-muted"><?php esc_html_e('No questions yet. Be the first to ask.', 'wp-user-avatar'); ?></p>
            <?php endif; ?>

            <ol class="ppress-lms-qa-list">
                <?php foreach ($questions as $question) : ?>
                    <li class="ppress-lms-qa-item" id="comment-<?php echo esc_attr($question->comment_ID); ?>">
                        <?php self::entry($question, $course); ?>
                        <?php if ( ! empty($replies[(int)$question->comment_ID])) : ?>
                            <ol class="ppress-lms-qa-replies">
                                <?php foreach ($replies[(int)$question->comment_ID] as $reply) : ?>
                                    <li id="comment-<?php echo esc_attr($reply->comment_ID); ?>"><?php self::entry($reply, $course); ?></li>
                                <?php endforeach; ?>
                            </ol>
                        <?php endif; ?>
                        <?php if ($can_post) : ?>
                            <details class="ppress-lms-qa-reply">
                                <summary><?php esc_html_e('Reply', 'wp-user-avatar'); ?></summary>
                                <?php self::form($lesson, (int)$question->comment_ID, esc_html__('Your answer', 'wp-user-avatar'), esc_html__('Post answer', 'wp-user-avatar')); ?>
                            </details>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
        </section>
        <?php
        return ob_get_clean();
    }

    private static function entry(\WP_Comment $comment, Course $course)
    {
        ?>
        <div class="ppress-lms-qa-entry">
            <?php echo get_avatar($comment, 36); ?>
            <div>
                <div class="ppress-lms-qa-meta">
                    <strong><?php echo esc_html(Frontend::comment_author_name($comment)); ?></strong>
                    <?php if (self::is_instructor($comment->user_id, $course)) : ?>
                        <span class="ppress-lms-badge"><?php esc_html_e('Instructor', 'wp-user-avatar'); ?></span>
                    <?php endif; ?>
                    <span class="ppress-lms-muted"><?php echo esc_html(sprintf(__('%s ago', 'wp-user-avatar'), human_time_diff(strtotime($comment->comment_date_gmt . ' UTC')))); ?></span>
                    <?php if ($comment->comment_approved == '0') : ?>
                        <span class="ppress-lms-muted"><?php esc_html_e('Awaiting approval', 'wp-user-avatar'); ?></span>
                    <?php endif; ?>
                </div>
                <div class="ppress-lms-qa-text"><?php comment_text($comment); ?></div>
            </div>
        </div>
        <?php
    }

    private static function form(Lesson $lesson, $parent, $label, $button)
    {
        $field_id = 'ppress-lms-qa-' . $parent;
        ?>
        <form class="ppress-lms-qa-form" method="post" action="<?php echo esc_url(site_url('/wp-comments-post.php')); ?>">
            <label class="screen-reader-text" for="<?php echo esc_attr($field_id); ?>"><?php echo esc_html($label); ?></label>
            <textarea id="<?php echo esc_attr($field_id); ?>" name="comment" rows="3" required placeholder="<?php echo esc_attr($label); ?>"></textarea>
            <input type="hidden" name="comment_post_ID" value="<?php echo esc_attr($lesson->get_id()); ?>">
            <input type="hidden" name="comment_parent" value="<?php echo esc_attr($parent); ?>">
            <?php // WordPress appends #comment-{id} itself. ?>
            <input type="hidden" name="redirect_to" value="<?php echo esc_url($lesson->get_permalink()); ?>">
            <?php wp_comment_form_unfiltered_html_nonce(); ?>
            <button type="submit" class="ppress-lms-btn ppress-lms-btn-primary"><?php echo esc_html($button); ?></button>
        </form>
        <?php
    }

    /**
     * Instructors' answers in their own course's Q&A skip moderation. Spam checks still win.
     */
    public function approve_instructor_answers($approved, $data)
    {
        if ($approved === 'spam' || $approved === 'trash' || is_wp_error($approved)) return $approved;

        $post_id = absint($data['comment_post_ID'] ?? 0);

        if (empty($data['user_id']) || ! self::is_enabled_for_lesson($post_id)) return $approved;

        return self::is_instructor($data['user_id'], (new Lesson($post_id))->get_course()) ? 1 : $approved;
    }

    /**
     * New question: email the course's instructors. New answer: email the student who asked.
     */
    public function notify($comment_id, $approved, $data = [])
    {
        $comment = get_comment($comment_id);

        // only approved questions and answers: held or spam ones are not announced (see notify_on_approval()).
        if ( ! $comment || $comment->comment_type !== 'comment' || (string)$approved !== '1' || ! self::is_enabled_for_lesson($comment->comment_post_ID)) return;

        $lesson = new Lesson($comment->comment_post_ID);
        $course = $lesson->get_course();
        $link   = get_comment_link($comment);

        $recipients = [];

        if ( ! $comment->comment_parent) {

            foreach ($course->get_instructors() as $instructor) {
                if ((int)$instructor->ID !== (int)$comment->user_id) $recipients[] = $instructor->user_email;
            }

            /* translators: %s: lesson title */
            $subject = sprintf(__('New question on “%s”', 'wp-user-avatar'), wp_specialchars_decode($lesson->get_title(), ENT_QUOTES));

        } else {

            $question = get_comment($comment->comment_parent);

            if ($question && $question->user_id && (int)$question->user_id !== (int)$comment->user_id && (int)$question->comment_post_ID === (int)$comment->comment_post_ID) {
                $recipients[] = get_userdata($question->user_id)->user_email ?? '';
            }

            /* translators: %s: lesson title */
            $subject = sprintf(__('Your question on “%s” has an answer', 'wp-user-avatar'), wp_specialchars_decode($lesson->get_title(), ENT_QUOTES));
        }

        $recipients = array_filter(apply_filters('ppress_lms_qa_notification_recipients', $recipients, $comment, $course));

        if (empty($recipients)) return;

        $message = sprintf(
            '%s<br><br><blockquote>%s</blockquote><br>%s',
            esc_html(sprintf(__('%1$s wrote in %2$s:', 'wp-user-avatar'), Frontend::comment_author_name($comment), $course->get_title())),
            nl2br(esc_html(wp_trim_words($comment->comment_content, 80))),
            '<a href="' . esc_url($link) . '">' . esc_html__('View the conversation', 'wp-user-avatar') . '</a>'
        );

        foreach (array_unique($recipients) as $email) {
            ppress_send_email($email, $subject, $message);
        }
    }

    /**
     * @return self
     */
    public static function get_instance()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new self();
        }

        return $instance;
    }
}
