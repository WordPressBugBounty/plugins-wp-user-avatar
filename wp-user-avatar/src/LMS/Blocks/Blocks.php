<?php

namespace ProfilePress\Core\LMS\Blocks;

use ProfilePress\Core\LMS\Access;
use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\Frontend;
use ProfilePress\Core\LMS\PostTypes;
use ProfilePress\Core\LMS\Progress;
use ProfilePress\Core\LMS\Shortcodes;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Gutenberg blocks for courses. They are dynamic (rendered on the server), so they always reflect the latest course
 * data and work in block themes' site editor.
 *
 * - Course Catalog: grid of courses, optionally by category.
 * - My Courses: the signed-in student's courses with progress.
 * - Course Enroll: price and enroll / continue button for a course, for sales pages.
 * - Course Progress: the student's progress in a course with a continue button.
 * - Course Outline: a course's sections and lessons.
 */
class Blocks
{
    const CATEGORY = 'profilepress-courses';

    public function __construct()
    {
        add_action('init', [$this, 'register'], 20);
        add_filter('block_categories_all', [$this, 'category']);
    }

    public function category($categories)
    {
        array_unshift($categories, [
            'slug'  => self::CATEGORY,
            'title' => __('ProfilePress Courses', 'wp-user-avatar'),
            'icon'  => null,
        ]);

        return $categories;
    }

    private static function course_attribute()
    {
        // 0 means "the course being viewed", for course templates in block themes.
        return ['courseId' => ['type' => 'number', 'default' => 0]];
    }

    public function register()
    {
        if ( ! function_exists('register_block_type')) return;

        Frontend::register_assets();

        wp_register_script(
            'ppress-lms-blocks',
            PPRESS_ASSETS_URL . '/js/admin/lms-blocks.js',
            ['wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-data', 'wp-core-data', 'wp-i18n'],
            PPRESS_VERSION_NUMBER,
            true
        );

        wp_set_script_translations('ppress-lms-blocks', 'wp-user-avatar', plugin_dir_path(PROFILEPRESS_SYSTEM_FILE_PATH) . 'languages');

        wp_localize_script('ppress-lms-blocks', 'ppress_lms_blocks', apply_filters('ppress_lms_blocks_editor_data', [
            'category'   => self::CATEGORY,
            'categories' => array_map(function ($term) {
                return ['value' => $term->slug, 'label' => $term->name];
            }, (array)get_terms(['taxonomy' => PostTypes::COURSE_CATEGORY, 'hide_empty' => false])),
        ]));

        $common = [
            'editor_script' => 'ppress-lms-blocks',
            'style'         => 'ppress-lms',
            'view_script'   => 'ppress-lms',
        ];

        register_block_type('profilepress/course-catalog', $common + [
                'attributes'      => [
                    'columns'  => ['type' => 'number', 'default' => 3],
                    'limit'    => ['type' => 'number', 'default' => 12],
                    'category' => ['type' => 'string', 'default' => ''],
                    'orderby'  => ['type' => 'string', 'default' => 'date'],
                    'showFilters' => ['type' => 'boolean', 'default' => true],
                ],
                'render_callback' => [$this, 'render_catalog'],
            ]);

        register_block_type('profilepress/my-courses', $common + [
                'attributes'      => ['columns' => ['type' => 'number', 'default' => 3]],
                'render_callback' => [$this, 'render_my_courses'],
            ]);

        register_block_type('profilepress/course-enroll', $common + [
                'attributes'      => self::course_attribute() + ['showImage' => ['type' => 'boolean', 'default' => true]],
                'render_callback' => [$this, 'render_enroll'],
            ]);

        register_block_type('profilepress/course-progress', $common + [
                'attributes'      => self::course_attribute(),
                'render_callback' => [$this, 'render_progress'],
            ]);

        register_block_type('profilepress/course-outline', $common + [
                'attributes'      => self::course_attribute(),
                'render_callback' => [$this, 'render_outline'],
            ]);
    }

    private static function is_editor_preview()
    {
        return defined('REST_REQUEST') && REST_REQUEST && current_user_can('edit_posts');
    }

    /**
     * @return Course|false
     */
    private static function resolve_course($attributes)
    {
        $course_id = absint($attributes['courseId'] ?? 0);

        if ( ! $course_id) {
            $post = get_post();
            if ($post && $post->post_type == PostTypes::COURSE) {
                $course_id = $post->ID;
            }
        }

        $course = new Course($course_id);

        if ( ! $course->exists()) return false;

        // unpublished courses only render for people who can manage them.
        if ( ! $course->is_published() && ! Access::can_manage(get_current_user_id(), $course->get_id())) return false;

        return $course;
    }

