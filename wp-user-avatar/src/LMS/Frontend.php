<?php

namespace ProfilePress\Core\LMS;

use ProfilePress\Core\Membership\Models\Subscription\SubscriptionBillingFrequency;
use ProfilePress\Core\RegisterScripts;

if ( ! defined('ABSPATH')) {
    exit;
}

class Frontend
{
    /** @var bool guards against our the_content filter re-entering itself */
    private static $rendering = false;

    /** @var int ID of the lesson being rendered while $rendering is true */
    private static $rendering_lesson_id = 0;

    public function __construct()
    {
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets'], 20);

        add_filter('the_content', [$this, 'filter_content'], 999999);
        add_filter('template_include', [$this, 'focus_mode_template'], 999999);
        add_filter('template_include', [$this, 'course_block_template'], 99);
        add_filter('body_class', [$this, 'body_class']);

        add_action('template_redirect', [$this, 'no_cache_for_logged_in'], 1);
        add_action('template_redirect', [$this, 'handle_enroll_request']);
        add_action('template_redirect', [$this, 'maybe_auto_enroll'], 20);

        add_filter('get_the_excerpt', [$this, 'protect_lesson_excerpt'], 999, 2);
        add_filter('rest_prepare_' . PostTypes::LESSON, [$this, 'protect_rest_lesson'], 10, 3);
        add_filter('rest_request_before_callbacks', [$this, 'protect_rest_unpublished_course_lesson'], 10, 3);
        add_action('template_redirect', [$this, 'unreleased_lesson_404'], 0);
        add_filter('oembed_request_post_id', [$this, 'unreleased_lesson_oembed'], 99);
        add_filter('comments_open', [$this, 'lesson_comments_open'], 10, 2);
        add_filter('comments_array', [$this, 'lesson_comments_array'], 10, 2);
        // comments reached outside the lesson page: REST API, widgets and comment feeds.
        add_filter('the_comments', [$this, 'protect_comment_query'], 10, 2);
        add_filter('comment_feed_where', [$this, 'protect_comment_feed']);
        // a single comment fetched by ID over REST doesn't go through the_comments.
        add_filter('rest_prepare_comment', [$this, 'protect_rest_comment'], 10, 2);

        // searching lesson content would reveal what paid lessons contain.
        add_filter('rest_' . PostTypes::LESSON . '_query', [$this, 'protect_rest_lesson_search']);
        add_filter('wp_sitemaps_posts_query_args', [$this, 'protect_lesson_sitemap'], 10, 2);
        add_action('pre_get_posts', [$this, 'protect_lesson_search']);

        add_filter('ppress_myaccount_tabs', [$this, 'my_account_tab']);
    }

    public static function is_lms_page()
    {
        return is_singular([PostTypes::COURSE, PostTypes::LESSON]) || is_post_type_archive(PostTypes::COURSE) || is_tax(PostTypes::COURSE_CATEGORY);
    }

    /**
     * Course and lesson pages differ per logged-in user (paid lesson content, progress, the enroll button), so a page
     * cache must never store them and serve them to someone else.
     */
    public function no_cache_for_logged_in()
    {
        if ( ! is_user_logged_in() || ! self::is_lms_page()) return;

        self::do_not_cache();
    }

    public static function do_not_cache()
    {
        if ( ! defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);

        if ( ! headers_sent()) nocache_headers();
    }

    public static function is_focus_mode()
    {
        return is_singular(PostTypes::LESSON) && Settings::is_focus_mode_enabled();
    }

    public function enqueue_assets()
    {
        if ( ! self::is_lms_page() &&
             ! ppress_post_content_has_shortcode('profilepress-courses') &&
             ! ppress_post_content_has_shortcode('profilepress-my-courses') &&
             ! ppress_is_my_account_page()
        ) {
            return;
        }

        self::register_assets();

        wp_enqueue_style('ppress-lms');
        wp_enqueue_script('ppress-lms');
    }

    /**
     * The LMS accent colour setting, only when it was changed, so courses otherwise take the theme's accent (see
     * lms.css), or always when the front end doesn't follow the theme (ppress_follow_theme_styles). With it, the text
     * colour for it, for browsers without relative colours.
     *
     * @return string
     */
    public static function accent_css()
    {
        $accent = Settings::accent_color();

        // without the theme's styling it's always printed, as before.
        if (RegisterScripts::follow_theme_styles() && strtolower($accent) === strtolower(Settings::DEFAULT_ACCENT_COLOR)) return '';

        $on_accent = RegisterScripts::accent_contrast_color($accent);

        return sprintf(':root{--ppress-lms-accent:%s;%s}', $accent, '' !== $on_accent ? sprintf('--_pp-lms-on-accent:%s;', $on_accent) : '');
    }

