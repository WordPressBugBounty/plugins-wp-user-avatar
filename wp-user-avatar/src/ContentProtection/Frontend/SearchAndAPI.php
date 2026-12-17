<?php

namespace ProfilePress\Core\ContentProtection\Frontend;

use ProfilePress\Core\Classes\PROFILEPRESS_sql;
use ProfilePress\Core\ContentProtection\SettingsPage;

class SearchAndAPI
{
    public function __construct()
    {
        add_action('pre_get_posts', [$this, 'exclude_protected_posts']);
    }

    /**
     * Uses the route the REST server dispatches (matched case-insensitively) rather than the raw request URI,
     * which can be varied with letter case or URL encoding.
     *
     * @return bool
     */
    protected function is_rest_search_request()
    {
        $rest_route = $GLOBALS['wp']->query_vars['rest_route'] ?? '';

        if ( ! is_string($rest_route) || '' === $rest_route) return false;

        $rest_route = strtolower(untrailingslashit(rawurldecode($rest_route)));

        return $rest_route === '/wp/v2/search' || strpos($rest_route, '/wp/v2/search/') === 0;
    }

    public function exclude_protected_posts($query)
    {
        // Any search outside wp-admin: the main search, secondary loops, and REST collections (/wp/v2/search, but
        // also e.g. /wp/v2/posts?search=), which match the search against post content. Leaving restricted posts in
        // would let anyone test words of their content by whether they come back.
        $search = $query->get('s');

        $is_search = ! is_admin() && (is_scalar($search) && '' !== trim((string)$search));

        // block editor searches (page parent picker, Query Loop, link search) run as REST "edit" requests. REST
        // already limits that context to users who can edit the post type; leave their results alone.
        if ($is_search && defined('REST_REQUEST') && REST_REQUEST && 'edit' === ($_REQUEST['context'] ?? '') && current_user_can('edit_posts')) {
            $is_search = false;
        }

        if (
            apply_filters('ppress_is_search_and_api_exclude_posts', true) &&
            (
                $is_search ||
                (defined('REST_REQUEST') && REST_REQUEST && $this->is_rest_search_request())
            )
        ) {

            $metas = PROFILEPRESS_sql::get_meta_data_by_key(SettingsPage::META_DATA_KEY);

            if (is_array($metas)) {

                foreach ($metas as $meta) {

                    $meta = ppress_var($meta, 'meta_value', []);

                    if ( ! in_array(ppress_var($meta, 'is_active', true), ['true', true], true)) continue;

                    $access_condition = ppress_var($meta, 'access_condition', []);

                    $who_can_access = ppress_var($access_condition, 'who_can_access', 'everyone');

                    $access_roles = ppress_var($access_condition, 'access_roles', []);

                    $access_wp_users = ppress_var($access_condition, 'access_wp_users', []);

                    $access_membership_plans = ppress_var($access_condition, 'access_membership_plans', []);

                    if (Checker::is_blocked($who_can_access, $access_roles, $access_wp_users, $access_membership_plans, $meta, 'search')) {

                        $restricted_content = $this->get_restricted_post_ids_for_user($meta['content']);

                        if ( ! empty($restricted_content['cpt_is_all']) && is_array($restricted_content['cpt_is_all'])) {

                            $excluded_post_types = $restricted_content['cpt_is_all'];

                            // Get the current post types being queried.
                            $post_type = $query->get('post_type');

                            // Retrieve all registered public post types.
                            $all_post_types = get_post_types(['public' => true]);

                            // Remove the excluded post types from the list.
                            $allowed_post_types = array_diff($all_post_types, $excluded_post_types);

                            if (is_string($post_type) && in_array($post_type, $excluded_post_types, true)) {
                                // If the query explicitly requests an excluded post type, return no posts.
                                // we using 'post__in' => [0] or similar techniques to ensure the query returns no posts. Here's the corrected version:
                                $query->set('post__in', [0]);

                            } elseif ($post_type === 'any' || empty($post_type)) {
                                // If querying "any" post type or not specified, exclude the excluded post types.
                                $query->set('post_type', array_values($allowed_post_types));

                            } elseif (is_array($post_type)) {

                                // If querying multiple post types, exclude the excluded post types.
                                $new_post_type = array_diff($post_type, $excluded_post_types);
                                // if empty array, it means we don't want any post type, so let's use eg 'zznonezz' which does not exist
                                if (empty($new_post_type)) {
                                    $new_post_type = 'zznonezz';
                                }
                                $query->set('post_type', $new_post_type);
                            }
                        }

                        /* $excluded_posts structure is below
                            [
                                "post" => [
                                    10087,
                                    10012,
                                ],
                                "page" => [
                                    1008,
                                    1001,
                                ],
                            ]
                            */
                        $excluded_posts = [];


                        if ( ! empty($restricted_content['cpt_posts']) && is_array($restricted_content['cpt_posts'])) {
                            $excluded_posts = array_merge_recursive($excluded_posts, $restricted_content['cpt_posts']);
                        }

                        if ( ! empty($restricted_content['cpt_post_children']) && is_array($restricted_content['cpt_post_children'])) {
                            $excluded_posts = array_merge_recursive($excluded_posts, $restricted_content['cpt_post_children']);
                        }

                        if ( ! empty($restricted_content['cpt_post_parents']) && is_array($restricted_content['cpt_post_parents'])) {
                            $excluded_posts = array_merge_recursive($excluded_posts, $restricted_content['cpt_post_parents']);
                        }

                        if ( ! empty($restricted_content['template_cpt_posts']) && is_array($restricted_content['template_cpt_posts'])) {
                            $excluded_posts = array_merge_recursive($excluded_posts, $restricted_content['template_cpt_posts']);
                        }

                        // "<post type> with <taxonomy>" rules: their posts, looked up per post type in
                        // get_restricted_post_ids_for_user(). Not a tax_query on this query: the request's own
                        // tax_relation (e.g. REST tax_relation=OR) would decide how it combines.
                        if ( ! empty($restricted_content['cpt_tax_posts']) && is_array($restricted_content['cpt_tax_posts'])) {
                            $excluded_posts = array_merge_recursive($excluded_posts, $restricted_content['cpt_tax_posts']);
                        }

                        if ( ! empty($excluded_posts)) {

                            // Get the current post types being queried.
                            $post_type = $query->get('post_type');

                            // Build a list of post IDs to exclude based on the query's post types.
                            $post__not_in = $query->get('post__not_in') ?: [];

                            if ($post_type === 'any' || empty($post_type)) {
                                // Exclude IDs for all specified post types if no specific post type is queried.
                                $post__not_in = array_merge($post__not_in, ...array_values($excluded_posts));

                            } elseif (is_string($post_type) && isset($excluded_posts[$post_type])) {
                                // Exclude IDs for a single queried post type.
                                $post__not_in = array_merge($post__not_in, $excluded_posts[$post_type]);
                            } elseif (is_array($post_type)) {
                                // Exclude IDs for multiple queried post types.
                                foreach ($post_type as $type) {
                                    if (isset($excluded_posts[$type])) {
                                        $post__not_in = array_merge($post__not_in, $excluded_posts[$type]);
                                    }
                                }
                            }

                            // Set the updated list of excluded post IDs.
                            $query->set('post__not_in', array_unique($post__not_in));
                        }
                    }
                }
            }
        }
    }

