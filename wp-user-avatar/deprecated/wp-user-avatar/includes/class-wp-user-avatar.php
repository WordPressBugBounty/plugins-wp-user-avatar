<?php

use ProfilePress\Core\Classes\ImageUploader;

/**
 * Defines all profile and upload settings.
 *
 *
 */
class WP_User_Avatar
{
    public static $cover_photo_upload_error = false;
    private static $wpua_upload_extension = '';

    public function __construct()
    {
        global $pagenow, $wpua_admin;
        // Add WPUA to profile for users with permission
        if (is_user_logged_in()) {
            // Profile functions and scripts
            add_action('personal_options_update', array($this, 'wpua_action_process_option_update'));
            add_action('edit_user_profile_update', array($this, 'wpua_action_process_option_update'));
            add_action('user_new_form', array($this, 'wpua_action_show_user_profile'));
            add_action('user_register', array($this, 'wpua_action_process_option_update'));

            // Upload errors
            add_action('user_profile_update_errors', array($this, 'wpua_upload_errors'), 10, 3);

            // backward compat eg https://wordpress.org/support/topic/avatar-section-not-showing/#post-13916424
            add_action('show_user_profile', function ($user) {
                if (is_admin()) return;
                $this->wpua_action_show_user_profile($user);
            });

            add_action('edit_user_profile', function ($user) {
                if (is_admin()) return;
                $this->wpua_action_show_user_profile($user);
            });

            add_filter('user_profile_picture_description', function ($description = '', $profileuser = null) {
                ob_start();
                echo '<style>.user-profile-picture > td > .avatar {display: none;}</style>';
                self::wpua_core_show_user_profile($profileuser);

                if ( ! apply_filters('ppress_wp_user_profile_disable_cover_photo_upload', false)) {
                    printf('</p></td></tr><tr class="ppress-user-cover-image"><th>%s</th><td>', esc_html__('Cover Photo', 'wp-user-avatar'));
                    self::wpua_core_show_cover_photo($profileuser);
                }

                return ob_get_clean();

            }, PHP_INT_MAX - 1, 2);
            // Admin scripts
            $pages = array('profile.php', 'options-discussion.php', 'user-edit.php', 'user-new.php');

            if (in_array($pagenow, $pages) || $wpua_admin->wpua_is_menu_page()) {
                add_action('admin_enqueue_scripts', array($this, 'wpua_media_upload_scripts'));
            }
            // Front pages
            if ( ! is_admin()) {
                add_action('show_user_profile', array($this, 'wpua_media_upload_scripts'));
                add_action('edit_user_profile', array($this, 'wpua_media_upload_scripts'));
            }
        }

        add_filter('media_view_settings', array($this, 'wpua_media_view_settings'), 10, 1);
    }

    /**
     * @param WP_User $user
     */
    public static function wpua_core_show_cover_photo($user)
    {
        ?>
        <div class="ppress-cover-photo-uploader">
            <input type="file" name="eup_cover_image">
            <input type="submit" name="submit" class="button" value="<?php esc_attr_e('Upload', 'wp-user-avatar'); ?>">
        </div>
        <div class="ppress-cover-photo-wrap" style="margin-top: 10px">
            <img style="width: 450px;height:auto" src="<?= esc_url(ppress_get_cover_image_url($user->ID)) ?>">
            <?php if (ppress_user_has_cover_image($user->ID)) : ?>
                <br>
                <a href="#" class="button ppress-remove-cover-photo" data-user_id="<?= esc_attr($user->ID) ?>"><?php esc_attr_e('Remove', 'wp-user-avatar'); ?></a>
            <?php endif; ?>
        </div>
        <p>
        <?php
        // <p> is necessary because we are hacking into profile picture filter to display these uploaders
    }

    /**
     * Avatars have no parent posts
     *
     * @param array $settings
     * array $settings
     */
    public function wpua_media_view_settings($settings)
    {
        global $post, $wpua_is_profile;
        // Get post ID so not to interfere with media uploads
        // Don't use post ID on front pages if there's a WPUA uploader
        if ( ! is_admin() && $wpua_is_profile == 1) {
            $settings['post']['id'] = 0;
        }

        return $settings;
    }