    public static function register_assets()
    {
        static $registered = false;

        // called by blocks, shortcodes and page loads; only register (and add inline styles) once.
        if ($registered) return;
        $registered = true;

        $suffix = RegisterScripts::asset_suffix();

        wp_register_style('ppress-lms', PPRESS_ASSETS_URL . "/css/lms{$suffix}.css", [], PPRESS_VERSION_NUMBER);
        // also here for pages that print the course styles without ProfilePress's front-end stylesheet.
        $theme_preset_css = RegisterScripts::theme_preset_css();
        if ('' !== $theme_preset_css) wp_add_inline_style('ppress-lms', $theme_preset_css);

        $theme_reset_css = RegisterScripts::theme_reset_css();
        if ('' !== $theme_reset_css) wp_add_inline_style('ppress-lms', $theme_reset_css);

        $accent_css = self::accent_css();
        if ('' !== $accent_css) wp_add_inline_style('ppress-lms', $accent_css);

        wp_register_script('ppress-lms', PPRESS_ASSETS_URL . "/js/lms{$suffix}.js", [], PPRESS_VERSION_NUMBER, true);

        wp_localize_script('ppress-lms', 'ppress_lms', [
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce(Ajax::FRONTEND_NONCE),
            'i18n'    => [
                'complete'          => __('Mark as complete', 'wp-user-avatar'),
                'completed'         => __('Completed', 'wp-user-avatar'),
                'complete_continue' => __('Complete & continue', 'wp-user-avatar'),
                'error'             => __('Something went wrong. Please try again.', 'wp-user-avatar'),
                'question_x_of_y'   => __('Question %1$s of %2$s', 'wp-user-avatar'),
                'next'              => __('Next', 'wp-user-avatar'),
                'previous'          => __('Previous', 'wp-user-avatar'),
                'submit'            => __('Submit quiz', 'wp-user-avatar'),
                'submitting'        => __('Submitting…', 'wp-user-avatar'),
                'select_answer'     => __('Select an answer to continue.', 'wp-user-avatar'),
                'select_all'        => __('Select all that apply.', 'wp-user-avatar'),
                'passed'            => __('You passed!', 'wp-user-avatar'),
                'failed'            => __('Not quite there yet', 'wp-user-avatar'),
                'score_summary'     => __('You answered %1$s of %2$s questions correctly. Passing score is %3$s%%.', 'wp-user-avatar'),
                'retake'            => __('Retake quiz', 'wp-user-avatar'),
                'type_answer'       => __('Type your answer', 'wp-user-avatar'),
                'choose'            => __('Choose…', 'wp-user-avatar'),
                'hint_fill'         => __('Type your answer.', 'wp-user-avatar'),
                'hint_match'        => __('Match each item with the right answer.', 'wp-user-avatar'),
                'hint_order'        => __('Put the items in the correct order.', 'wp-user-avatar'),
                'move_up'           => __('Move up', 'wp-user-avatar'),
                'move_down'         => __('Move down', 'wp-user-avatar'),
                'time_up'           => __('Time is up. Your answers were submitted automatically.', 'wp-user-avatar'),
                'attempts_left'     => __('Attempts left: %1$s', 'wp-user-avatar'),
                'no_attempts'       => __('You have used all your attempts for this quiz.', 'wp-user-avatar'),
                'continue'          => __('Continue', 'wp-user-avatar'),
                'back_to_course'    => __('Back to course', 'wp-user-avatar'),
                'review'            => __('Review your answers', 'wp-user-avatar'),
                'correct'           => __('Correct', 'wp-user-avatar'),
                'incorrect'         => __('Incorrect', 'wp-user-avatar'),
                'your_answer'       => __('Your answer', 'wp-user-avatar'),
                'correct_answer'    => __('Correct answer', 'wp-user-avatar'),
                'progress_label'    => __('%1$s of %2$s lessons complete', 'wp-user-avatar'),
                'pending_title'     => __('Waiting for grading', 'wp-user-avatar'),
                /* translators: 1: correct answers, 2: questions graded automatically */
                'pending_summary'   => __('You got %1$s of the %2$s automatically graded questions right. Your instructor will grade the rest, and you\'ll be emailed the result.', 'wp-user-avatar'),
                'pending_only'      => __('Your instructor will grade your answers, and you\'ll be emailed the result.', 'wp-user-avatar'),
            ]
        ]);
    }

    /**
     * Locates a template, allowing themes to override it at your-theme/profilepress/lms/{name}.php
     */
    public static function locate_template($name)
    {
        $theme_template = locate_template(['profilepress/lms/' . $name . '.php']);

        $template = $theme_template ?: dirname(__FILE__) . '/templates/' . $name . '.php';

        return apply_filters('ppress_lms_template', $template, $name);
    }

