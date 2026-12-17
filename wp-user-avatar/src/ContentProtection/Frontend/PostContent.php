<?php

namespace ProfilePress\Core\ContentProtection\Frontend;


use ProfilePress\Core\ContentProtection\SettingsPage;
use ProfilePress\Core\Classes\PROFILEPRESS_sql;

class PostContent
{
    public $restrictedAccessConditions = [];

    /** @var array per-request cache of is_post_content_restricted() results, keyed by post ID (0 without a global post). */
    private static $restriction_cache = [];

    /** @var array per-request cache of product restriction lookups, keyed by "user ID:product ID". */
    protected $product_restriction_cache = [];

    public function __construct()
    {
        add_filter('the_content', [$this, 'the_content'], PHP_INT_MAX - 1);

        // Block themes don't run the classic single product template hooks used in woocommerce_compatibility().
        add_filter('render_block', [$this, 'woocommerce_render_block'], 10, 3);
        add_filter('woocommerce_is_purchasable', [$this, 'woocommerce_is_purchasable'], 99, 2);
        add_filter('woocommerce_variation_is_purchasable', [$this, 'woocommerce_is_purchasable'], 99, 2);

        add_action('wp', function () {

            $is_restricted = $this->is_post_content_restricted();

            if ($is_restricted && $this->can_use_restricted_template()) {

                $this->restrictedAccessConditions = $is_restricted;

                if (ppress_var($is_restricted, 'noaccess_action_message_style') == 'custom_template') {
                    add_filter('template_include', [$this, 'restricted_page_template'], PHP_INT_MAX - 1);
                }
            }

        }, -1);

        // Avada theme incompatibility fix
        add_action('awb_remove_third_party_the_content_changes', function () {
            remove_filter('the_content', [$this, 'the_content'], PHP_INT_MAX - 1);
        });

        add_action('awb_readd_third_party_the_content_changes', function () {
            add_filter('the_content', [$this, 'the_content'], PHP_INT_MAX - 1);
        });

        $this->uncode_theme_compatibility();

        add_action('wp', function () {
            $this->woocommerce_compatibility();
        }, 9999);

        // REST requests (e.g. the public Store API, /wc/store/v1/products) never reach the "wp" hook that
        // woocommerce_compatibility() uses, and read descriptions straight from the product, not via the_content.
        add_filter('woocommerce_product_get_description', [$this, 'woocommerce_rest_product_description'], 99, 2);
        add_filter('woocommerce_product_get_short_description', [$this, 'woocommerce_rest_product_description'], 99, 2);
        add_filter('woocommerce_product_variation_get_description', [$this, 'woocommerce_rest_product_description'], 99, 2);
        add_filter('get_the_excerpt', [$this, 'woocommerce_rest_product_excerpt'], 99, 2);

        add_filter('get_the_excerpt', [$this, 'restricted_excerpt'], 99, 2);

        add_filter('rest_attachment_query', [$this, 'mark_rest_media_query']);
        add_filter('the_posts', [$this, 'restricted_attachments'], 10, 2);
        add_filter('rest_request_before_callbacks', [$this, 'restricted_attachment_item'], 10, 3);

        // Added to the cart before the "wp" hook fires (?add-to-cart= is handled on wp_loaded), so hooked here.
        add_filter('woocommerce_add_to_cart_validation', [$this, 'woocommerce_add_to_cart_validation'], 99, 4);
        add_action('woocommerce_check_cart_items', [$this, 'woocommerce_check_cart_items']);
    }

    public function uncode_theme_compatibility()
    {
        add_filter('uncode_apply_the_content', function () {
            return ! is_singular('post');
        });

        if (apply_filters('uncode_mp_single_content_raw', '__return_true')) {

            add_filter('uncode_get_single_content_raw', function ($content) {
                return $this->the_content($content);
            }, 999999, 1);
        }
    }

    /**
     * @param int $product_id
     *
     * @return string
     */
    protected function woocommerce_cart_error_message($product_id)
    {
        $msg = sprintf(
        /* translators: %s: product name */
            esc_html__('Sorry, you are not allowed to purchase "%s".', 'wp-user-avatar'),
            esc_html(get_the_title($product_id))
        );

        return apply_filters('ppress_content_protection_woocommerce_cart_error_message', $msg, $product_id);
    }