    /**
     * Media Uploader
     */
    public static function wpua_media_upload_scripts()
    {
        global $current_user, $mustache_admin, $pagenow, $post, $show_avatars, $wp_user_avatar, $wpua_admin, $wpua_functions, $wpua_is_profile, $wpua_upload_size_limit, $wpua_cover_upload_size_limit;
        // This is a profile page
        $wpua_is_profile = 1;
        $user            = ($pagenow == 'user-edit.php' && isset($_GET['user_id'])) ? get_user_by('id', $_GET['user_id']) : $current_user;
        wp_enqueue_style('wp-user-avatar', WPUA_URL . 'css/wp-user-avatar.css', "", WPUA_VERSION);

        wp_enqueue_script('jquery');

        wp_enqueue_script('ppress-admin-cover-photo', WPUA_URL . 'js/cover-photo.js', array('jquery'), WPUA_VERSION, true);

        if ($wp_user_avatar->wpua_is_author_or_above()) {
            wp_enqueue_script('admin-bar');
            wp_enqueue_media(array('post' => $post));
            wp_enqueue_script('wp-user-avatar', WPUA_URL . 'js/wp-user-avatar.js', array('jquery', 'media-editor'), WPUA_VERSION, true);
        } else {
            wp_enqueue_script('wp-user-avatar', WPUA_URL . 'js/wp-user-avatar-user.js', array('jquery'), WPUA_VERSION, true);
        }
        // Admin scripts
        if ($pagenow == 'options-discussion.php' || $wpua_admin->wpua_is_menu_page()) {
            // Size limit slider
            wp_enqueue_script('jquery-ui-slider');
            wp_enqueue_style('wp-user-avatar-jqueryui', WPUA_URL . 'css/jquery.ui.slider.css', "", null);
            // Default avatar
            wp_localize_script('wp-user-avatar', 'wpua_custom', array('avatar_thumb' => $mustache_admin));
            // Settings control
            wp_enqueue_script('wp-user-avatar-admin', WPUA_URL . 'js/wp-user-avatar-admin.js', array('wp-user-avatar'), WPUA_VERSION, true);
            wp_localize_script('wp-user-avatar-admin', 'wpua_admin', array('upload_size_limit' => $wpua_upload_size_limit, 'cover_upload_size_limit' => $wpua_cover_upload_size_limit, 'max_upload_size' => wp_max_upload_size()));
        } else {
            // Original user avatar
            $avatar_medium_src = (bool)$show_avatars == 1 ? $wpua_functions->wpua_get_avatar_original($user->user_email, 'medium') : includes_url() . 'images/blank.gif';
            wp_localize_script(
                'ppress-admin-cover-photo',
                'wpua_custom',
                array(
                    'avatar_thumb' => $avatar_medium_src,

                    'confirm_delete' => esc_html__('Are you sure?', 'wp-user-avatar'),
                    'deleting_text'  => esc_html__('Deleting...', 'wp-user-avatar'),
                    'deleting_error' => esc_html__('An error occurred. Please try again.', 'wp-user-avatar'),
                    'nonce'          => wp_create_nonce('ppress-frontend-nonce')
                )
            );
        }
    }