    public static function render($name, $vars = [])
    {
        extract($vars, EXTR_SKIP);

        ob_start();
        include self::locate_template($name);

        return ob_get_clean();
    }

    /**
     * Block themes would wrap the course page in their single-post template (the post's featured image, author and
     * category line, comments, more posts). Use the theme's header and footer around the course page instead, as the
     * catalog does. Classic themes keep their own single template.
     */
    public function course_block_template($template)
    {
        if ( ! is_singular(PostTypes::COURSE) || ! function_exists('wp_is_block_theme') || ! wp_is_block_theme()) return $template;

        if ( ! apply_filters('ppress_lms_course_block_template', true)) return $template;

        return self::locate_template('course-page');
    }

    public function filter_content($content)
    {
        $post = get_post();

        if ( ! $post) return $content;

        if (self::$rendering) {
            // lesson content embedded inside the lesson being rendered (e.g. a post content block) is still access-checked.
            if ($post->post_type == PostTypes::LESSON && (int)$post->ID !== self::$rendering_lesson_id) {
                return Access::can_view_lesson(get_current_user_id(), new Lesson($post)) ? $content : '';
            }

            return $content;
        }

        $is_lesson_page = $post->post_type == PostTypes::LESSON && is_singular(PostTypes::LESSON) && in_the_loop() && is_main_query();

        // lesson content rendered anywhere else (feeds, secondary loops, page builders) must respect access rules.
        if ($post->post_type == PostTypes::LESSON && ! $is_lesson_page) {
            return Access::can_view_lesson(get_current_user_id(), new Lesson($post)) ? $content : '';
        }

        if ( ! in_the_loop() || ! is_main_query()) return $content;

        if ($post->post_type == PostTypes::COURSE && is_singular(PostTypes::COURSE)) {

            self::$rendering = true;
            $output          = self::render('course', [
                'course'      => new Course($post),
                'user_id'     => get_current_user_id(),
                'description' => $content
            ]);
            self::$rendering = false;

            return $output;
        }

        if ($post->post_type == PostTypes::LESSON && is_singular(PostTypes::LESSON)) {

            $lesson = new Lesson($post);

            self::$rendering           = true;
            self::$rendering_lesson_id = $lesson->get_id();
            $output                    = self::render('lesson-inline', [
                'lesson'  => $lesson,
                'course'  => $lesson->get_course(),
                'user_id' => get_current_user_id(),
                'content' => $content
            ]);
            self::$rendering           = false;
            self::$rendering_lesson_id = 0;

            return $output;
        }

        return $content;
    }

    /**
     * Renders the lesson body (video, content, resources or quiz).
     */
    public static function lesson_body(Lesson $lesson, $content = null)
    {
        if (post_password_required($lesson->post)) {
            return get_the_password_form($lesson->post);
        }

        if (is_null($content)) {
            self::$rendering           = true;
            self::$rendering_lesson_id = $lesson->get_id();
            $content                   = apply_filters('the_content', $lesson->post->post_content);
            self::$rendering           = false;
            self::$rendering_lesson_id = 0;
        }

        return self::render('lesson-body', ['lesson' => $lesson, 'content' => $content, 'user_id' => get_current_user_id()]);
    }

    public function focus_mode_template($template)
    {
        if ( ! self::is_focus_mode()) return $template;

        $lesson = new Lesson(get_queried_object_id());

        if ( ! $lesson->exists() || ! $lesson->get_course()->exists()) return $template;

        // theme stylesheets fight the focus mode layout so only keep core and plugin styles.
        add_action('wp_print_styles', [$this, 'dequeue_theme_styles'], 999999);

        return self::locate_template('focus-mode');
    }

    public function dequeue_theme_styles()
    {
        if ( ! apply_filters('ppress_lms_focus_mode_dequeue_theme_styles', true)) return;

        $theme_root = wp_normalize_path(get_theme_root_uri());

        foreach (wp_styles()->queue as $handle) {
            $src = wp_styles()->registered[$handle]->src ?? '';
            if (is_string($src) && $src !== '' && strpos(wp_normalize_path($src), $theme_root) !== false) {
                wp_dequeue_style($handle);
            }
        }
    }

    public function body_class($classes)
    {
        if (self::is_lms_page()) {
            $classes[] = 'ppress-lms-page';
        }

        if (self::is_focus_mode()) {
            $classes[] = 'ppress-lms-focus-mode';
        }

        return $classes;
    }

