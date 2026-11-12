<?php

namespace ProfilePress\Core\NavigationMenuLinks;

if ( ! defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * ProfilePress links (log in, log out, sign up, my profile, edit profile) in block themes' Navigation block.
 *
 * Classic menus resolve them on wp_setup_nav_menu_item, which the Navigation block doesn't run, so there they pointed
 * at "#pp-login#" and showed whether logged in or not. Block themes also have no Appearance → Menus screen to add
 * them from, so they're offered in the Navigation block's link inserter.
 */
class NavigationBlock
{
    const HIDDEN = 'ppressHidden';

    public function __construct()
    {
        // the Navigation block and its submenus render their links themselves, without render_block_data.
        add_filter('block_core_navigation_render_inner_blocks', [$this, 'resolve_links']);
        add_filter('render_block_core/navigation-link', [$this, 'maybe_hide'], 10, 2);
        add_filter('render_block_core/navigation-submenu', [$this, 'maybe_hide'], 10, 2);

        add_filter('get_block_type_variations', [$this, 'variations'], 10, 2);
    }

    /**
     * Sets the link's URL and label for the current visitor, the same way as in classic menus (including the
     * pp_nav_* filters), before the block renders.
     *
     * @param array $parsed_block
     *
     * @return array
     */
    public function resolve_link($parsed_block)
    {
        if ( ! in_array($parsed_block['blockName'] ?? '', ['core/navigation-link', 'core/navigation-submenu'], true)) {
            return $parsed_block;
        }

        $url = (string)($parsed_block['attrs']['url'] ?? '');

        if (false === strpos($url, '#pp-')) return $parsed_block;

        // the editor's link field only accepts "#pp-login" (one "#"); classic menus use "#pp-login#".
        if (preg_match('/^#pp-[a-z]+$/', $url)) $url .= '#';

        $item = (object)[
            'url'   => $url,
            'title' => wp_strip_all_tags((string)($parsed_block['attrs']['label'] ?? '')),
        ];

        $item = Frontend::get_instance()->setup_nav_menu_item($item);

        // classic menus drop an item whose title was set to its URL; see Frontend::wp_nav_menu_objects().
        if (isset($item->title, $item->url) && $item->title === $item->url) {
            $parsed_block['attrs'][self::HIDDEN] = true;

            return $parsed_block;
        }

        $parsed_block['attrs']['url']   = $item->url;
        $parsed_block['attrs']['label'] = $item->title;

        return $parsed_block;
    }

    /**
     * @param \WP_Block_List $inner_blocks
     *
     * @return \WP_Block_List
     */
    public function resolve_links($inner_blocks)
    {
        foreach ($inner_blocks as $block) {

            if ( ! $block instanceof \WP_Block) continue;

            // links in a submenu, at any depth.
            if ('core/navigation-submenu' === $block->name && $block->inner_blocks instanceof \WP_Block_List) {
                $this->resolve_links($block->inner_blocks);
            }

            $resolved = $this->resolve_link(['blockName' => $block->name, 'attrs' => $block->attributes]);

            if ($resolved['attrs'] !== $block->attributes) {
                $block->attributes            = $resolved['attrs'];
                $block->parsed_block['attrs'] = array_merge($block->parsed_block['attrs'] ?? [], $resolved['attrs']);
            }
        }

        return $inner_blocks;
    }

    public function maybe_hide($content, $block)
    {
        return empty($block['attrs'][self::HIDDEN]) ? $content : '';
    }

    /**
     * The links, in the Navigation block's inserter.
     *
     * @param array $variations
     * @param \WP_Block_Type $block_type
     *
     * @return array
     */
    public function variations($variations, $block_type)
    {
        if ('core/navigation-link' !== $block_type->name) return $variations;

        // "#pp-login" rather than classic menus' "#pp-login#", which the editor's link field rejects; both work.
        $links = [
            'login'       => [__('Log In', 'wp-user-avatar'), '#pp-login', __('Shown to logged-out visitors.', 'wp-user-avatar')],
            'logout'      => [__('Log Out', 'wp-user-avatar'), '#pp-logout', __('Shown to logged-in users.', 'wp-user-avatar')],
            'loginout'    => [__('Log In', 'wp-user-avatar') . ' | ' . __('Log Out', 'wp-user-avatar'), '#pp-loginout', __('"Log In" for visitors, "Log Out" for logged-in users. Keep the "|" between the two labels.', 'wp-user-avatar')],
            'signup'      => [__('Sign Up', 'wp-user-avatar'), '#pp-signup', __('Shown to logged-out visitors.', 'wp-user-avatar')],
            'myprofile'   => [__('My Profile', 'wp-user-avatar'), '#pp-myprofile', __('Shown to logged-in users.', 'wp-user-avatar')],
            'editprofile' => [__('Edit Profile', 'wp-user-avatar'), '#pp-editprofile', __('Shown to logged-in users.', 'wp-user-avatar')],
        ];

        foreach ($links as $key => [$label, $url, $description]) {
            $variations[] = [
                'name'        => 'ppress-' . $key,
                /* translators: %s: link label, e.g. Log In */
                'title'       => sprintf(__('%s (ProfilePress)', 'wp-user-avatar'), $label),
                'description' => $description,
                'icon'        => 'admin-users',
                'attributes'  => ['label' => $label, 'url' => $url, 'kind' => 'custom', 'type' => 'custom'],
                'scope'       => ['inserter'],
                // an inserted link shows as this variation, not "Custom Link", while its URL is unchanged.
                'isActive'    => ['url'],
            ];
        }

        return $variations;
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