    public static function wpua_core_show_user_profile($user)
    {
        global $blog_id, $show_avatars, $wpdb, $wp_user_avatar, $wpua_functions, $wpua_upload_size_limit_with_units, $wpua_cover_upload_size_limit_with_units;

        $has_wp_user_avatar = has_wp_user_avatar($user->ID ?? 0);
        // Get WPUA attachment ID
        $wpua = get_user_meta($user->ID ?? 0, $wpdb->get_blog_prefix($blog_id) . 'user_avatar', true);
        // Show remove button if WPUA is set
        $hide_remove = ! $has_wp_user_avatar ? 'wpua-hide' : "";
        // Hide image tags if show avatars is off
        $hide_images = ! $has_wp_user_avatar && (bool)$show_avatars == 0 ? 'wpua-no-avatars' : "";
        // If avatars are enabled, get original avatar image or show blank
        $avatar_medium_src = (bool)$show_avatars == 1 ? $wpua_functions->wpua_get_avatar_original($user->user_email ?? '', 'medium') : includes_url() . 'images/blank.gif';
        // Check if user has wp_user_avatar, if not show image from above
        $avatar_medium = $has_wp_user_avatar ? get_wp_user_avatar_src($user->ID, 'medium') : $avatar_medium_src;
        // Check if user has wp_user_avatar, if not show image from above
        $avatar_thumbnail     = $has_wp_user_avatar ? get_wp_user_avatar_src($user->ID, 96) : $avatar_medium_src;
        $edit_attachment_link = esc_url(add_query_arg(array('post' => $wpua, 'action' => 'edit'), admin_url('post.php')));
        // Chck if admin page
        ?>
        <input type="hidden" name="wp-user-avatar" id="<?php echo ($user == 'add-new-user') ? 'wp-user-avatar' : 'wp-user-avatar-existing' ?>" value="<?php echo esc_attr($wpua); ?>"/>
        <input type="hidden" name="wp-user-avatar-is-dirty" id="wp-user-avatar-is-dirty" value="false"/>
        <?php if ($wp_user_avatar->wpua_is_author_or_above()) : // Button to launch Media Uploader ?>

        <p id="<?php echo ($user == 'add-new-user') ? 'wpua-add-button' : 'wpua-add-button-existing' ?>">
            <button type="button" class="button" id="<?php echo ($user == 'add-new-user') ? 'wpua-add' : 'wpua-add-existing' ?>" name="<?php echo ($user == 'add-new-user') ? 'wpua-add' : 'wpua-add-existing' ?>" data-title="<?php esc_attr_e('Choose Image', 'wp-user-avatar'); ?>: <?php echo esc_attr(! empty($user->display_name) ? $user->display_name : ''); ?>"><?php _e('Choose Image', 'wp-user-avatar'); ?></button>
        </p>

    <?php elseif ( ! $wp_user_avatar->wpua_is_author_or_above()) : // Upload button ?>
        <p id="<?php echo ($user == 'add-new-user') ? 'wpua-upload-button' : 'wpua-upload-button-existing' ?>">
            <input name="wpua-file" id="<?php echo ($user == 'add-new-user') ? 'wpua-file' : 'wpua-file-existing' ?>" type="file"/>
            <button type="submit" class="button" id="<?php echo ($user == 'add-new-user') ? 'wpua-upload' : 'wpua-upload-existing' ?>" name="submit" value="<?php _e('Upload', 'wp-user-avatar'); ?>"><?php _e('Upload', 'wp-user-avatar'); ?></button>
        </p>
        <p id="<?php echo ($user == 'add-new-user') ? 'wpua-upload-messages' : 'wpua-upload-messages-existing' ?>">
            <span id="<?php echo ($user == 'add-new-user') ? 'wpua-max-upload' : 'wpua-max-upload-existing' ?>" class="description"><?php printf(__('Maximum upload file size: %d%s.', 'wp-user-avatar'), esc_html($wpua_upload_size_limit_with_units), esc_html('KB')); ?></span>
            <span id="<?php echo ($user == 'add-new-user') ? 'wpua-allowed-files' : 'wpua-allowed-files-existing' ?>" class="description"><?php _e('Allowed Files', 'wp-user-avatar'); ?>: <?php _e('<code>jpg jpeg png gif</code>', 'wp-user-avatar'); ?></span>
        </p>
    <?php endif; ?>
        <div id="<?php echo ($user == 'add-new-user') ? 'wpua-images' : 'wpua-images-existing' ?>" class="<?php echo $hide_images; ?>">
            <p id="<?php echo ($user == 'add-new-user') ? 'wpua-preview' : 'wpua-preview-existing' ?>">
                <img src="<?php echo esc_url($avatar_medium); ?>" alt=""/>
                <span class="description"><?php _e('Original Size', 'wp-user-avatar'); ?></span>
            </p>
            <p id="<?php echo ($user == 'add-new-user') ? 'wpua-thumbnail' : 'wpua-thumbnail-existing' ?>">
                <img src="<?php echo esc_url($avatar_thumbnail); ?>" alt=""/>
                <span class="description"><?php _e('Thumbnail', 'wp-user-avatar'); ?></span>
            </p>
            <p id="<?php echo ($user == 'add-new-user') ? 'wpua-remove-button' : 'wpua-remove-button-existing' ?>" class="<?php echo $hide_remove; ?>">
                <button type="button" class="button" id="<?php echo ($user == 'add-new-user') ? 'wpua-remove' : 'wpua-remove-existing' ?>" name="wpua-remove"><?php _e('Remove Image', 'wp-user-avatar'); ?></button>
            </p>
            <p id="<?php echo ($user == 'add-new-user') ? 'wpua-undo-button' : 'wpua-undo-button-existing' ?>">
                <button type="button" class="button" id="<?php echo ($user == 'add-new-user') ? 'wpua-undo' : 'wpua-undo-existing' ?>" name="wpua-undo"><?php _e('Undo', 'wp-user-avatar'); ?></button>
            </p>
        </div>
        <?php
    }