    /**
     * Stops products the current user can't access from being added to the cart. Covers ?add-to-cart= links, the
     * add-to-cart form, AJAX add to cart, the Store API used by cart and checkout blocks, and "order again".
     *
     * @param bool $passed
     * @param int $product_id
     * @param int $quantity
     * @param int $variation_id
     *
     * @return bool
     */
    public function woocommerce_add_to_cart_validation($passed, $product_id, $quantity = 1, $variation_id = 0)
    {
        if ( ! $passed || apply_filters('ppress_content_protection_disable_woocommerce_compatibility', false)) return $passed;

        // AJAX add to cart passes a variation ID as $product_id. is_product_restricted() checks a variation's parent.
        foreach (array_filter([$product_id, $variation_id]) as $id) {

            if (false !== $this->is_product_restricted($id)) {
                wc_add_notice($this->woocommerce_cart_error_message($product_id), 'error');

                return false;
            }
        }

        return $passed;
    }

    /**
     * Blocks checkout while the cart holds products the current user can no longer access, e.g. after their membership
     * expired. Runs on the cart and checkout pages, when the classic checkout is submitted and in the Store API.
     */
    public function woocommerce_check_cart_items()
    {
        if (apply_filters('ppress_content_protection_disable_woocommerce_compatibility', false) || ! isset(WC()->cart)) return;

        $product_ids = array_unique(array_map('absint', wp_list_pluck(WC()->cart->get_cart(), 'product_id')));

        foreach ($product_ids as $product_id) {

            if (false !== $this->is_product_restricted($product_id)) {
                wc_add_notice(
                    $this->woocommerce_cart_error_message($product_id) . ' ' . esc_html__('Please remove it from your cart to continue.', 'wp-user-avatar'),
                    'error'
                );
            }
        }
    }

    public function woocommerce_compatibility()
    {
        if (class_exists('\WooCommerce') && ! apply_filters('ppress_content_protection_disable_woocommerce_compatibility', false)) {

            $is_restricted = $this->is_post_content_restricted();

            if (false !== $is_restricted) {

                add_filter('woocommerce_product_tabs', function ($tabs) {
                    return array_filter($tabs, function ($v, $k) {
                        return $k == 'description';
                    }, ARRAY_FILTER_USE_BOTH);
                });

                add_filter('woocommerce_product_description_heading', '__return_empty_string');

                add_filter('woocommerce_short_description', [$this, 'woocommerce_purchase_error_message']);

                remove_action('woocommerce_single_product_summary', 'woocommerce_template_single_add_to_cart', 30);
            }

            add_filter('woocommerce_loop_add_to_cart_link', function ($add_to_cart_html, $product) {

                // is_post_content_restricted can be used because global $post; will always be WP_Post of each loop product item
                if ($this->is_post_content_restricted(true)) {
                    return '';
                }

                return $add_to_cart_html;

            }, 99, 2);
        }
    }

    /**
     * Whether the current user is restricted from a WooCommerce product by a content protection rule.
     *
     * Uses the same rule check as the product page (is_post_content_restricted()), with the product as the global $post
     * because rule conditions read the post being checked from there. Variations are checked against their parent product.
     *
     * @param int $product_id product or variation ID.
     *
     * @return array|false access condition of the rule restricting the product, false if not restricted.
     */
    public function is_product_restricted($product_id)
    {
        $product_id = absint($product_id);

        if ($product_id > 0 && 'product_variation' == get_post_type($product_id)) {
            $product_id = wp_get_post_parent_id($product_id);
        }

        if ($product_id < 1 || 'product' != get_post_type($product_id)) return false;

        return $this->is_post_id_restricted($product_id);
    }

