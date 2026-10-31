<?php

namespace ProfilePress\Core\LMS\Catalog;

use ProfilePress\Core\Base;
use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\Frontend;
use ProfilePress\Core\LMS\PostTypes;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Course catalog with search, category and level filters, sorting and pagination. Used by the [profilepress-courses]
 * shortcode and the Course Catalog block.
 *
 * Filters are plain GET parameters (course_search, course_category, course_level, course_sort, course_page), so
 * filtered catalog pages can be bookmarked and shared, and work without JavaScript.
 */
class Catalog
{
    /** @var array */
    private static $archive_vars = ['title' => '', 'description' => '', 'catalog' => ''];

    public function __construct()
    {
        add_filter('template_include', [$this, 'archive_template'], 99);
    }

    /**
     * The course archive (/courses/) and course category pages show the catalog instead of the theme's post list.
     */
    public function archive_template($template)
    {
        $is_archive  = is_post_type_archive(PostTypes::COURSE);
        $is_category = is_tax(PostTypes::COURSE_CATEGORY);

        if ( ! ($is_archive || $is_category) || ! apply_filters('ppress_lms_archive_shows_catalog', true)) return $template;

        $term = $is_category ? get_queried_object() : null;

        $atts = apply_filters('ppress_lms_archive_catalog_atts', [
            'limit'    => 12,
            'columns'  => 3,
            'filters'  => 'yes',
            'category' => $term ? $term->slug : '',
            'orderby'  => 'date',
            'order'    => 'DESC',
        ], $term);

        Frontend::register_assets();
        wp_enqueue_style('ppress-lms');

        self::$archive_vars = [
            'title'       => $term ? $term->name : post_type_archive_title('', false),
            'description' => $term ? term_description($term) : '',
            'catalog'     => self::render($atts),
        ];

        return dirname(__DIR__) . '/templates/archive-loader.php';
    }

