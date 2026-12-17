<?php

namespace ProfilePress\Core\LMS\Community;

use ProfilePress\Core\LMS\Access;
use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\Frontend;
use ProfilePress\Core\LMS\PostTypes;
use ProfilePress\Core\LMS\Repository;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Course reviews: enrolled students rate a course (1–5 stars) and write a review, one per student, which they can
 * update later.
 *
 * Reviews are WordPress comments of type "ppress_course_review" with the rating in comment meta, so they're
 * moderated in the Comments screen. The average rating and count are kept in course meta for course cards, the
 * course page and the catalog's "Top rated" sort.
 */
class Reviews
{
    const COMMENT_TYPE = 'ppress_course_review';
    const META_RATING = 'rating';

    const COURSE_META_AVERAGE = '_ppress_course_rating';
    const COURSE_META_COUNT = '_ppress_course_rating_count';

    const PER_PAGE = 10;

    public function __construct()
    {
        add_action('template_redirect', [$this, 'handle_submission']);

        add_action('ppress_lms_course_hero_meta', [$this, 'hero_rating']);
        add_action('ppress_lms_course_card_meta', [$this, 'card_rating']);
        add_action('ppress_lms_course_after_content', [$this, 'section'], 10, 2);

        add_action('transition_comment_status', [$this, 'on_status_change'], 10, 3);
        add_action('deleted_comment', [$this, 'on_deleted'], 10, 2);
        add_action('edit_comment', [$this, 'on_edited'], 10, 2);

        // reviews are listed by the course page's own reviews section, not the theme's comment list.
        add_filter('comments_template_query_args', [$this, 'hide_from_theme_comments']);
        add_filter('get_comments_number', [$this, 'theme_comments_number'], 10, 2);
        add_filter('admin_comment_types_dropdown', [$this, 'admin_type']);
        // late, so it replaces the text core's comment_text filters (incl. wp_kses_post) built from the review.
        add_filter('comment_text', [$this, 'admin_stars'], 99, 2);

        add_filter('ppress_lms_catalog_sort_options', [$this, 'sort_option']);
        add_filter('ppress_lms_catalog_query_args', [$this, 'sort_query'], 10, 3);
    }

    /**
     * Cleans review text for storage. Reviews are plain text: sanitize_textarea_field() keeps markup written as
     * "< a ...>" (space after "<"), which wp_kses_post() on the admin Comments screen rebuilds into a real element,
     * and wp_insert_comment() skips the KSES filtering core's comment paths apply. So every tag is also removed the
     * way KSES parses them.
     *
     * @param string $content
     *
     * @return string
     */
    public static function sanitize_content($content)
    {
        return trim(mb_substr(wp_kses(sanitize_textarea_field((string)$content), []), 0, 5000));
    }

    public static function is_enabled()
    {
        return ppress_settings_by_key('lms_reviews', 'yes', true) == 'yes';
    }

    /**
     * @return array ['average' => float, 'count' => int]
     */
    public static function get_rating(Course $course)
    {
        return [
            'average' => (float)get_post_meta($course->get_id(), self::COURSE_META_AVERAGE, true),
            'count'   => (int)get_post_meta($course->get_id(), self::COURSE_META_COUNT, true),
        ];
    }

    /**
     * Students who enrolled can review; course managers can't review their own courses.
     */
    public static function can_review($user_id, Course $course)
    {
        if ( ! $user_id || ! $course->is_published() || Access::can_manage($user_id, $course->get_id())) return false;

        return (bool)apply_filters('ppress_lms_can_review_course', (bool)Repository::get_enrollment($user_id, $course->get_id()), $user_id, $course);
    }

    /**
     * @return \WP_Comment|null the student's review, approved or not.
     */
    public static function get_user_review($user_id, Course $course)
    {
        $reviews = get_comments([
            'post_id' => $course->get_id(),
            'user_id' => $user_id,
            'type'    => self::COMMENT_TYPE,
            // spam and trash too: a review removed by a moderator mustn't be replaced by a new one.
            'status'  => ['approve', 'hold', 'spam', 'trash'],
            'number'  => 1,
        ]);

        return $reviews[0] ?? null;
    }