    private function get_restricted_post_ids_for_user($rule_content)
    {
        $cache_key = hash('sha256', wp_json_encode($rule_content));

        $cache_bucket = [];

        if ( ! isset($cache_bucket[$cache_key])) {

            // do not recursively hook our callback again or things will go awry.
            remove_action('pre_get_posts', [$this, 'exclude_protected_posts']);

            $response = [
                'cpt_is_all'         => [], // array of CPT whose all posts are protected
                'cpt_posts'          => [],
                'cpt_post_children'  => [],
                'cpt_post_parents'   => [],
                'template_cpt_posts' => [],
                'cpt_tax_posts'      => [] // post type => IDs of its posts protected by "<post type> with <taxonomy>" rules
            ];

            if (is_array($rule_content) && ! empty($rule_content)) {

                foreach ($rule_content as $group => $conditions) {

                    foreach ($conditions as $condition) {

                        if (isset($condition['condition'])) {

                            // taxonomy archive conditions (tax_<taxonomy>_all/_selected) protect archive pages, not
                            // posts; their values are term IDs, which must not be read as post IDs below.
                            if ($this->is_taxonomy_archive_condition($condition['condition'])) continue;

                            $tax_condition = $this->parse_post_type_tax_condition($condition['condition']);

                            if ($tax_condition) {
                                if ( ! empty($condition['value'])) {
                                    [$cpt, $taxonomy]                = $tax_condition;
                                    $existing_val                    = $response['cpt_tax_posts'][$cpt] ?? [];
                                    $response['cpt_tax_posts'][$cpt] = array_merge($existing_val, $this->get_post_ids_by_terms($cpt, $taxonomy, (array)$condition['value']));
                                }

                                continue;
                            }

                            if (strstr($condition['condition'], '_all') !== false) {
                                $response['cpt_is_all'][] = str_replace('_all', '', $condition['condition']);
                            }

                            if (strstr($condition['condition'], '_selected') !== false && ! empty($condition['value'])) {
                                $cpt                         = str_replace('_selected', '', $condition['condition']);
                                $existing_val                = isset($response['cpt_posts'][$cpt]) && is_array($response['cpt_posts'][$cpt]) ? $response['cpt_posts'][$cpt] : [];
                                $response['cpt_posts'][$cpt] = array_merge($existing_val, array_map('absint', $condition['value']));
                            }

                            if (strstr($condition['condition'], '_children') !== false && ! empty($condition['value'])) {

                                $parent_posts = array_map('absint', $condition['value']);

                                $cpt = str_replace('_children', '', $condition['condition']);

                                foreach ($parent_posts as $parent_post_id) {
                                    $existing_val                        = isset($response['cpt_post_children'][$cpt]) && is_array($response['cpt_post_children'][$cpt]) ? $response['cpt_post_children'][$cpt] : [];
                                    $response['cpt_post_children'][$cpt] = array_merge($existing_val, $this->get_child_post_ids($parent_post_id, $cpt));
                                }
                            }

                            if (strstr($condition['condition'], '_ancestors') !== false && ! empty($condition['value'])) {

                                $child_posts = array_map('absint', $condition['value']);

                                $cpt = str_replace('_ancestors', '', $condition['condition']);

                                foreach ($child_posts as $child_post_id) {
                                    $existing_val                       = isset($response['cpt_post_parents'][$cpt]) && is_array($response['cpt_post_parents'][$cpt]) ? $response['cpt_post_parents'][$cpt] : [];
                                    $response['cpt_post_parents'][$cpt] = array_merge($existing_val, $this->get_parent_post_ids($child_post_id));
                                }
                            }

                            if (strstr($condition['condition'], '_template') !== false && ! empty($condition['value'])) {

                                $templates = $condition['value'];

                                $cpt = str_replace('_template', '', $condition['condition']);

                                foreach ($templates as $template) {
                                    $existing_val                         = isset($response['template_cpt_posts'][$cpt]) && is_array($response['template_cpt_posts'][$cpt]) ? $response['template_cpt_posts'][$cpt] : [];
                                    $response['template_cpt_posts'][$cpt] = array_merge($existing_val, $this->get_post_ids_by_template($template, $cpt));
                                }
                            }
                        }
                    }
                }
            }

            // queries made above are done: later search queries in this request must be filtered too.
            add_action('pre_get_posts', [$this, 'exclude_protected_posts']);

            $cache_bucket[$cache_key] = $response;
        }

        return $cache_bucket[$cache_key];
    }