    /**
     * Add to edit user profile
     *
     * @param object $user
     */
    public static function wpua_action_show_user_profile($user)
    {
        $is_admin = is_admin() ? '_admin' : "";

        do_action('wpua_before_avatar' . $is_admin);

        self::wpua_core_show_user_profile($user);

        do_action('wpua_after_avatar' . $is_admin); ?>
        <?php
    }

    /**
     * Add upload error messages
     *
     * @param array $errors
     * @param bool $update
     * @param object $user
     */
    public function wpua_upload_errors($errors, $update, $user)
    {
        global $wpua_upload_size_limit;

        // cover photo shim
        if (self::$cover_photo_upload_error) {
            $errors->add('eup_cover_image', self::$cover_photo_upload_error);
        }

        if ( ! $this->wpua_is_author_or_above()) {

            if ($update && ! empty($_FILES['wpua-file']['name']) && ! empty($_FILES['wpua-file']['tmp_name'])) {
                $size       = $_FILES['wpua-file']['size'];
                $upload_dir = wp_upload_dir();
                $tmp_name   = $_FILES['wpua-file']['tmp_name'];
                // personal_options_update runs first and moves a valid upload out of tmp.
                // A missing temp file means that check already accepted it; do not fail the profile save.
                if (is_string($tmp_name) && is_file($tmp_name) && ! self::wpua_validate_image_file($tmp_name, $_FILES['wpua-file']['name'])) {
                    $errors->add('wpua_file_type', __('This file is not an image. Please try another.', 'wp-user-avatar'));
                }
                // Upload size limit
                if ( ! empty($size) && $size > $wpua_upload_size_limit) {
                    $errors->add('wpua_file_size', __('Memory exceeded. Please try another smaller file.', 'wp-user-avatar'));
                }
                // Check if directory is writeable
                if ( ! is_writeable($upload_dir['path'])) {
                    $errors->add('wpua_file_directory', sprintf(__('Unable to create directory %s. Is its parent directory writable by the server?', 'wp-user-avatar'), $upload_dir['path']));
                }
            }
        }
    }

    /**
     * Set upload size limit
     *
     * @param object $file
     *
     * @return object $file
     */
    public static function wpua_handle_upload_prefilter($file)
    {
        global $wpua_upload_size_limit;
        $size = $file['size'];

        if ( ! empty($size) && $size > $wpua_upload_size_limit) {
            /**
             * Error handling that only appears on front pages
             */
            add_action('user_profile_update_errors', function ($errors) {
                $errors->add('wpua_file_size', __('Memory exceeded. Please try another smaller file.', 'wp-user-avatar'));
            }, 10);

            $file['error'] = __('Memory exceeded. Please try another smaller file.', 'wp-user-avatar');
        }

        return $file;
    }

    /**
     * Image types allowed for profile picture uploads.
     *
     * @return array
     */
    public static function wpua_allowed_image_mimes()
    {
        return array(
            'jpg|jpeg|jpe' => 'image/jpeg',
            'gif'          => 'image/gif',
            'png'          => 'image/png',
        );
    }

    /**
     * Validate an image file using its extension and actual image MIME type.
     *
     * @param string $file
     * @param string $filename
     * @return bool
     */
    public static function wpua_validate_image_file($file, $filename)
    {
        return false !== self::wpua_get_validated_image_extension($file, $filename);
    }