    /**
     * Adds or updates the student's review.
     *
     * @return int|\WP_Error comment ID.
     */
    public static function save_review($user_id, Course $course, $rating, $content)
    {
        if ( ! self::can_review($user_id, $course)) {
            return new \WP_Error('not_allowed', esc_html__('Only students of this course can review it.', 'wp-user-avatar'));
        }

        $rating  = absint($rating);
        $content = self::sanitize_content($content);

        if ($rating < 1 || $rating > 5) {
            return new \WP_Error('invalid_rating', esc_html__('Choose a rating from 1 to 5 stars.', 'wp-user-avatar'));
        }

        $user     = get_userdata($user_id);
        $existing = self::get_user_review($user_id, $course);
        $approved = apply_filters('ppress_lms_review_auto_approve', true, $user_id, $course) ? 1 : 0;

        if ($existing && in_array($existing->comment_approved, ['spam', 'trash'], true)) {
            return new \WP_Error('removed', esc_html__('Your review was removed by a moderator.', 'wp-user-avatar'));
        }

        // editing doesn't undo a moderator's decision to hold a review.
        if ($existing && $existing->comment_approved !== '1') $approved = 0;

        // the site's disallowed words (Settings → Discussion) send a review to moderation.
        if ($approved && function_exists('wp_check_comment_disallowed_list') && wp_check_comment_disallowed_list(
                $user->display_name, $user->user_email, '', $content, (string)($_SERVER['REMOTE_ADDR'] ?? ''), (string)($_SERVER['HTTP_USER_AGENT'] ?? '')
            )) {
            $approved = 0;
        }

        if ($existing) {
            wp_update_comment(wp_slash([
                'comment_ID'       => $existing->comment_ID,
                'comment_content'  => $content,
                'comment_approved' => $approved,
            ]));
            $comment_id = (int)$existing->comment_ID;
        } else {
            $comment_id = wp_insert_comment(wp_slash([
                'comment_post_ID'      => $course->get_id(),
                'comment_type'         => self::COMMENT_TYPE,
                'comment_content'      => $content,
                'comment_approved'     => $approved,
                'user_id'              => $user_id,
                'comment_author'       => $user->display_name,
                'comment_author_email' => $user->user_email,
            ]));
        }

        if ( ! $comment_id) {
            return new \WP_Error('save_failed', esc_html__('Your review couldn’t be saved. Please try again.', 'wp-user-avatar'));
        }

        update_comment_meta($comment_id, self::META_RATING, $rating);

        self::recalculate($course->get_id());

        do_action('ppress_lms_course_reviewed', $comment_id, $user_id, $course, $rating);

        return $comment_id;
    }