    /**
     * Taxonomy archive conditions: tax_<taxonomy>_all and tax_<taxonomy>_selected (see ContentConditions).
     *
     * @param string $condition
     *
     * @return bool
     */
    private function is_taxonomy_archive_condition($condition)
    {
        return (bool)preg_match('/^tax_(.+)_(all|selected)$/', $condition, $matches) && taxonomy_exists($matches[1]);
    }

    /**
     * IDs of the posts of a post type that have any of the terms, in the way Checker matches them: the terms
     * themselves, not their children.
     *
     * @param string $post_type
     * @param string $taxonomy
     * @param array $term_ids
     *
     * @return int[]
     */
    private function get_post_ids_by_terms($post_type, $taxonomy, $term_ids)
    {
        $term_ids = array_values(array_filter(array_map('absint', $term_ids)));

        if (empty($term_ids)) return [];

        $query = new \WP_Query([
            'post_type'              => $post_type,
            'post_status'            => 'any',
            'posts_per_page'         => -1,
            'fields'                 => 'ids',
            'no_found_rows'          => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
            'suppress_filters'       => true,
            'tax_query'              => [
                [
                    'taxonomy'         => $taxonomy,
                    'field'            => 'term_id',
                    'terms'            => $term_ids,
                    'include_children' => false,
                ],
            ],
        ]);

        return array_map('absint', $query->posts);
    }