    /**
     * Get the canonical extension for a validated image file.
     *
     * @param string $file
     * @param string $filename
     * @return string|false
     */
    public static function wpua_get_validated_image_extension($file, $filename)
    {
        if ( ! is_string($file) || ! is_string($filename) || ! is_file($file) || ! is_readable($file)) return false;

        $image_mimes    = self::wpua_allowed_image_mimes();
        $extension_type = wp_check_filetype($filename, $image_mimes);
        $filetype       = wp_check_filetype_and_ext($file, $filename, $image_mimes);

        if (empty($extension_type['ext']) || empty($extension_type['type']) || empty($filetype['ext']) || empty($filetype['type'])) {
            return false;
        }

        $image_mime = wp_get_image_mime($file);

        if ($filetype['type'] !== $extension_type['type'] || $image_mime !== $filetype['type']) {
            return false;
        }

        $mime_extensions = array(
            'image/jpeg' => 'jpg',
            'image/gif'  => 'gif',
            'image/png'  => 'png',
        );

        return isset($mime_extensions[$image_mime]) ? $mime_extensions[$image_mime] : false;
    }

    /**
     * Reject a prefiltered upload before WordPress moves it to the uploads directory.
     *
     * @param array $file
     * @return array
     */
    public static function wpua_validate_upload_prefilter($file)
    {
        self::$wpua_upload_extension = '';

        if ( ! empty($file['error'])) return $file;

        $extension = empty($file['name']) || empty($file['tmp_name']) ? false : self::wpua_get_validated_image_extension($file['tmp_name'], $file['name']);
        if (false === $extension) {
            $file['error'] = __('This file is not an image. Please try another.', 'wp-user-avatar');
        } else {
            self::$wpua_upload_extension = $extension;
            $file['name'] = self::wpua_generate_random_upload_filename($extension);
        }

        return $file;
    }

    /**
     * Generate a random upload filename with its validated extension.
     *
     * @param string $extension
     * @return string
     */
    public static function wpua_generate_random_upload_filename($extension)
    {
        try {
            $filename = bin2hex(random_bytes(16));
        } catch (Exception $e) {
            $filename = wp_generate_password(32, false, false);
        }

        return $filename . '.' . $extension;
    }

    /**
     * Create a unique random upload filename using the validated extension.
     *
     * @param string $directory
     * @param string $name
     * @param string $extension
     * @return string
     */
    public static function wpua_unique_upload_filename($directory, $name, $extension)
    {
        if (empty(self::$wpua_upload_extension)) return self::wpua_generate_random_upload_filename('');

        do {
            $filename = self::wpua_generate_random_upload_filename(self::$wpua_upload_extension);
        } while (file_exists(trailingslashit($directory) . $filename));

        return $filename;
    }

    /**
     * Reassert the validated random filename after other filename filters run.
     *
     * @param string $filename
     * @param string $extension
     * @param string $directory
     * @param callable $unique_filename_callback
     * @return string
     */
    public static function wpua_enforce_upload_filename($filename, $extension, $directory, $unique_filename_callback)
    {
        if (empty(self::$wpua_upload_extension)) return $filename;

        return self::wpua_unique_upload_filename($directory, $filename, '.' . self::$wpua_upload_extension);
    }

    /**
     * Validate a saved upload and remove it when it is not an allowed image.
     *
     * @param string $file
     * @return bool
     */
    public static function wpua_validate_and_cleanup_upload($file)
    {
        if (is_string($file) && self::wpua_validate_image_file($file, basename($file))) return true;

        if (is_string($file) && file_exists($file)) {
            wp_delete_file($file);
        }

        return false;
    }