    /**
     * Whether the current user is restricted from a post by a content protection rule, checked with the post as the
     * global $post (rule conditions read the post being checked from there), e.g. for a post other than the one
     * being viewed.
     *
     * @param int $post_id
     *
     * @return array|false access condition of the rule restricting the post, false if not restricted.
     */
    public function is_post_id_restricted($post_id)
    {
        $the_post = $post_id > 0 ? get_post($post_id) : null;

        if ( ! $the_post instanceof \WP_Post) return false;

        $cache_key = get_current_user_id() . ':' . $the_post->ID;

        if ( ! isset($this->product_restriction_cache[$cache_key])) {

            global $post;

            $original_post = $post;

            $post = $the_post;

            try {
                $this->product_restriction_cache[$cache_key] = $this->is_post_content_restricted(true);
            } finally {
                $post = $original_post;
            }
        }

        return $this->product_restriction_cache[$cache_key];
    }

    /**
     * Hand-written excerpts are returned by get_the_excerpt() as written, never through the_content, so they showed
     * restricted posts' summaries in archives, search results, feeds, oEmbed and the REST API. Generated excerpts are
     * built from the_content and already carry the restriction. Rules set to show the excerpt keep it.
     *
     * @param string $excerpt
     * @param \WP_Post|null $post
     *
     * @return string
     */
    public function restricted_excerpt($excerpt, $post = null)
    {
        if ('' === trim((string)$excerpt) || ! $post instanceof \WP_Post || ! has_excerpt($post)) return $excerpt;

        // products have their own message, see woocommerce_rest_product_excerpt().
        if ('product' == $post->post_type || (is_admin() && ! wp_doing_ajax())) return $excerpt;

        $access_condition = $this->is_post_id_restricted($post->ID);

        if (false === $access_condition) return $excerpt;

        $message_type = ppress_var($access_condition, 'noaccess_action_message_type', 'global');

        if (0 === strpos((string)$message_type, 'post_excerpt')) return $excerpt;

        return $this->get_restricted_message(
            $excerpt,
            $message_type,
            ppress_var($access_condition, 'noaccess_action_message_custom', 'global'),
            ppress_var($access_condition, 'noaccess_action_message_style', 'none'),
            self::restricting_plan_ids($access_condition)
        );
    }

    /**
     * Anyone can list a published post's attachments through /wp/v2/media?parent=<id>, so files of a restricted post
     * (members-only PDFs, images) were listed with their URLs. Marks REST media queries so their results can be
     * filtered in restricted_attachments().
     *
     * @param array $args
     *
     * @return array
     */
    public function mark_rest_media_query($args)
    {
        $args['ppress_rest_media'] = true;

        return $args;
    }

    /**
     * @param \WP_Post[] $posts
     * @param \WP_Query $query
     *
     * @return \WP_Post[] the posts without attachments of posts the current user is restricted from.
     */
    public function restricted_attachments($posts, $query)
    {
        if ( ! is_array($posts) || ! $query instanceof \WP_Query || ! $query->get('ppress_rest_media')) return $posts;

        return array_values(array_filter($posts, function ($attachment) {
            return ! $this->is_attachment_hidden($attachment);
        }));
    }

    /**
     * Refuses a single REST media item (/wp/v2/media/<id>) whose parent post the current user is restricted from.
     *
     * @param mixed $response
     * @param array $handler
     * @param \WP_REST_Request $request
     *
     * @return mixed
     */
    public function restricted_attachment_item($response, $handler, $request)
    {
        if (null !== $response || ! $request instanceof \WP_REST_Request) return $response;

        if ( ! preg_match('#^/wp/v2/media/(\d+)/?$#i', (string)$request->get_route(), $matches)) return $response;

        if ($this->is_attachment_hidden(get_post((int)$matches[1]))) {
            return new \WP_Error('rest_post_invalid_id', __('Invalid post ID.'), ['status' => 404]);
        }

        return $response;
    }

    /**
     * @param \WP_Post|null $attachment
     *
     * @return bool whether the attachment belongs to a post the current user is restricted from and can't edit.
     */
    protected function is_attachment_hidden($attachment)
    {
        if ( ! $attachment instanceof \WP_Post || 'attachment' != $attachment->post_type || empty($attachment->post_parent)) return false;

        // the editor's media library reads these too.
        if (current_user_can('edit_post', $attachment->post_parent)) return false;

        return false !== $this->is_post_id_restricted($attachment->post_parent);
    }

    /**
     * Checks whether current page can use custom template.
     *
     * @return bool
     */
    public function can_use_restricted_template()
    {
        return apply_filters('ppress_content_protection_can_use_restricted_template', is_singular());
    }