    public static function recalculate($course_id)
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS total, AVG(CAST(cm.meta_value AS DECIMAL(3,2))) AS average
             FROM $wpdb->comments c INNER JOIN $wpdb->commentmeta cm ON cm.comment_id = c.comment_ID AND cm.meta_key = %s
             WHERE c.comment_post_ID = %d AND c.comment_type = %s AND c.comment_approved = '1'",
            self::META_RATING,
            $course_id,
            self::COMMENT_TYPE
        ));

        $count = (int)($row->total ?? 0);

        if ($count > 0) {
            update_post_meta($course_id, self::COURSE_META_AVERAGE, round((float)$row->average, 1));
            update_post_meta($course_id, self::COURSE_META_COUNT, $count);
        } else {
            delete_post_meta($course_id, self::COURSE_META_AVERAGE);
            delete_post_meta($course_id, self::COURSE_META_COUNT);
        }
    }

    private static function maybe_recalculate($comment)
    {
        $comment = get_comment($comment);

        if ($comment && $comment->comment_type == self::COMMENT_TYPE) {
            self::recalculate((int)$comment->comment_post_ID);
        }
    }

    public function on_status_change($new_status, $old_status, $comment)
    {
        self::maybe_recalculate($comment);
    }

    public function on_deleted($comment_id, $comment)
    {
        if ($comment instanceof \WP_Comment && $comment->comment_type == self::COMMENT_TYPE) {
            self::recalculate((int)$comment->comment_post_ID);
        }
    }

    public function on_edited($comment_id, $data = [])
    {
        self::maybe_recalculate($comment_id);
    }

    public function handle_submission()
    {
        if (empty($_POST['ppress_lms_review']) || ! is_user_logged_in()) return;

        $course = new Course(absint($_POST['ppress_lms_review']));

        if ( ! $course->exists() || ! wp_verify_nonce(ppressPOST_var('_wpnonce', ''), 'ppress_lms_review_' . $course->get_id())) return;

        $result = self::save_review(get_current_user_id(), $course, ppressPOST_var('rating', 0), wp_unslash(ppressPOST_var('review', '')));

        $notice = is_wp_error($result) ? 'error' : 'saved';

        wp_safe_redirect(add_query_arg('ppress_lms_review', $notice, $course->get_permalink()) . '#ppress-lms-reviews');
        exit;
    }

    public function hide_from_theme_comments($args)
    {
        if (get_post_type($args['post_id'] ?? 0) != PostTypes::COURSE) return $args;

        $args['type__not_in'] = array_merge((array)($args['type__not_in'] ?? []), [self::COMMENT_TYPE]);

        return $args;
    }

    public function theme_comments_number($count, $post_id)
    {
        if (is_admin() || get_post_type($post_id) != PostTypes::COURSE || ! $count) return $count;

        return (int)get_comments(['post_id' => $post_id, 'status' => 'approve', 'type__not_in' => [self::COMMENT_TYPE], 'count' => true]);
    }

    public static function stars($rating, $size = 16)
    {
        $html = '<span class="ppress-lms-stars" role="img" aria-label="' . esc_attr(sprintf(__('Rated %s out of 5', 'wp-user-avatar'), number_format_i18n($rating, 1))) . '">';

        for ($i = 1; $i <= 5; $i++) {
            $fill = $rating >= $i - 0.25 ? 'full' : ($rating >= $i - 0.75 ? 'half' : 'empty');
            $html .= '<span class="ppress-lms-star is-' . $fill . '">' . Frontend::icon('star', $size) . '</span>';
        }

        return $html . '</span>';
    }

    public function hero_rating(Course $course)
    {
        if ( ! self::is_enabled()) return;

        $rating = self::get_rating($course);

        if ( ! $rating['count']) return;

        printf(
            '<li class="ppress-lms-rating"><a href="#ppress-lms-reviews">%s <strong>%s</strong> <span>(%s)</span></a></li>',
            self::stars($rating['average']),
            esc_html(number_format_i18n($rating['average'], 1)),
            esc_html(sprintf(_n('%s review', '%s reviews', $rating['count'], 'wp-user-avatar'), number_format_i18n($rating['count'])))
        );
    }

    public function card_rating(Course $course)
    {
        if ( ! self::is_enabled()) return;

        $rating = self::get_rating($course);

        if ( ! $rating['count']) return;

        printf(
            '<li class="ppress-lms-rating">%s <strong>%s</strong> <span>(%s)</span></li>',
            self::stars($rating['average'], 14),
            esc_html(number_format_i18n($rating['average'], 1)),
            esc_html(number_format_i18n($rating['count']))
        );
    }

    public function section(Course $course, $user_id)
    {
        if ( ! self::is_enabled()) return;

        $rating     = self::get_rating($course);
        $can_review = self::can_review($user_id, $course);
        // admins and the course's instructors can't review it, so they'd otherwise never see where students do.
        $is_manager = $user_id && Access::can_manage($user_id, $course->get_id());

        if ( ! $rating['count'] && ! $can_review && ! $is_manager) return;

        $page    = max(1, absint(ppressGET_var('reviews_page', 1)));
        $reviews = get_comments([
            'post_id' => $course->get_id(),
            'type'    => self::COMMENT_TYPE,
            'status'  => 'approve',
            'number'  => self::PER_PAGE,
            'offset'  => ($page - 1) * self::PER_PAGE,
            'orderby' => 'comment_date_gmt',
            'order'   => 'DESC',
        ]);

        $own    = $can_review ? self::get_user_review($user_id, $course) : null;
        $notice = sanitize_key(ppressGET_var('ppress_lms_review', ''));

        $distribution = self::distribution($course->get_id());
        ?>
        <section class="ppress-lms-reviews" id="ppress-lms-reviews">
            <h2 class="ppress-lms-h2"><?php esc_html_e('Student reviews', 'wp-user-avatar'); ?></h2>

            <?php if ($notice == 'saved') : ?>
                <p class="ppress-lms-notice"><?php echo $own && $own->comment_approved != '1' ? esc_html__('Thanks! Your review will appear once it’s approved.', 'wp-user-avatar') : esc_html__('Thanks for your review!', 'wp-user-avatar'); ?></p>
            <?php elseif ($notice == 'error') : ?>
                <p class="ppress-lms-notice is-error"><?php esc_html_e('Your review couldn’t be saved. Choose a rating and try again.', 'wp-user-avatar'); ?></p>
            <?php endif; ?>

            <?php if ($rating['count']) : ?>
                <div class="ppress-lms-reviews-summary">
                    <div class="ppress-lms-reviews-average">
                        <strong><?php echo esc_html(number_format_i18n($rating['average'], 1)); ?></strong>
                        <?php echo self::stars($rating['average'], 18); ?>
                        <span class="ppress-lms-muted"><?php echo esc_html(sprintf(_n('%s review', '%s reviews', $rating['count'], 'wp-user-avatar'), number_format_i18n($rating['count']))); ?></span>
                    </div>
                    <ul class="ppress-lms-reviews-bars">
                        <?php for ($stars = 5; $stars >= 1; $stars--) : $percent = $rating['count'] ? round(($distribution[$stars] ?? 0) / $rating['count'] * 100) : 0; ?>
                            <li>
                                <span><?php echo esc_html(sprintf(_n('%d star', '%d stars', $stars, 'wp-user-avatar'), $stars)); ?></span>
                                <span class="ppress-lms-progress"><span style="width:<?php echo esc_attr($percent); ?>%"></span></span>
                                <span class="ppress-lms-muted"><?php echo esc_html($percent); ?>%</span>
                            </li>
                        <?php endfor; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($is_manager) : ?>
                <p class="ppress-lms-muted">
                    <?php esc_html_e('Enrolled students rate and review this course here. You manage this course, so you can’t review it.', 'wp-user-avatar'); ?>
                    <?php if (current_user_can('moderate_comments')) : ?>
                        <a href="<?php echo esc_url(admin_url('edit-comments.php?comment_type=' . self::COMMENT_TYPE . '&p=' . $course->get_id())); ?>"><?php esc_html_e('Moderate reviews', 'wp-user-avatar'); ?></a>
                    <?php endif; ?>
                </p>
            <?php endif; ?>

            <?php if ($can_review) : $own_rating = $own ? (int)get_comment_meta($own->comment_ID, self::META_RATING, true) : 0; ?>
                <form class="ppress-lms-review-form" method="post" action="<?php echo esc_url($course->get_permalink()); ?>">
                    <strong><?php echo $own ? esc_html__('Your review', 'wp-user-avatar') : esc_html__('Rate this course', 'wp-user-avatar'); ?></strong>
                    <fieldset class="ppress-lms-star-input">
                        <legend class="screen-reader-text"><?php esc_html_e('Rating', 'wp-user-avatar'); ?></legend>
                        <?php for ($i = 5; $i >= 1; $i--) : ?>
                            <input type="radio" id="ppress-lms-rating-<?php echo $i; ?>" name="rating" value="<?php echo $i; ?>" <?php checked($own_rating, $i); ?> required>
                            <label for="ppress-lms-rating-<?php echo $i; ?>" title="<?php echo esc_attr(sprintf(_n('%d star', '%d stars', $i, 'wp-user-avatar'), $i)); ?>"><?php echo Frontend::icon('star', 24); ?><span class="screen-reader-text"><?php echo esc_html(sprintf(_n('%d star', '%d stars', $i, 'wp-user-avatar'), $i)); ?></span></label>
                        <?php endfor; ?>
                    </fieldset>
                    <label class="screen-reader-text" for="ppress-lms-review-text"><?php esc_html_e('Your review', 'wp-user-avatar'); ?></label>
                    <textarea id="ppress-lms-review-text" name="review" rows="4" maxlength="5000" placeholder="<?php esc_attr_e('What did you think of the course? (optional)', 'wp-user-avatar'); ?>"><?php echo $own ? esc_textarea(wp_specialchars_decode($own->comment_content, ENT_QUOTES)) : ''; ?></textarea>
                    <input type="hidden" name="ppress_lms_review" value="<?php echo esc_attr($course->get_id()); ?>">
                    <?php wp_nonce_field('ppress_lms_review_' . $course->get_id()); ?>
                    <button type="submit" class="ppress-lms-btn ppress-lms-btn-primary"><?php echo $own ? esc_html__('Update review', 'wp-user-avatar') : esc_html__('Submit review', 'wp-user-avatar'); ?></button>
                </form>
            <?php endif; ?>

            <?php if ( ! empty($reviews)) : ?>
                <ol class="ppress-lms-review-list">
                    <?php foreach ($reviews as $review) : ?>
                        <li class="ppress-lms-review">
                            <?php echo get_avatar($review, 40); ?>
                            <div>
                                <div class="ppress-lms-review-meta">
                                    <strong><?php echo esc_html(Frontend::comment_author_name($review)); ?></strong>
                                    <?php echo self::stars((int)get_comment_meta($review->comment_ID, self::META_RATING, true), 14); ?>
                                    <span class="ppress-lms-muted"><?php echo esc_html(get_comment_date('', $review)); ?></span>
                                </div>
                                <?php if (trim($review->comment_content) !== '') : ?>
                                    <p><?php echo nl2br(esc_html($review->comment_content)); ?></p>
                                <?php endif; ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ol>

                <?php if ($rating['count'] > self::PER_PAGE) : ?>
                    <nav class="ppress-lms-pagination">
                        <?php echo paginate_links([
                            'base'    => str_replace('999999999', '%#%', esc_url(add_query_arg('reviews_page', '999999999'))) . '#ppress-lms-reviews',
                            'format'  => '',
                            'current' => $page,
                            'total'   => (int)ceil($rating['count'] / self::PER_PAGE),
                            'type'    => 'list',
                        ]); ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php
    }

    /**
     * @return array stars => number of approved reviews.
     */
    private static function distribution($course_id)
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT cm.meta_value AS stars, COUNT(*) AS total
             FROM $wpdb->comments c INNER JOIN $wpdb->commentmeta cm ON cm.comment_id = c.comment_ID AND cm.meta_key = %s
             WHERE c.comment_post_ID = %d AND c.comment_type = %s AND c.comment_approved = '1'
             GROUP BY cm.meta_value",
            self::META_RATING,
            $course_id,
            self::COMMENT_TYPE
        ));

        $distribution = [];
        foreach ($rows as $row) {
            $distribution[(int)$row->stars] = (int)$row->total;
        }

        return $distribution;
    }

    public function admin_type($types)
    {
        $types[self::COMMENT_TYPE] = __('Course reviews', 'wp-user-avatar');

        return $types;
    }

    /**
     * Shows the rating next to reviews in the Comments screen.
     *
     * Reviews are plain text, so the stored content is escaped and printed as such rather than the HTML
     * core's comment_text filters produced from it; this also defuses reviews saved before tags were stripped.
     */
    public function admin_stars($text, $comment = null)
    {
        if ( ! is_admin() || ! $comment instanceof \WP_Comment || $comment->comment_type != self::COMMENT_TYPE) return $text;

        $rating = (int)get_comment_meta($comment->comment_ID, self::META_RATING, true);

        $rating = max(0, min(5, $rating));

        return '<p><strong>' . esc_html(str_repeat('★', $rating) . str_repeat('☆', 5 - $rating)) . '</strong></p>' . wpautop(esc_html($comment->comment_content));
    }

    public function sort_option($options)
    {
        if (self::is_enabled()) {
            $options['rating'] = __('Top rated', 'wp-user-avatar');
        }

        return $options;
    }

    public function sort_query($args, $atts, $filters)
    {
        if (($filters['sort'] ?? '') != 'rating') return $args;

        // courses without reviews come last instead of dropping out of the catalog.
        $args['meta_query']['ppress_rating'] = [
            'relation'           => 'OR',
            'ppress_rating_set'  => ['key' => self::COURSE_META_AVERAGE, 'type' => 'DECIMAL(3,1)'],
            'ppress_rating_none' => ['key' => self::COURSE_META_AVERAGE, 'compare' => 'NOT EXISTS'],
        ];
        $args['orderby']             = ['ppress_rating_set' => 'DESC', 'date' => 'DESC'];

        return $args;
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