    /**
     * Enrolls the current user in a free/registered course and sends them to the first lesson.
     */
    public function handle_enroll_request()
    {
        if (empty($_GET['ppress_lms_enroll'])) return;

        $course = new Course(absint($_GET['ppress_lms_enroll']));

        if ( ! $course->exists()) return;

        if ( ! is_user_logged_in()) {
            wp_safe_redirect(ppress_login_url($course->get_permalink()));
            exit;
        }

        if ( ! wp_verify_nonce(ppressGET_var('_wpnonce'), 'ppress_lms_enroll_' . $course->get_id())) {
            wp_safe_redirect($course->get_permalink());
            exit;
        }

        $user_id = get_current_user_id();

        if (Access::has_course_access($user_id, $course)) {

            $source = Progress::enrollment_source($course);

            // re-enrolling restarts a time-limited access period, which only a new purchase may do for paid courses;
            // free courses can be restarted once access has ended.
            if ( ! Repository::get_enrollment($user_id, $course->get_id()) || $source == Repository::SOURCE_FREE) {
                Repository::enroll($user_id, $course->get_id(), $source);
            }

            $lesson = Progress::get_resume_lesson($user_id, $course);

            wp_safe_redirect($lesson ? $lesson->get_permalink() : $course->get_permalink());
            exit;
        }

        wp_safe_redirect($course->get_permalink());
        exit;
    }

    /**
     * Records the enrollment (for progress and drip schedules) the first time a student with access opens a lesson.
     */
    public function maybe_auto_enroll()
    {
        if ( ! is_singular(PostTypes::LESSON) || ! is_user_logged_in()) return;

        $lesson  = new Lesson(get_queried_object_id());
        $course  = $lesson->get_course();
        $user_id = get_current_user_id();

        if ( ! $course->exists() || Access::can_manage($user_id, $course->get_id())) return;

        if ( ! Access::has_course_access($user_id, $course)) return;

        if ( ! Repository::get_enrollment($user_id, $course->get_id())) {
            Repository::enroll($user_id, $course->get_id(), Progress::enrollment_source($course));
        } else {
            Repository::touch_enrollment($user_id, $course->get_id());
        }
    }

    public function protect_lesson_excerpt($excerpt, $post = null)
    {
        if ( ! $post instanceof \WP_Post || $post->post_type != PostTypes::LESSON) return $excerpt;

        if (Access::can_view_lesson(get_current_user_id(), new Lesson($post))) return $excerpt;

        return '';
    }

    /**
     * Lessons are published even inside draft or private courses, whose content isn't out yet. True when the
     * lesson's course isn't published and the current user can't edit it.
     *
     * @param \WP_Post $lesson
     *
     * @return bool
     */
    public static function is_unreleased_lesson($lesson)
    {
        if ( ! $lesson instanceof \WP_Post || PostTypes::LESSON !== $lesson->post_type) return false;

        $course_id = (int)$lesson->post_parent;

        return 'publish' !== get_post_status($course_id) && ! current_user_can('edit_post', $course_id ?: $lesson->ID);
    }

    /**
     * The lesson page of an unreleased lesson (see is_unreleased_lesson()) is a 404, as its course's is.
     */
    public function unreleased_lesson_404()
    {
        if ( ! is_singular(PostTypes::LESSON) || ! self::is_unreleased_lesson(get_queried_object())) return;

        global $wp_query;
        $wp_query->set_404();
        status_header(404);
        nocache_headers();
    }

    /**
     * oEmbed (/oembed/1.0/embed?url=) of an unreleased lesson: no post, so a 404, not its title.
     *
     * @param int $post_id
     *
     * @return int
     */
    public function unreleased_lesson_oembed($post_id)
    {
        return self::is_unreleased_lesson(get_post($post_id)) ? 0 : $post_id;
    }

    /**
     * The collection endpoint leaves unreleased lessons out (only_published_courses()); the single-item endpoint
     * (/wp/v2/<lesson>/<id>) returned their title and link. Refused before the controller runs, as rest_prepare_*
     * can't return an error.
     *
     * @param mixed $response
     * @param array $handler
     * @param \WP_REST_Request $request
     *
     * @return mixed
     */
    public function protect_rest_unpublished_course_lesson($response, $handler, $request)
    {
        if (null !== $response || ! $request instanceof \WP_REST_Request) return $response;

        $rest_base = get_post_type_object(PostTypes::LESSON)->rest_base ?? '';
        $rest_base = $rest_base ?: PostTypes::LESSON;

        if ( ! preg_match('#^/wp/v2/' . preg_quote($rest_base, '#') . '/(\d+)/?$#i', (string)$request->get_route(), $matches)) return $response;

        if (self::is_unreleased_lesson(get_post((int)$matches[1]))) {
            return new \WP_Error('rest_post_invalid_id', __('Invalid post ID.'), ['status' => 404]);
        }

        return $response;
    }