    public function restricted_page_template($template)
    {
        $path = dirname(__FILE__) . '/restricted-template.php';
        if (file_exists($path)) {
            load_template($path, true, $this->restrictedAccessConditions);

            return;
        }

        return $template;
    }

    public function protection_disabled()
    {
        $checks = [
            is_preview() && current_user_can('edit_post', get_the_ID()),
            did_action('elementor/loaded') &&
            class_exists('\Elementor\Plugin') &&
            isset(\Elementor\Plugin::$instance) &&
            isset(\Elementor\Plugin::$instance->preview) &&
            method_exists(\Elementor\Plugin::$instance->preview, 'is_preview_mode') &&
            \Elementor\Plugin::$instance->preview->is_preview_mode(),
        ];

        return apply_filters('ppress_content_protection_is_protection_disabled', in_array(true, $checks, true));
    }

    /**
     * @param bool $skip_cache
     *
     * @return bool
     */
    public function is_post_content_restricted($skip_cache = false)
    {
        $check = function () {

            $is_restricted = false;

            if ( ! $this->protection_disabled()) {

                $metas = PROFILEPRESS_sql::get_meta_data_by_key(SettingsPage::META_DATA_KEY);

                if (is_array($metas)) {

                    foreach ($metas as $meta) {

                        $meta_value = ppress_var($meta, 'meta_value', []);

                        if ( ! in_array(ppress_var($meta_value, 'is_active', true), ['true', true], true)) continue;

                        $access_condition = ppress_var($meta_value, 'access_condition', []);

                        /* commented this out because we want content to be restricted when accessed via rss and rest api
                           this is even redundant because redirect happens before the_content hook is fired.
                           $noaccess_action = ppress_var($access_condition, 'noaccess_action');

                           if ('message' != $noaccess_action) continue;
                        */

                        $who_can_access = ppress_var($access_condition, 'who_can_access', 'everyone');

                        $access_roles = ppress_var($access_condition, 'access_roles', []);

                        $access_wp_users = ppress_var($access_condition, 'access_wp_users', []);

                        $access_membership_plans = ppress_var($access_condition, 'access_membership_plans', []);

                        $is_new = ppress_var($meta_value, 'is_new') == 'true';

                        if (Checker::content_match($meta_value['content'], false, $is_new)) {

                            if (ppress_var($meta_value, 'exempt', []) && Checker::content_match($meta_value['exempt'])) continue;

                            if (Checker::is_blocked($who_can_access, $access_roles, $access_wp_users, $access_membership_plans, $meta_value, 'content')) {
                                $is_restricted = $access_condition;
                            }
                            break;
                        }
                    }
                }
            }

            return $is_restricted;
        };

        $callback = function () use ($check) {

            global $post;

            // A post printed outside the main query, e.g. in a Query Loop or widget on the front page, is checked as if
            // it were viewed on its own: rules about the request (front page, posts page, archives, search) apply to
            // the page being viewed and the posts it lists, not to every post printed on it. The page's own content
            // and the posts of the main query are checked against the request as before.
            if ($post instanceof \WP_Post && ! PostQueryContext::is_request_post($post)) {
                return PostQueryContext::for_post($post, $check);
            }

            return $check();
        };

        if ($skip_cache === true) return $callback();

        // Use post-specific cache if available, key 0 when there's no global post.
        global $post;

        $cache_key = ! empty($post->ID) ? (int)$post->ID : 0;

        if ( ! array_key_exists($cache_key, self::$restriction_cache)) {
            self::$restriction_cache[$cache_key] = $callback();
        }

        return self::$restriction_cache[$cache_key];
    }

    public function the_content($content)
    {
        $access_condition = $this->is_post_content_restricted();

        if (false !== $access_condition) {

            $noaccess_message_type = ppress_var($access_condition, 'noaccess_action_message_type', 'global');

            $custom_message = ppress_var($access_condition, 'noaccess_action_message_custom', 'global');

            $noaccess_action_message_style = ppress_var($access_condition, 'noaccess_action_message_style', 'none');

            $content = $this->get_restricted_message($content, $noaccess_message_type, $custom_message, $noaccess_action_message_style, self::restricting_plan_ids($access_condition));
        }

        return $content;
    }