    /**
     * Update user meta
     *
     * @param int $user_id
     */
    public static function wpua_action_process_option_update($user_id)
    {
        global $blog_id, $post, $wpdb, $wp_user_avatar, $wpua_resize_crop, $wpua_resize_h, $wpua_resize_upload, $wpua_resize_w;

        // cover photo upload handler

        if ( ! empty($_FILES['eup_cover_image']['name'])) {

            $upload_cover_image = ImageUploader::process($_FILES['eup_cover_image'], ImageUploader::COVER_IMAGE, PPRESS_COVER_IMAGE_UPLOAD_DIR);

            if (is_wp_error($upload_cover_image)) {
                self::$cover_photo_upload_error = $upload_cover_image->get_error_message();
            } else {
                update_user_meta($user_id, 'pp_profile_cover_image', $upload_cover_image);
            }
        }

        // Check if user has publish_posts capability
        if ($wp_user_avatar->wpua_is_author_or_above()) {
            $wpua_id = isset($_POST['wp-user-avatar']) ? absint($_POST['wp-user-avatar']) : 0;

            if ( ! empty($wpua_id)) {
                $current_wpua_id = absint(get_user_meta($user_id, $wpdb->get_blog_prefix($blog_id) . 'user_avatar', true));
                // Only accept an image attachment the current user can edit, or the one already assigned to this user.
                $is_valid_wpua = wp_attachment_is_image($wpua_id) && ($wpua_id === $current_wpua_id || current_user_can('edit_post', $wpua_id));
                // Invalid selection: leave the existing avatar untouched.
                if ( ! $is_valid_wpua) return;
            }

            $wpua_id = ! empty($wpua_id) ? $wpua_id : "";
            // Remove old attachment postmeta
            delete_metadata('post', null, '_wp_attachment_wp_user_avatar', $user_id, true);
            // Create new attachment postmeta
            if ( ! empty($wpua_id)) {
                add_post_meta($wpua_id, '_wp_attachment_wp_user_avatar', $user_id);
            }
            // Update usermeta
            update_user_meta($user_id, $wpdb->get_blog_prefix($blog_id) . 'user_avatar', $wpua_id);

            /** WP User Avatar Adapter STARTS */
            if (ppress_var($_POST, 'wp-user-avatar-is-dirty', 'false') == 'true' && (empty($wpua_id) || ! empty($_POST['wp-user-avatar']))) {
                delete_user_meta($user_id, 'pp_profile_avatar');
            }
            /** WP User Avatar Adapter ENDS */
        } else {
            // Remove attachment info if avatar is blank
            if (isset($_POST['wp-user-avatar']) && empty($_POST['wp-user-avatar'])) {
                // Delete other uploads by user
                $q                = array(
                    'author'         => $user_id,
                    'post_type'      => 'attachment',
                    'post_status'    => 'inherit',
                    'posts_per_page' => '-1',
                    'meta_query'     => array(
                        array(
                            'key'     => '_wp_attachment_wp_user_avatar',
                            'value'   => "",
                            'compare' => '!='
                        )
                    )
                );
                $avatars_wp_query = new WP_Query($q);
                while ($avatars_wp_query->have_posts()) : $avatars_wp_query->the_post();
                    wp_delete_attachment($post->ID);
                endwhile;
                wp_reset_query();
                // Remove attachment postmeta
                delete_metadata('post', null, '_wp_attachment_wp_user_avatar', $user_id, true);
                // Remove usermeta
                update_user_meta($user_id, $wpdb->get_blog_prefix($blog_id) . 'user_avatar', "");

                /** WP User Avatar Adapter STARTS */
                delete_user_meta($user_id, 'pp_profile_avatar');
                /** WP User Avatar Adapter ENDS */
            }

            // Create attachment from upload
            if (isset($_POST['submit']) && $_POST['submit'] && ! empty($_FILES['wpua-file']['name']) && ! empty($_FILES['wpua-file']['tmp_name'])) {

                if (get_current_user_id() !== (int)$user_id && ! current_user_can('edit_user', $user_id)) return;

                $upload = $_FILES['wpua-file'];
                if ( ! is_string($upload['tmp_name']) || ! is_string($upload['name']) || ! is_uploaded_file($upload['tmp_name']) || ! self::wpua_validate_image_file($upload['tmp_name'], $upload['name'])) {
                    return;
                }

                $size_prefilter_added = false;
                if ( ! $wp_user_avatar->wpua_is_author_or_above()) {
                    // Prefilter upload size. @see https://developer.wordpress.org/reference/hooks/wp_handle_upload_prefilter/#comment-2359
                    add_filter('wp_handle_upload_prefilter', array(__CLASS__, 'wpua_handle_upload_prefilter'));
                    $size_prefilter_added = true;
                }

                $image_mimes = self::wpua_allowed_image_mimes();
                $name = $upload['name'];

                // Run after other prefilters so a changed filename is also checked before WordPress saves the file.
                add_filter('wp_handle_upload_prefilter', array(__CLASS__, 'wpua_validate_upload_prefilter'), PHP_INT_MAX);
                add_filter('wp_unique_filename', array(__CLASS__, 'wpua_enforce_upload_filename'), PHP_INT_MAX, 4);
                try {
                    $file = wp_handle_upload($upload, array(
                        'test_form'                => false,
                        'mimes'                    => $image_mimes,
                        'unique_filename_callback' => array(__CLASS__, 'wpua_unique_upload_filename'),
                    ));
                } finally {
                    remove_filter('wp_handle_upload_prefilter', array(__CLASS__, 'wpua_validate_upload_prefilter'), PHP_INT_MAX);
                    remove_filter('wp_unique_filename', array(__CLASS__, 'wpua_enforce_upload_filename'), PHP_INT_MAX);
                    self::$wpua_upload_extension = '';
                    if ($size_prefilter_added) {
                        remove_filter('wp_handle_upload_prefilter', array(__CLASS__, 'wpua_handle_upload_prefilter'));
                    }
                }

                if ( ! is_array($file) || ! empty($file['error']) || empty($file['file'])) return;

                if ( ! self::wpua_validate_and_cleanup_upload($file['file'])) return;

                $type       = wp_get_image_mime($file['file']);
                $upload_dir = wp_upload_dir();
                if (is_writeable($upload_dir['path'])) {
                    if ( ! empty($type)) {
                        // Resize uploaded image
                        if ((bool)$wpua_resize_upload == 1) {
                            // Original image
                            $uploaded_image = wp_get_image_editor($file['file']);
                            // Check for errors
                            if ( ! is_wp_error($uploaded_image)) {

                                $uploaded_image->resize($wpua_resize_w, $wpua_resize_h, $wpua_resize_crop);

                                $uploaded_image->save($file['file']);
                            }
                        }
                        // Break out file info
                        $name_parts = pathinfo($name);
                        $name       = trim(substr($name, 0, -(1 + strlen($name_parts['extension']))));
                        $url        = $file['url'];
                        $file       = $file['file'];
                        $title      = $name;
                        // Use image exif/iptc data for title if possible
                        if ($image_meta = @wp_read_image_metadata($file)) {
                            if (trim($image_meta['title']) && ! is_numeric(sanitize_title($image_meta['title']))) {
                                $title = $image_meta['title'];
                            }
                        }
                        // Construct the attachment array
                        $attachment = array(
                            'guid'           => $url,
                            'post_mime_type' => $type,
                            'post_title'     => $title,
                            'post_content'   => ""
                        );
                        // This should never be set as it would then overwrite an existing attachment
                        if (isset($attachment['ID'])) {
                            unset($attachment['ID']);
                        }
                        // Save the attachment metadata
                        $attachment_id = wp_insert_attachment($attachment, $file);
                        if ( ! is_wp_error($attachment_id)) {
                            // Delete other uploads by user
                            $q                = array(
                                'author'         => $user_id,
                                'post_type'      => 'attachment',
                                'post_status'    => 'inherit',
                                'posts_per_page' => '-1',
                                'meta_query'     => array(
                                    array(
                                        'key'     => '_wp_attachment_wp_user_avatar',
                                        'value'   => "",
                                        'compare' => '!='
                                    )
                                )
                            );
                            $avatars_wp_query = new WP_Query($q);
                            while ($avatars_wp_query->have_posts()) : $avatars_wp_query->the_post();
                                wp_delete_attachment($post->ID);
                            endwhile;
                            wp_reset_query();
                            wp_update_attachment_metadata($attachment_id, wp_generate_attachment_metadata($attachment_id, $file));
                            // Remove old attachment postmeta
                            delete_metadata('post', null, '_wp_attachment_wp_user_avatar', $user_id, true);
                            // Create new attachment postmeta
                            update_post_meta($attachment_id, '_wp_attachment_wp_user_avatar', $user_id);
                            // Update usermeta
                            update_user_meta($user_id, $wpdb->get_blog_prefix($blog_id) . 'user_avatar', $attachment_id);
                        }
                    }
                }
            }
        }

    }

    /**
     * Check if current user has at least Author privileges
     * @return bool
     */
    public function wpua_is_author_or_above()
    {
        return current_user_can('edit_published_posts') && current_user_can('upload_files') && current_user_can('publish_posts') && current_user_can('delete_published_posts');
    }
}

/**
 * Initialize WP_User_Avatar
 */
function wpua_init()
{
    global $wp_user_avatar;
    $wp_user_avatar = new WP_User_Avatar();
}

add_action('init', 'wpua_init');