    /**
     * @param \WP_REST_Response $response
     * @param \WP_Post $post
     */
    public function protect_rest_lesson($response, $post, $request)
    {
        if (Access::can_view_lesson(get_current_user_id(), new Lesson($post))) return $response;

        $data = $response->get_data();

        if (isset($data['content'])) {
            $data['content'] = ['rendered' => '', 'protected' => true];
        }

        if (isset($data['excerpt'])) {
            $data['excerpt'] = ['rendered' => '', 'protected' => true];
        }

        $response->set_data($data);

        return $response;
    }

    public function lesson_comments_open($open, $post_id)
    {
        if ($open && get_post_type($post_id) == PostTypes::LESSON) {
            return Access::can_view_lesson(get_current_user_id(), new Lesson($post_id));
        }

        return $open;
    }

    public function lesson_comments_array($comments, $post_id)
    {
        if (get_post_type($post_id) == PostTypes::LESSON && ! Access::can_view_lesson(get_current_user_id(), new Lesson($post_id))) {
            return [];
        }

        return $comments;
    }

    /**
     * @param \WP_Comment[] $comments
     */
    public function protect_comment_query($comments, $query = null)
    {
        // moderators keep wp-admin's moderation screens; anyone else there (e.g. the Dashboard's Activity widget) is
        // filtered like the front end. The query may also return IDs only, which we can't map to posts.
        if ( ! is_array($comments) || (is_admin() && ! wp_doing_ajax() && current_user_can('moderate_comments')) || current_user_can(PostTypes::manage_capability())) return $comments;

        $allowed = [];

        return array_values(array_filter($comments, function ($comment) use (&$allowed) {

            if ( ! is_object($comment)) return true;

            $post_id = (int)$comment->comment_post_ID;

            if ( ! isset($allowed[$post_id])) {
                $allowed[$post_id] = get_post_type($post_id) != PostTypes::LESSON ||
                                     Access::can_view_lesson(get_current_user_id(), new Lesson($post_id));
            }

            return $allowed[$post_id];
        }));
    }

    public function protect_comment_feed($where)
    {
        global $wpdb;

        if (current_user_can(PostTypes::manage_capability())) return $where;

        // single-post comment feeds query comments without joining the posts table, so filter by subquery.
        return $where . $wpdb->prepare(" AND $wpdb->comments.comment_post_ID NOT IN (SELECT ID FROM $wpdb->posts WHERE post_type = %s)", PostTypes::LESSON);
    }

    /**
     * @param \WP_REST_Response $response
     * @param \WP_Comment $comment
     */
    public function protect_rest_comment($response, $comment)
    {
        if ( ! $comment || get_post_type($comment->comment_post_ID) != PostTypes::LESSON) return $response;

        if (current_user_can(PostTypes::manage_capability()) || Access::can_view_lesson(get_current_user_id(), new Lesson($comment->comment_post_ID))) {
            return $response;
        }

        return new \WP_Error('rest_forbidden', esc_html__('Sorry, you are not allowed to read this comment.', 'wp-user-avatar'), ['status' => rest_authorization_required_code()]);
    }

    public function protect_rest_lesson_search($args)
    {
        if ( ! current_user_can(PostTypes::manage_capability())) {
            unset($args['s']);
            $args = self::only_published_courses($args);
        }

        return $args;
    }

    /**
     * Limits a lesson query to lessons of published courses, so lessons of draft or private courses aren't listed.
     */
    public static function only_published_courses($args)
    {
        $published = array_map(function (Course $course) {
            return $course->get_id();
        }, Course::all());

        $allowed = ! empty($args['post_parent__in']) ? array_intersect(array_map('absint', (array)$args['post_parent__in']), $published) : $published;

        $args['post_parent__in'] = ! empty($allowed) ? array_values($allowed) : [0];

        return $args;
    }

    public function protect_lesson_sitemap($args, $post_type)
    {
        return $post_type == PostTypes::LESSON ? self::only_published_courses($args) : $args;
    }

    /**
     * @param \WP_Query $query
     */
    public function protect_lesson_search($query)
    {
        if (is_admin() || ! $query->is_search() || current_user_can(PostTypes::manage_capability())) return;

        $post_types = (array)$query->get('post_type');

        if (in_array(PostTypes::LESSON, $post_types, true)) {
            $post_types = array_values(array_diff($post_types, [PostTypes::LESSON]));
            $query->set('post_type', ! empty($post_types) ? $post_types : 'none');
        }
    }