    public function get_restricted_message($post_content, $noaccess_message_type = 'global', $custom_message = '', $message_style = 'none', $plan_ids = [])
    {
        $message = '';

        $global_message = self::global_message($plan_ids);

        switch ($noaccess_message_type) {
            case 'custom':
                $message = $this->style_paywall_message(wpautop($custom_message), $message_style);
                break;
            case 'post_excerpt':
                $message = $this->get_post_excerpt($post_content);
                break;
            case 'post_excerpt_global':
                $message = $this->get_post_excerpt($post_content) . $this->style_paywall_message($this->parse_message($global_message), $message_style);
                break;
            case 'post_excerpt_custom':
                $message = $this->get_post_excerpt($post_content) . $this->style_paywall_message($this->parse_message($custom_message), $message_style);
                break;
        }

        if (empty($message)) {
            $message = $this->style_paywall_message($this->parse_message($global_message), $message_style);
        }

        return $message;
    }

    /**
     * @param array $access_condition
     *
     * @return array membership plan IDs that grant access, if the rule restricts by plan.
     */
    public static function restricting_plan_ids($access_condition)
    {
        if ('login' != ppress_var($access_condition, 'who_can_access')) return [];

        return array_filter(array_map('absint', (array)ppress_var($access_condition, 'access_membership_plans', [])));
    }

    /**
     * Global restricted access message. When content is restricted by membership plan and the message
     * is still the stock default, it is replaced with one that names the plans and links to their checkout.
     *
     * @param array $plan_ids
     *
     * @return string
     */
    public static function global_message($plan_ids = [])
    {
        $default = esc_html__('You are unauthorized to view this page.', 'wp-user-avatar');

        $message = ppress_settings_by_key('global_restricted_access_message', $default, true);

        if (empty($plan_ids) || trim(wp_strip_all_tags($message)) !== $default) return $message;

        $plans = array_filter(array_map('ppress_get_plan', $plan_ids), function ($plan) {
            return $plan->is_active() && $plan->get_checkout_url();
        });

        if (empty($plans)) return $message;

        $names = $links = [];

        foreach ($plans as $plan) {
            $names[] = esc_html($plan->get_name());
            $links[] = sprintf(
                '<a class="ppress-paywall-join" href="%s">%s</a>',
                esc_url($plan->get_checkout_url()),
                sprintf(esc_html__('Join %s', 'wp-user-avatar'), esc_html($plan->get_name()))
            );
        }

        $message = '<p>' . sprintf(esc_html__('This content is available to %s members.', 'wp-user-avatar'), wp_sprintf_l('%l', $names)) . '</p>';
        $message .= '<p>' . implode(' &middot; ', $links) . '</p>';

        if ( ! is_user_logged_in()) {
            $message .= '<p>' . sprintf(
                    esc_html__('Already a member? %sLog in%s', 'wp-user-avatar'),
                    '<a class="ppress-paywall-login" href="' . esc_url(ppress_login_url(ppress_get_current_url_raw())) . '">', '</a>'
                ) . '</p>';
        }

        return apply_filters('ppress_content_protection_plan_message', $message, $plans);
    }

    public function parse_message($message)
    {
        return apply_filters('ppress_content_protection_parsed_message', do_shortcode(wpautop($message)), $message);
    }

    public function style_paywall_message($message, $style = 'none')
    {
        if ('default' == $style) {
            $message = sprintf('<div class="ppress-paywall-message-wrap"><div class="ppress-paywall-message">%s</div></div>', $message);
        }

        return $message;
    }

    public function get_post_excerpt($post_content)
    {
        global $post;

        if ( ! is_object($post)) return '';

        $length = apply_filters('ppress_content_protection_excerpt_length', 100);

        $more = false;

        if ( ! apply_filters('ppress_content_protection_ignore_post_excerpt', false) && has_excerpt($post->ID)) {
            $the_excerpt = $post->post_excerpt;
        } elseif (strstr($post->post_content, '<!--more-->')) {
            $more        = true;
            $length      = strpos($post->post_content, '<!--more-->');
            $the_excerpt = $post->post_content;
        } else {
            $the_excerpt = $post->post_content;
        }

        $the_excerpt = self::trim_content($the_excerpt, $length, $more);

        // if after trimming and stuff above, an empty content/string is return, re-trim again,
        //this time with actual post content from _the_content filter
        if (apply_filters('ppress_content_protection_use_filter_post_content', false, $post) || empty($the_excerpt)) {
            $the_excerpt = self::trim_content($post_content, $length, $more);
        }

        return apply_filters('ppress_content_protection_excerpt', $the_excerpt, $post, $length);
    }