    /**
     * @return array variables for the archive template, set by archive_template().
     */
    public static function get_archive_vars()
    {
        return self::$archive_vars;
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

    public static function sort_options()
    {
        return apply_filters('ppress_lms_catalog_sort_options', [
            'newest'  => __('Newest', 'wp-user-avatar'),
            'popular' => __('Most popular', 'wp-user-avatar'),
            'title'   => __('Title (A–Z)', 'wp-user-avatar'),
            'oldest'  => __('Oldest', 'wp-user-avatar'),
        ]);
    }

    /**
     * @return array ['search' => string, 'category' => string, 'level' => string, 'sort' => string, 'page' => int]
     */
    public static function get_request_filters()
    {
        $sort = sanitize_key(ppressGET_var('course_sort', ''));

        return [
            'search'   => sanitize_text_field(wp_unslash(ppressGET_var('course_search', ''))),
            'category' => sanitize_title(wp_unslash(ppressGET_var('course_category', ''))),
            'level'    => sanitize_key(ppressGET_var('course_level', '')),
            'sort'     => array_key_exists($sort, self::sort_options()) ? $sort : '',
            'page'     => max(1, absint(ppressGET_var('course_page', 1))),
        ];
    }

    /**
     * @param array $atts shortcode attributes: category, ids, orderby, order, limit (per page).
     * @param array $filters from get_request_filters().
     *
     * @return \WP_Query
     */
    public static function query($atts, $filters)
    {
        $per_page = intval($atts['limit'] ?? -1);

        $args = [
            'post_type'      => PostTypes::COURSE,
            'post_status'    => 'publish',
            'posts_per_page' => $per_page > 0 ? $per_page : -1,
            'paged'          => $per_page > 0 ? $filters['page'] : 1,
            'orderby'        => sanitize_key($atts['orderby'] ?? 'date'),
            'order'          => strtoupper($atts['order'] ?? 'DESC') == 'ASC' ? 'ASC' : 'DESC',
            'tax_query'      => [],
            'meta_query'     => [],
        ];

        if ( ! empty($atts['ids'])) {
            $args['post__in'] = array_map('absint', explode(',', $atts['ids']));
            $args['orderby']  = 'post__in';
        }

        // the shortcode's category restricts the catalog; the visitor's filter narrows it further.
        if ( ! empty($atts['category'])) {
            $args['tax_query'][] = [
                'taxonomy' => PostTypes::COURSE_CATEGORY,
                'field'    => 'slug',
                'terms'    => array_map('sanitize_title', explode(',', $atts['category'])),
            ];
        }

        if ($filters['category'] !== '') {
            $args['tax_query'][] = ['taxonomy' => PostTypes::COURSE_CATEGORY, 'field' => 'slug', 'terms' => [$filters['category']]];
        }

        if ($filters['level'] !== '' && array_key_exists($filters['level'], Course::levels())) {
            $args['meta_query'][] = ['key' => Course::META_LEVEL, 'value' => $filters['level']];
        }

        if ($filters['search'] !== '') {
            $args['s'] = $filters['search'];
        }

        switch ($filters['sort']) {
            case 'newest':
                $args['orderby'] = 'date';
                $args['order']   = 'DESC';
                break;
            case 'oldest':
                $args['orderby'] = 'date';
                $args['order']   = 'ASC';
                break;
            case 'title':
                $args['orderby'] = 'title';
                $args['order']   = 'ASC';
                break;
            case 'popular':
                $args['ppress_lms_popular'] = true;
                break;
        }

        $args = apply_filters('ppress_lms_catalog_query_args', $args, $atts, $filters);

        if ( ! empty($args['ppress_lms_popular'])) {
            add_filter('posts_clauses', [__CLASS__, 'order_by_popularity'], 10, 2);
        }

        $query = new \WP_Query($args);

        remove_filter('posts_clauses', [__CLASS__, 'order_by_popularity']);

        return $query;
    }

    /**
     * Orders courses by number of enrolled students.
     */
    public static function order_by_popularity($clauses, $query)
    {
        global $wpdb;

        if ( ! $query->get('ppress_lms_popular')) return $clauses;

        $table = Base::lms_enrollments_db_table();

        $clauses['join']    .= " LEFT JOIN (SELECT course_id, COUNT(*) AS ppress_students FROM $table GROUP BY course_id) ppress_pop ON ppress_pop.course_id = {$wpdb->posts}.ID";
        $clauses['orderby'] = "COALESCE(ppress_pop.ppress_students, 0) DESC, {$wpdb->posts}.post_date DESC";

        return $clauses;
    }

    /**
     * Levels used by at least one published course, so the filter never offers empty results.
     *
     * @return array key => label
     */
    public static function levels_in_use()
    {
        global $wpdb;

        $used = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT pm.meta_value FROM $wpdb->postmeta pm INNER JOIN $wpdb->posts p ON p.ID = pm.post_id
             WHERE pm.meta_key = %s AND p.post_type = %s AND p.post_status = 'publish' AND pm.meta_value != ''",
            Course::META_LEVEL,
            PostTypes::COURSE
        ));