    public function my_account_tab($tabs)
    {
        $tabs['ppress-my-courses'] = [
            'title'    => esc_html__('My Courses', 'wp-user-avatar'),
            'endpoint' => esc_html(ppress_settings_by_key('myac_my_courses_endpoint', 'my-courses', true)),
            'priority' => 15,
            'icon'     => 'school',
            // a site that doesn't use courses doesn't list the tab. Its URL is always registered: the tab list feeds
            // the rewrite rules, built before the course post type exists and kept until the next flush.
            'visible'  => function () {
                return self::has_published_courses() || (bool)Repository::get_user_enrollments(get_current_user_id());
            },
            'callback' => function () {
                echo '<div class="profilepress-myaccount-orders-subs">';
                printf('<h2>%s</h2>', esc_html__('My Courses', 'wp-user-avatar'));
                echo self::render('my-courses', ['user_id' => get_current_user_id(), 'columns' => 2]);
                echo '</div>';
            }
        ];

        return $tabs;
    }

    public static function has_published_courses()
    {
        $counts = wp_count_posts(PostTypes::COURSE);

        return ! empty($counts->publish);
    }

    /** ---------------------------------- Template helpers ---------------------------------- */

    public static function format_duration($minutes)
    {
        $minutes = absint($minutes);

        if ($minutes < 1) return '';

        if ($minutes < 60) {
            /* translators: %d: number of minutes */
            return sprintf(_n('%d min', '%d mins', $minutes, 'wp-user-avatar'), $minutes);
        }

        $hours = floor($minutes / 60);
        $mins  = $minutes % 60;

        /* translators: %d: number of hours */
        $output = sprintf(_n('%d hr', '%d hrs', $hours, 'wp-user-avatar'), $hours);

        if ($mins > 0) {
            /* translators: %d: number of minutes */
            $output .= ' ' . sprintf(_n('%d min', '%d mins', $mins, 'wp-user-avatar'), $mins);
        }

        return $output;
    }

    public static function enroll_url(Course $course)
    {
        return wp_nonce_url(add_query_arg('ppress_lms_enroll', $course->get_id(), $course->get_permalink()), 'ppress_lms_enroll_' . $course->get_id());
    }

    /**
     * Primary call to action for a course for the given user.
     *
     * @return array ['state' => string, 'label' => string, 'url' => string, 'price' => string, 'billing' => string, 'plans' => PlanEntity[]]
     */
    public static function course_cta($user_id, Course $course)
    {
        $cta = ['state' => '', 'label' => '', 'url' => '', 'price' => '', 'billing' => '', 'plans' => [], 'secondary' => []];

        $access_type = $course->get_access_type();

        if ($access_type == Course::ACCESS_FREE || $access_type == Course::ACCESS_REGISTERED) {
            $cta['price'] = esc_html__('Free', 'wp-user-avatar');
        }

        if (Access::has_course_access($user_id, $course)) {

            $progress = $user_id ? Progress::get_course_progress($user_id, $course) : ['completed' => 0, 'total' => 0, 'percent' => 0];

            $resume = $user_id ? Progress::get_resume_lesson($user_id, $course) : $course->get_first_lesson();

            if ( ! $resume) {
                $cta['state'] = 'empty';
                $cta['label'] = esc_html__('Coming soon', 'wp-user-avatar');

                return apply_filters('ppress_lms_course_cta', $cta, $user_id, $course);
            }

            if ($user_id && $progress['total'] > 0 && $progress['completed'] >= $progress['total']) {
                $cta['state'] = 'completed';
                $cta['label'] = esc_html__('Review course', 'wp-user-avatar');
                $cta['url']   = $course->get_first_lesson()->get_permalink();
            } elseif ($user_id && $progress['completed'] > 0) {
                $cta['state'] = 'in-progress';
                $cta['label'] = esc_html__('Continue course', 'wp-user-avatar');
                $cta['url']   = $resume->get_permalink();
            } else {
                $cta['state'] = 'start';
                $cta['label'] = esc_html__('Start course', 'wp-user-avatar');
                $cta['url']   = $user_id ? self::enroll_url($course) : $resume->get_permalink();
            }

            return apply_filters('ppress_lms_course_cta', $cta, $user_id, $course);
        }

        if ($access_type == Course::ACCESS_REGISTERED) {
            $cta['state']       = 'login';
            $cta['label']       = esc_html__('Sign in to start', 'wp-user-avatar');
            $cta['url']         = ppress_login_url($course->get_permalink());
            $cta['secondary'][] = ['label' => esc_html__('Create a free account', 'wp-user-avatar'), 'url' => ppress_registration_url($course->get_permalink())];

            return apply_filters('ppress_lms_course_cta', $cta, $user_id, $course);
        }

        $plan = $course->get_primary_plan();

        if ( ! $plan) {
            $cta['state'] = 'unavailable';
            $cta['label'] = esc_html__('Enrollment closed', 'wp-user-avatar');

            return apply_filters('ppress_lms_course_cta', $cta, $user_id, $course);
        }

        $cta['state']   = 'purchase';
        $cta['label']   = (float)$plan->get_price() > 0 ? esc_html__('Enroll now', 'wp-user-avatar') : esc_html__('Enroll for free', 'wp-user-avatar');
        $cta['url']     = $plan->get_checkout_url();
        $cta['price']   = (float)$plan->get_price() > 0 ? ppress_display_amount($plan->get_price()) : esc_html__('Free', 'wp-user-avatar');
        $cta['billing'] = $plan->is_recurring() ? SubscriptionBillingFrequency::get_label($plan->get_billing_frequency()) : '';
        $cta['plans']   = $course->get_plans();

        if ( ! $user_id) {
            $cta['secondary'][] = ['label' => esc_html__('Already enrolled? Sign in', 'wp-user-avatar'), 'url' => ppress_login_url($course->get_permalink())];
        }

        return apply_filters('ppress_lms_course_cta', $cta, $user_id, $course);
    }