    public static function trim_content($the_excerpt = '', $length = 100, $more = false)
    {
        if ( ! empty($the_excerpt)) {

            $tags = apply_filters('ppress_content_protection_excerpt_tags', '<style><a><img><em><i><code><ins><del><strong><blockquote><ul><ol><li><h1><h2><h3><h4><h5><h6><b><div><span>');

            if ($more) {
                $the_excerpt = strip_shortcodes(strip_tags(stripslashes(substr($the_excerpt, 0, $length)), $tags));
            } else {
                $the_excerpt = strip_shortcodes(strip_tags(stripslashes($the_excerpt), $tags));

                // Enhanced regex pattern to support both English word boundaries and CJK (Chinese, Japanese, and Korean) character boundaries
                $the_excerpt   = preg_split('/\b|(?<=[\x{4e00}-\x{9fff}])(?=[\x{4e00}-\x{9fff}])/u', $the_excerpt, $length * 2 + 1);
                $excerpt_waste = array_pop($the_excerpt);
                $the_excerpt   = implode($the_excerpt);

                if ( ! empty($the_excerpt)) {

                    $ellipsis = apply_filters('ppress_content_protection_excerpt_extra', '. . .');

                    $the_excerpt .= $ellipsis;

                    // when truncated text ends with malfunctioned link eg <a href="https://hello.com, <img src="http://hey.com/img.png, remove them
                    $the_excerpt = preg_replace(sprintf("/<(img|a|em)[^>]+(%s)/", preg_quote($ellipsis, '/')), '$2', $the_excerpt);
                }
            }

            $the_excerpt = wpautop(self::close_tags($the_excerpt));
        }

        return $the_excerpt;
    }

    /**
     * See https://stackoverflow.com/a/3810341/2648410
     *
     * @param $content
     *
     * @return false|mixed|string
     */
    public static function close_tags($content)
    {
        if ( ! empty($content)) {
            // remove cos it can be unreliable
            //if (class_exists('\DOMDocument')) {
            // $doc    = new \DOMDocument();
            // $result = $doc->loadHTML($content, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
            /** @see https://stackoverflow.com/a/20675396/2648410 */
            // if ($result) utf8_decode($doc->saveHTML($doc->documentElement));
            // } else {
            /** @see https://stackoverflow.com/a/3810341/2648410 */
            preg_match_all('#<(?!meta|img|br|hr|input\b)\b([a-z]+)(?: .*)?(?<![/|/ ])>#iU', $content, $result);
            $openedtags = $result[1];
            preg_match_all('#</([a-z]+)>#iU', $content, $result);
            $closedtags = $result[1];
            $len_opened = count($openedtags);
            if (count($closedtags) == $len_opened) {
                return $content;
            }
            $openedtags = array_reverse($openedtags);
            for ($i = 0; $i < $len_opened; $i++) {
                if ( ! in_array($openedtags[$i], $closedtags)) {
                    $content .= '</' . $openedtags[$i] . '>';
                } else {
                    unset($closedtags[array_search($openedtags[$i], $closedtags)]);
                }
            }
        }

        return $content;
    }

    /**
     * Hides a restricted product's description and short description from REST responses, such as the public Store
     * API that product blocks use. "edit" context reads skip these filters; users who can edit the product (admins,
     * integrations on /wc/v3) are skipped too, so they read the real text and can't save the message back over it.
     *
     * @param string $description
     * @param \WC_Product $product
     *
     * @return string
     */
    public function woocommerce_rest_product_description($description, $product)
    {
        if (empty($description) || ! $product instanceof \WC_Product) return $description;

        return $this->hide_from_rest($product->get_id()) ? $this->woocommerce_purchase_error_message() : $description;
    }