    private static function placeholder($message)
    {
        if ( ! self::is_editor_preview()) return '';

        return sprintf('<div class="ppress-lms ppress-lms-empty"><p>%s</p></div>', esc_html($message));
    }

    private static function wrap($html, $attributes, $class)
    {
        if ($html === '') return '';

        // block supports only exist while a block is rendering; Elementor widgets reuse these renderers outside of that.
        $in_block = class_exists('\WP_Block_Supports') && ! empty(\WP_Block_Supports::$block_to_render);

        $wrapper = $in_block ? get_block_wrapper_attributes(['class' => $class]) : '';

        if ($wrapper === '') $wrapper = 'class="' . esc_attr($class) . '"';

        return sprintf('<div %s>%s</div>', $wrapper, $html);
    }

    public function render_catalog($attributes)
    {
        $html = Shortcodes::get_instance()->courses([
            'columns'  => absint($attributes['columns'] ?? 3),
            'limit'    => intval($attributes['limit'] ?? 12) ?: -1,
            'category' => sanitize_title($attributes['category'] ?? ''),
            'orderby'  => in_array($attributes['orderby'] ?? '', ['date', 'title', 'menu_order', 'modified'], true) ? $attributes['orderby'] : 'date',
            'order'    => ($attributes['orderby'] ?? '') == 'title' ? 'ASC' : 'DESC',
            'filters'  => ! empty($attributes['showFilters']) ? 'yes' : 'no',
        ]);

        return self::wrap($html, $attributes, 'ppress-lms-block-catalog');
    }

    public function render_my_courses($attributes)
    {
        $html = Shortcodes::get_instance()->my_courses(['columns' => absint($attributes['columns'] ?? 3)]);

        return self::wrap($html, $attributes, 'ppress-lms-block-my-courses');
    }

    public function render_enroll($attributes)
    {
        // shows the logged-in student's own state, so the page mustn't be cached for someone else.
        if (is_user_logged_in()) Frontend::do_not_cache();

        $course = self::resolve_course($attributes);

        if ( ! $course) return self::placeholder(__('Select a course to show its enroll card.', 'wp-user-avatar'));

        $html = '<div class="ppress-lms">' . Frontend::render('enroll-card', [
                'course'     => $course,
                'user_id'    => get_current_user_id(),
                'show_media' => ! empty($attributes['showImage']),
            ]) . '</div>';

        return self::wrap($html, $attributes, 'ppress-lms-block-enroll');
    }

    public function render_progress($attributes)
    {
        // shows the logged-in student's own state, so the page mustn't be cached for someone else.
        if (is_user_logged_in()) Frontend::do_not_cache();

        $course = self::resolve_course($attributes);

        if ( ! $course) return self::placeholder(__('Select a course to show the student’s progress.', 'wp-user-avatar'));

        $user_id = get_current_user_id();

        if ( ! $user_id || ! Access::has_course_access($user_id, $course)) {
            return self::placeholder(__('Course progress is shown to enrolled students.', 'wp-user-avatar'));
        }

        $progress = Progress::get_course_progress($user_id, $course);
        $cta      = Frontend::course_cta($user_id, $course);

        ob_start();
        ?>
        <div class="ppress-lms ppress-lms-card ppress-lms-progress-card">
            <div class="ppress-lms-progress-card-text">
                <strong><?php echo esc_html($course->get_title()); ?></strong>
                <span class="ppress-lms-muted"><?php printf(esc_html__('%1$s of %2$s lessons complete', 'wp-user-avatar'), $progress['completed'], $progress['total']); ?></span>
                <div class="ppress-lms-progress"><span style="width:<?php echo esc_attr($progress['percent']); ?>%"></span></div>
            </div>
            <?php if ( ! empty($cta['url'])) : ?>
                <a class="ppress-lms-btn ppress-lms-btn-primary" href="<?php echo esc_url($cta['url']); ?>"><?php echo esc_html($cta['label']); ?></a>
            <?php endif; ?>
        </div>
        <?php

        return self::wrap(ob_get_clean(), $attributes, 'ppress-lms-block-progress');
    }

    public function render_outline($attributes)
    {
        // shows the logged-in student's own state, so the page mustn't be cached for someone else.
        if (is_user_logged_in()) Frontend::do_not_cache();

        $course = self::resolve_course($attributes);

        if ( ! $course) return self::placeholder(__('Select a course to show its outline.', 'wp-user-avatar'));

        $html = '<div class="ppress-lms">' . Frontend::render('curriculum', [
                'course'            => $course,
                'user_id'           => get_current_user_id(),
                'current_lesson_id' => 0,
                'context'           => 'course',
            ]) . '</div>';

        return self::wrap($html, $attributes, 'ppress-lms-block-outline');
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