    /**
     * Message and call to action displayed in place of a locked lesson.
     */
    public static function lock_message($access, Course $course, $user_id)
    {
        return apply_filters('ppress_lms_lock_message', self::default_lock_message($access, $course, $user_id), $access, $course, $user_id);
    }

    private static function default_lock_message($access, Course $course, $user_id)
    {
        switch ($access['reason']) {
            case Access::LOCK_DRIP:
                return [
                    'title'   => esc_html__('This lesson isn’t available yet', 'wp-user-avatar'),
                    'message' => sprintf(
                    /* translators: %s: date */
                        esc_html__('It unlocks on %s. Keep going with the lessons available to you in the meantime.', 'wp-user-avatar'),
                        '<strong>' . esc_html(wp_date(get_option('date_format'), $access['available_at'])) . '</strong>'
                    ),
                    'cta'     => []
                ];
            case Access::LOCK_SEQUENTIAL:
                $resume = Progress::get_resume_lesson($user_id, $course);

                return [
                    'title'   => esc_html__('Complete the previous lessons first', 'wp-user-avatar'),
                    'message' => esc_html__('This course is designed to be taken in order. Finish the earlier lessons to unlock this one.', 'wp-user-avatar'),
                    'cta'     => $resume ? ['label' => esc_html__('Go to my next lesson', 'wp-user-avatar'), 'url' => $resume->get_permalink()] : []
                ];
            case Access::LOCK_UNAVAILABLE:
                return [
                    'title'   => esc_html__('This lesson isn’t available right now', 'wp-user-avatar'),
                    'message' => esc_html__('It will be back soon. Keep going with the other lessons in the meantime.', 'wp-user-avatar'),
                    'cta'     => []
                ];
            case Access::LOCK_LOGIN:
                return [
                    'title'   => esc_html__('Sign in to continue', 'wp-user-avatar'),
                    'message' => esc_html__('Sign in or create a free account to access this lesson and track your progress.', 'wp-user-avatar'),
                    'cta'     => ['label' => esc_html__('Sign in', 'wp-user-avatar'), 'url' => ppress_login_url(get_permalink())]
                ];
            default:
                $cta = self::course_cta($user_id, $course);

                return [
                    'title'   => esc_html__('This lesson is part of a paid course', 'wp-user-avatar'),
                    'message' => esc_html__('Enroll in the course to unlock every lesson, track your progress and pick up where you left off.', 'wp-user-avatar'),
                    'cta'     => ! empty($cta['url']) ? ['label' => $cta['label'], 'url' => $cta['url'], 'price' => $cta['price'], 'billing' => $cta['billing']] : []
                ];
        }
    }

    public static function lesson_type_label(Lesson $lesson)
    {
        return Lesson::types()[$lesson->get_type()] ?? '';
    }