    /**
     * The /wp/v2/product REST endpoint builds the excerpt from post_excerpt (the short description), not through
     * WooCommerce's getters.
     *
     * @param string $excerpt
     * @param \WP_Post|null $post
     *
     * @return string
     */
    public function woocommerce_rest_product_excerpt($excerpt, $post = null)
    {
        if (empty($excerpt) || ! $post instanceof \WP_Post || 'product' != $post->post_type) return $excerpt;

        return $this->hide_from_rest($post->ID) ? $this->woocommerce_purchase_error_message() : $excerpt;
    }

    /**
     * @param int $product_id
     *
     * @return bool whether this REST request must not see the product's description.
     */
    protected function hide_from_rest($product_id)
    {
        if ( ! class_exists('\WooCommerce') || apply_filters('ppress_content_protection_disable_woocommerce_compatibility', false)) return false;

        $is_rest = function_exists('wp_is_serving_rest_request') ? wp_is_serving_rest_request() : (defined('REST_REQUEST') && REST_REQUEST);

        if ( ! $is_rest || current_user_can('edit_post', $product_id)) return false;

        return false !== $this->is_product_restricted($product_id);
    }

    /**
     * @return string
     */
    public function woocommerce_purchase_error_message()
    {
        $msg = esc_html__('You are not allowed to purchase this product.', 'wp-user-avatar');

        return apply_filters('ppress_content_protection_woocommerce_product_purchase_error_message', $msg);
    }

    /**
     * Restricted products can't be bought on the frontend. WooCommerce then leaves the purchase options out of the
     * add-to-cart form and blocks, refuses the product in the cart and Store API, and drops it from carts restored
     * from the session.
     *
     * @param bool $purchasable
     * @param \WC_Product $product
     *
     * @return bool
     */
    public function woocommerce_is_purchasable($purchasable, $product)
    {
        if ( ! $purchasable || ! is_object($product) || ! method_exists($product, 'get_id')) return $purchasable;

        // admin screens and scheduled tasks don't act for a shopper. Action Scheduler (WooCommerce's job queue, which
        // runs subscription renewals among others) often runs over admin-ajax or WP-CLI as a logged-out user, so its
        // jobs are left alone too.
        if ((is_admin() && ! wp_doing_ajax()) || wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) return $purchasable;
        if (did_action('action_scheduler_before_process_queue') || doing_action('action_scheduler_run_queue')) return $purchasable;

        if (apply_filters('ppress_content_protection_disable_woocommerce_compatibility', false)) return $purchasable;

        return false === $this->is_product_restricted($product->get_id()) ? $purchasable : false;
    }

    /**
     * Block theme counterpart of the single product changes in woocommerce_compatibility(): removes the add to cart
     * blocks of restricted products and, on a restricted product's own page, replaces its short description.
     * The product details block already follows the woocommerce_product_tabs filter, so it shows the restricted message.
     *
     * @param string $block_content
     * @param array $block
     * @param \WP_Block|null $instance
     *
     * @return string
     */
    public function woocommerce_render_block($block_content, $block, $instance = null)
    {
        $block_name = ppress_var($block, 'blockName', '');

        $purchase_blocks = [
            'woocommerce/add-to-cart-form',
            'woocommerce/add-to-cart-with-options',
            'woocommerce/product-button',
        ];

        $is_purchase_block = in_array($block_name, $purchase_blocks, true);

        if ( ! $is_purchase_block && 'core/post-excerpt' != $block_name) return $block_content;

        if (apply_filters('ppress_content_protection_disable_woocommerce_compatibility', false)) return $block_content;

        $product_id = isset($instance->context['postId']) ? absint($instance->context['postId']) : get_the_ID();

        if ( ! $is_purchase_block && ( ! is_singular('product') || $product_id != get_queried_object_id())) return $block_content;

        if (false === $this->is_product_restricted($product_id)) return $block_content;

        if ($is_purchase_block) return '';

        return sprintf(
            '<div class="wp-block-post-excerpt"><p class="wp-block-post-excerpt__excerpt">%s</p></div>',
            $this->woocommerce_purchase_error_message()
        );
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