        return array_intersect_key(Course::levels(), array_flip($used));
    }

    /**
     * The catalog: filter bar, course grid and pagination.
     */
    public static function render($atts)
    {
        $filters     = self::get_request_filters();
        $query       = self::query($atts, $filters);
        $is_filtered = $filters['search'] !== '' || $filters['category'] !== '' || $filters['level'] !== '';

        $courses = array_map(function ($post) {
            return new Course($post);
        }, $query->posts);

        $html = '';

        if ( ! empty($atts['filters']) && $atts['filters'] !== 'no') {
            $html .= self::render_filters($filters, $atts, (int)$query->found_posts);
        }

        if (empty($courses) && $is_filtered) {
            $html .= sprintf(
                '<div class="ppress-lms ppress-lms-catalog-empty alignwide"><p>%s</p><p><a class="ppress-lms-btn ppress-lms-btn-ghost" href="%s">%s</a></p></div>',
                esc_html__('No courses match your search.', 'wp-user-avatar'),
                esc_url(self::base_url()),
                esc_html__('Clear filters', 'wp-user-avatar')
            );
        } else {
            $html .= Frontend::render('courses', [
                'courses' => $courses,
                'columns' => max(1, min(4, absint($atts['columns'] ?? 3))),
                'user_id' => get_current_user_id(),
            ]);
        }

        if ($query->max_num_pages > 1) {
            $html .= self::render_pagination($query, $filters);
        }

        return $html;
    }

    private static function base_url()
    {
        return remove_query_arg(['course_search', 'course_category', 'course_level', 'course_sort', 'course_page']);
    }

    private static function render_filters($filters, $atts, $total)
    {
        $categories = empty($atts['category']) ? get_terms(['taxonomy' => PostTypes::COURSE_CATEGORY, 'hide_empty' => true]) : [];
        $levels     = self::levels_in_use();
        $sort       = $filters['sort'] ?: 'newest';

        ob_start();
        ?>
        <form class="ppress-lms ppress-lms-catalog-filters alignwide" method="get" action="<?php echo esc_url(strtok(self::base_url(), '?')); ?>" role="search">
            <?php
            // keep the page's own query arguments (e.g. ?page_id=12 on sites without pretty permalinks).
            foreach ((array)wp_parse_args((string)wp_parse_url(self::base_url(), PHP_URL_QUERY)) as $key => $value) {
                if (is_scalar($value)) printf('<input type="hidden" name="%s" value="%s">', esc_attr($key), esc_attr($value));
            }
            ?>
            <div class="ppress-lms-catalog-search">
                <?php echo Frontend::icon('search', 18); ?>
                <label class="screen-reader-text" for="ppress-lms-course-search"><?php esc_html_e('Search courses', 'wp-user-avatar'); ?></label>
                <input type="search" id="ppress-lms-course-search" name="course_search" value="<?php echo esc_attr($filters['search']); ?>" placeholder="<?php esc_attr_e('Search courses', 'wp-user-avatar'); ?>">
            </div>

            <?php if ( ! empty($categories) && ! is_wp_error($categories)) : ?>
                <label class="screen-reader-text" for="ppress-lms-course-category"><?php esc_html_e('Category', 'wp-user-avatar'); ?></label>
                <select id="ppress-lms-course-category" name="course_category" onchange="this.form.submit()">
                    <option value=""><?php esc_html_e('All categories', 'wp-user-avatar'); ?></option>
                    <?php foreach ($categories as $category) : ?>
                        <option value="<?php echo esc_attr($category->slug); ?>" <?php selected($filters['category'], $category->slug); ?>><?php echo esc_html($category->name); ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>

            <?php if (count($levels) > 1 || $filters['level'] !== '') : ?>
                <label class="screen-reader-text" for="ppress-lms-course-level"><?php esc_html_e('Level', 'wp-user-avatar'); ?></label>
                <select id="ppress-lms-course-level" name="course_level" onchange="this.form.submit()">
                    <option value=""><?php esc_html_e('All levels', 'wp-user-avatar'); ?></option>
                    <?php foreach ($levels as $key => $label) : ?>
                        <option value="<?php echo esc_attr($key); ?>" <?php selected($filters['level'], $key); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>

            <label class="screen-reader-text" for="ppress-lms-course-sort"><?php esc_html_e('Sort by', 'wp-user-avatar'); ?></label>
            <select id="ppress-lms-course-sort" name="course_sort" onchange="this.form.submit()">
                <?php foreach (self::sort_options() as $key => $label) : ?>
                    <option value="<?php echo esc_attr($key); ?>" <?php selected($sort, $key); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select>

            <button type="submit" class="ppress-lms-btn ppress-lms-btn-primary"><?php esc_html_e('Search', 'wp-user-avatar'); ?></button>

            <p class="ppress-lms-catalog-count ppress-lms-muted" aria-live="polite">
                <?php printf(esc_html(_n('%d course', '%d courses', $total, 'wp-user-avatar')), $total); ?>
            </p>
        </form>
        <?php
        return ob_get_clean();
    }

    private static function render_pagination(\WP_Query $query, $filters)
    {
        $links = paginate_links([
            // a placeholder number, because add_query_arg() would encode "%#%".
            'base'      => str_replace('999999999', '%#%', esc_url(add_query_arg('course_page', '999999999'))),
            'format'    => '',
            'current'   => $filters['page'],
            'total'     => $query->max_num_pages,
            'type'      => 'list',
            'prev_text' => esc_html__('Previous', 'wp-user-avatar'),
            'next_text' => esc_html__('Next', 'wp-user-avatar'),
        ]);

        return $links ? '<nav class="ppress-lms ppress-lms-pagination alignwide" aria-label="' . esc_attr__('Courses pages', 'wp-user-avatar') . '">' . $links . '</nav>' : '';
    }
}