    public static function video_embed($url)
    {
        if (empty($url)) return '';

        // wp_oembed_get() makes a remote request on every call so cache the result.
        $cache_key = 'ppress_lms_oembed_' . md5($url);
        $html      = get_transient($cache_key);

        if ($html === false) {
            $html = wp_oembed_get($url);
            set_transient($cache_key, $html ?: '', $html ? WEEK_IN_SECONDS : HOUR_IN_SECONDS);
        }

        // embed YouTube and Vimeo directly when the oEmbed request fails (e.g. the site can't reach the provider).
        if ( ! $html) {
            $embed_url = '';

            if (preg_match('~(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})~', $url, $m)) {
                $embed_url = 'https://www.youtube-nocookie.com/embed/' . $m[1] . '?rel=0';
            } elseif (preg_match('~vimeo\.com/(?:video/)?(\d+)~', $url, $m)) {
                $embed_url = 'https://player.vimeo.com/video/' . $m[1];
            }

            if ($embed_url) {
                $html = sprintf(
                    '<iframe src="%s" title="%s" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; fullscreen" allowfullscreen loading="lazy"></iframe>',
                    esc_url($embed_url), esc_attr__('Lesson video', 'wp-user-avatar')
                );
            }
        }

        if ( ! $html) {
            $ext = strtolower(pathinfo(wp_parse_url($url, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION));

            if (in_array($ext, wp_get_video_extensions(), true)) {
                $html = wp_video_shortcode(['src' => $url, 'preload' => 'metadata']);
            } else {
                $html = sprintf('<a href="%1$s" target="_blank" rel="noopener">%1$s</a>', esc_url($url));
            }
        }

        return apply_filters('ppress_lms_video_embed', $html, $url);
    }

    /**
     * The name to show for a student's review or Q&A post. WordPress sets a new user's display name to their
     * username, so when it still is, show their first name and last initial instead (or the username if they
     * have no name). A display name the user chose is kept.
     *
     * @param \WP_Comment $comment
     */
    public static function comment_author_name($comment)
    {
        $user = $comment->user_id ? get_userdata($comment->user_id) : false;

        if ( ! $user) return get_comment_author($comment);

        $name = $user->display_name;

        if ($name === '' || $name === $user->user_login) {
            $first = trim($user->first_name);
            $last  = trim($user->last_name);
            if ($first !== '') {
                $name = $last !== '' ? $first . ' ' . mb_substr($last, 0, 1) . '.' : $first;
            } elseif ($last !== '') {
                $name = $last;
            } else {
                $name = $user->user_login;
            }
        }

        return apply_filters('ppress_lms_comment_author_name', $name, $comment, $user);
    }

    public static function icon($name, $size = 20)
    {
        $paths = [
            'check'         => '<polyline points="20 6 9 17 4 12"/>',
            'check-circle'  => '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>',
            'circle'        => '<circle cx="12" cy="12" r="10"/>',
            'lock'          => '<rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
            'play'          => '<circle cx="12" cy="12" r="10"/><polygon points="10 8 16 12 10 16 10 8"/>',
            'text'          => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>',
            'video'         => '<polygon points="23 7 16 12 23 17 23 7"/><rect x="1" y="5" width="15" height="14" rx="2" ry="2"/>',
            'quiz'          => '<circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
            'clock'         => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
            'calendar'      => '<rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>',
            'chevron-down'  => '<polyline points="6 9 12 15 18 9"/>',
            'chevron-left'  => '<polyline points="15 18 9 12 15 6"/>',
            'chevron-right' => '<polyline points="9 18 15 12 9 6"/>',
            'menu'          => '<line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/>',
            'sidebar'       => '<rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><line x1="9" y1="3" x2="9" y2="21"/>',
            'x'             => '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
            'download'      => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
            'award'         => '<circle cx="12" cy="8" r="7"/><polyline points="8.21 13.89 7 23 12 20 17 23 15.79 13.88"/>',
            'users'         => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
            'bar-chart'     => '<line x1="12" y1="20" x2="12" y2="10"/><line x1="18" y1="20" x2="18" y2="4"/><line x1="6" y1="20" x2="6" y2="16"/>',
            'book'          => '<path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>',
            'arrow-left'    => '<line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/>',
            'arrow-right'   => '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>',
            'paperclip'     => '<path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/>',
            'moon'          => '<path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>',
            'sun'           => '<circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"/><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"/>',
            'message'       => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
            'star'          => '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>',
            'search'        => '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>',
            'eye'           => '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>',
            'smartphone'    => '<rect x="5" y="2" width="14" height="20" rx="2" ry="2"/><line x1="12" y1="18" x2="12.01" y2="18"/>',
            'infinity'      => '<path d="M18.18 8.18a5.4 5.4 0 0 1 0 7.64 5.4 5.4 0 0 1-7.64 0L12 14l-1.46-1.46a5.4 5.4 0 0 0-7.64 0 5.4 5.4 0 0 0 7.64 7.64M5.82 15.82a5.4 5.4 0 0 1 0-7.64 5.4 5.4 0 0 1 7.64 0L12 10"/>',
        ];

        $path = $paths[$name] ?? $paths['circle'];

        return sprintf(
            '<svg class="ppress-lms-icon ppress-lms-icon-%1$s" xmlns="http://www.w3.org/2000/svg" width="%2$d" height="%2$d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">%3$s</svg>',
            esc_attr($name), absint($size), $path
        );
    }

    public static function lesson_icon(Lesson $lesson)
    {
        switch ($lesson->get_type()) {
            case Lesson::TYPE_QUIZ:
                $icon = self::icon('quiz', 16);
                break;
            case Lesson::TYPE_VIDEO:
                $icon = self::icon('video', 16);
                break;
            default:
                $icon = self::icon('text', 16);
        }

        return apply_filters('ppress_lms_lesson_icon', $icon, $lesson);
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