    /**
     * @param string $condition e.g. "post_w_category" (see ContentConditions::generate_post_type_tax_conditions()).
     *
     * @return array|false [post type, taxonomy], or false if it isn't a "<post type> with <taxonomy>" condition.
     */
    private function parse_post_type_tax_condition($condition)
    {
        if (false === strpos($condition, '_w_')) return false;

        foreach (get_post_types() as $post_type) {

            $prefix = $post_type . '_w_';

            if (0 === strpos($condition, $prefix)) {

                $taxonomy = substr($condition, strlen($prefix));

                if (taxonomy_exists($taxonomy)) return [$post_type, $taxonomy];
            }
        }

        return false;
    }

    /**
     * Get all child post IDs of a specific parent post ID in WordPress.
     *
     * @param int $parent_id The parent post ID.
     * @param string $post_type The parent post type
     *
     * @return array List of child post IDs.
     */
    private function get_child_post_ids($parent_id, $post_type): array
    {
        // Validate the parent ID.
        if ( ! is_numeric($parent_id) || $parent_id <= 0) return [];

        // Query for child posts.
        $child_posts = new \WP_Query([
            'post_parent'    => $parent_id,
            'post_type'      => $post_type,
            'posts_per_page' => 1000,
            'fields'         => 'ids',
            'post_status'    => 'any'
        ]);

        return $child_posts->posts;
    }

    /**
     * Get all parent post IDs of a specific post ID in WordPress.
     *
     * @param int $post_id The ID of the post.
     *
     * @return array List of parent post IDs (from closest to root).
     */
    private function get_parent_post_ids($post_id)
    {
        if ( ! is_numeric($post_id) || $post_id <= 0) return [];

        return get_post_ancestors($post_id);
    }

    /**
     * Get all post IDs using a specific template file.
     *
     * @param string $template_filename The filename of the template (e.g., 'template-custom.php').
     * @param string $post_type The post type to filter by (default is 'any').
     *
     * @return array List of post IDs using the specified template.
     */
    private function get_post_ids_by_template($template_filename, $post_type)
    {
        global $wpdb;

        // Sanitize the input.
        $template_filename = sanitize_text_field($template_filename);

        if (empty($template_filename)) return [];

        // Query for posts with the specified template.
        $query = $wpdb->prepare(
            "SELECT p.ID
         FROM $wpdb->posts p
         INNER JOIN $wpdb->postmeta pm ON p.ID = pm.post_id
         WHERE pm.meta_key = '_wp_page_template'
           AND pm.meta_value = %s
           AND p.post_type = %s
           AND p.post_status = 'publish'",
            $template_filename,
            $post_type
        );

        // Fetch results.
        $post_ids = $wpdb->get_col($query);

        return is_array($post_ids) && ! empty($post_ids) ? $post_ids : [];
    }


    public static function get_instance()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new self();
        }

        return $instance;
    }
}