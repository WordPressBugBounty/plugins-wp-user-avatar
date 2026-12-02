<?php
/**
 * TinyMCE button for Visual Editor.
 *
 *
 */

/**
 * Add TinyMCE button
 */
function wpua_add_buttons() {
  // Add only in Rich Editor mode
  if(current_user_can('edit_posts') && get_user_option('rich_editing') == 'true') {
    add_filter('mce_external_plugins', 'wpua_add_tinymce_plugin');
    add_filter('mce_buttons', 'wpua_register_button');
  }
}
add_action('init', 'wpua_add_buttons');

/**
 * Register TinyMCE button
 * @param array $buttons
 * @return array
 */
function wpua_register_button($buttons) {
  array_push($buttons, 'separator', 'wpUserAvatar');
  return $buttons;
}

/**
 * Load TinyMCE plugin
 * @param array $plugin_array
 * @return array
 */
function wpua_add_tinymce_plugin($plugins) {
  $plugins['wpUserAvatar'] = WPUA_INC_URL.'tinymce/editor_plugin.js';
  return $plugins;
}

/**
 * Call TinyMCE window content via admin-ajax
 */
function wpua_ajax_tinymce() {
  // Only users who can write posts use the editor button; it lists site users.
  if(!current_user_can('edit_posts')) {
    wp_die(-1, 403);
  }
  include_once(WPUA_INC.'tinymce/window.php');
  die();
}
add_action('wp_ajax_wp_user_avatar_tinymce', 'wpua_ajax_tinymce');
