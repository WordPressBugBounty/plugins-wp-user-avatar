<?php

namespace ProfilePress\Core\ContentProtection\Frontend;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Evaluates conditional tags for one post rather than for the current request.
 *
 * Some Content Protection conditions (front page, posts page, search, 404, archives) are conditional tags that read the
 * main query. When content of another post is printed on such a page, e.g. a post in a Query Loop or widget on the
 * front page, those tags describe the page, not that post, so a "Home or Front Page" rule would restrict every post
 * listed on the front page. While a post is checked, the global $wp_query can be replaced with one that reads as that
 * post's own page, so the tags answer for the post.
 */
class PostQueryContext
{
    /** @var \WP_Post|null the post request-based conditions are evaluated for, see for_post(). */
    private static $post = null;

    /** @var \WP_Query|null single_post_query() of self::$post. */
    private static $query = null;

    /**
     * A query that reads as the post's own page, so conditional tags answer for that post. Nothing is fetched and no
     * query hooks run.
     *
     * @param \WP_Post $post
     *
     * @return \WP_Query
     */
    public static function single_post_query(\WP_Post $post)
    {
        $query = new \WP_Query();

        $query->is_singular = true;

        if ('page' === $post->post_type) {
            $query->is_page = true;
        } elseif ('attachment' === $post->post_type) {
            $query->is_attachment = $query->is_single = true;
        } else {
            $query->is_single = true;
        }

        $query->post              = $post;
        $query->posts             = [$post];
        $query->post_count        = 1;
        $query->found_posts       = 1;
        $query->queried_object    = $post;
        $query->queried_object_id = (int)$post->ID;

        return $query;
    }

    /**
     * Runs the callback with the post as the global $post and single_post_query() as the global $wp_query, then
     * restores both, also when the callback throws.
     *
     * @param \WP_Post $post
     * @param callable $callback
     * @param \WP_Query|null $query the post's single_post_query(), if already built.
     *
     * @return mixed what the callback returns.
     */
    public static function as_post(\WP_Post $post, callable $callback, $query = null)
    {
        $original_post  = $GLOBALS['post'] ?? null;
        $original_query = $GLOBALS['wp_query'] ?? null;

        $GLOBALS['post']     = $post;
        $GLOBALS['wp_query'] = $query instanceof \WP_Query ? $query : self::single_post_query($post);

        try {
            return $callback();
        } finally {
            $GLOBALS['post']     = $original_post;
            $GLOBALS['wp_query'] = $original_query;
        }
    }

    /**
     * Whether the post is content of the current request: the main query's queried object (the page or post being
     * viewed, including a static front page or posts page) or one of the posts the main query found (the posts of the
     * latest posts home page, an archive, search results or a feed). Rules about the request, e.g. "Home or Front
     * Page", keep applying to those posts. Any other post is printed by a secondary loop, a widget or a block.
     *
     * Also true when there's no main query, so nothing changes outside a frontend request.
     *
     * @param \WP_Post $post
     *
     * @return bool
     */
    public static function is_request_post(\WP_Post $post)
    {
        $main_query = $GLOBALS['wp_the_query'] ?? null;

        if ( ! $main_query instanceof \WP_Query) return true;

        $queried_object = $main_query->get_queried_object();

        if ($queried_object instanceof \WP_Post && (int)$queried_object->ID === (int)$post->ID) return true;

        if ( ! empty($main_query->posts) && is_array($main_query->posts)) {

            foreach ($main_query->posts as $main_post) {

                $main_post_id = is_object($main_post) ? ($main_post->ID ?? 0) : $main_post;

                if ((int)$main_post_id === (int)$post->ID) return true;
            }
        }

        return false;
    }

    /**
     * Runs the callback, Content Protection rule checks, so that conditions about the request (see run_condition())
     * are evaluated for the post instead of the current request. Conditions about the post itself read the global
     * $post as usual.
     *
     * @param \WP_Post $post
     * @param callable $callback
     *
     * @return mixed what the callback returns.
     */
    public static function for_post(\WP_Post $post, callable $callback)
    {
        $previous_post  = self::$post;
        $previous_query = self::$query;

        self::$post  = $post;
        self::$query = null;

        try {
            return $callback();
        } finally {
            self::$post  = $previous_post;
            self::$query = $previous_query;
        }
    }

    /**
     * Runs a condition callback. Inside for_post(), a condition registered as being about the request runs with the
     * main query replaced by the post's own (as_post()), so "Home or Front Page" only matches the front page itself.
     *
     * @param array $condition registered condition, see ContentConditions::add_condition().
     * @param callable $callback
     * @param mixed $rule_saved_value the value the rule saved for the condition, e.g. selected term IDs.
     *
     * @return mixed what the callback returns.
     */
    public static function run_condition($condition, callable $callback, $rule_saved_value = null)
    {
        if ( ! self::$post instanceof \WP_Post || empty($condition['request'])) return $callback();

        /**
         * Whether a condition about the request (front page, posts page, search, 404, archives) is evaluated for the
         * post being checked when that post is printed outside the main query, e.g. in a Query Loop or widget on the
         * front page. Return false to evaluate it against the current request instead, the earlier behaviour: a
         * "Home or Front Page" rule then also restricts every post printed on the front page. Exemptions follow it too.
         *
         * Only asked for posts outside the main query, inside the content check (the_content, comments, LMS lessons,
         * WooCommerce products); redirects always use the request.
         *
         * @param bool $per_post default true.
         * @param int $post_id the post being checked.
         * @param string $condition_id e.g. is_front_page, is_home, is_search, is_404, tax_category_selected, product_index.
         * @param mixed $rule_saved_value the value the rule saved for the condition, e.g. selected term IDs.
         */
        if ( ! apply_filters('ppress_content_protection_per_post_conditions', true, (int)self::$post->ID, (string)ppress_var($condition, 'id', ''), $rule_saved_value)) {
            return $callback();
        }

        if ( ! self::$query instanceof \WP_Query) self::$query = self::single_post_query(self::$post);

        return self::as_post(self::$post, $callback, self::$query);
    }
}
