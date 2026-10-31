<?php

namespace ProfilePress\Core\LMS;

if ( ! defined('ABSPATH')) {
    exit;
}

class Settings
{
    const DEFAULT_ACCENT_COLOR = '#2563eb';

    public function __construct()
    {
        add_filter('ppress_settings_page_args', [$this, 'settings_page'], -1);

        // flush permalinks whenever the course or lesson slug changes, including the very first time they're registered.
        add_action('init', [__CLASS__, 'maybe_flush_rewrite_rules'], 99);

        // after ProfilePress clears other plugins' notices from its screens, at admin_init.
        add_action('admin_init', function () {
            add_action('admin_notices', [$this, 'slug_clash_notice']);
        }, 20);
        add_filter('ppress_global_site_access_allowed', [$this, 'public_course_pages']);
    }

    /**
     * Courses can be turned off for sites that don't use them, e.g. ones running another LMS plugin.
     */
    public static function is_disabled()
    {
        return ppress_settings_by_key('lms_disable', '', true) == 'yes';
    }

    /**
     * With courses turned off, the Courses settings tab only offers the switch to turn them back on.
     */
    public static function register_disabled_settings()
    {
        add_filter('ppress_settings_page_args', function ($args) {
            $args['ppress_lms_settings'] = [
                'tab_title'     => esc_html__('Courses', 'wp-user-avatar'),
                'section_title' => esc_html__('Course Settings', 'wp-user-avatar'),
                'dashicon'      => 'dashicons-welcome-learn-more',
                'lms_disable'   => self::disable_field(),
            ];

            return $args;
        }, -1);

        // the course and lesson URLs must stop shadowing other plugins' and pages' URLs.
        add_action('init', [__CLASS__, 'maybe_flush_rewrite_rules'], 99);
    }

    private static function disable_field()
    {
        return [
            'type'           => 'checkbox',
            'label'          => esc_html__('Turn Off Courses', 'wp-user-avatar'),
            'checkbox_label' => esc_html__('Turn off', 'wp-user-avatar'),
            'value'          => 'yes',
            'description'    => esc_html__('Removes the Courses menu, course and lesson pages, and the My Courses account tab. Your courses and student progress are kept, and come back when you turn courses on again.', 'wp-user-avatar'),
        ];
    }

    public function public_course_pages($allowed)
    {
        if ($allowed || ppress_settings_by_key('lms_public_course_pages', '', true) != 'yes') return $allowed;

        return is_singular(PostTypes::COURSE) || is_post_type_archive(PostTypes::COURSE) || is_tax(PostTypes::COURSE_CATEGORY);
    }

    public function slug_clash_notice()
    {
        if ( ! current_user_can(PostTypes::manage_capability())) return;

        if ( ! in_array(ppressGET_var('page'), [PPRESS_SETTINGS_SLUG, PPRESS_LMS_COURSES_SETTINGS_SLUG], true)) return;

        $clashes = PostTypes::slug_clashes();

        if (empty($clashes)) return;

        printf(
            '<div class="notice notice-warning"><p><strong>%s</strong></p><ul style="list-style:disc;padding-left:20px">%s</ul><p>%s</p></div>',
            esc_html__('Your course URLs clash with other content', 'wp-user-avatar'),
            '<li>' . implode('</li><li>', $clashes) . '</li>',
            sprintf(
                esc_html__('Change the Course URL Slug or Lesson URL Slug under %s.', 'wp-user-avatar'),
                '<a href="' . esc_url(PPRESS_SETTINGS_SETTING_GENERAL_PAGE . '#ppress_lms_settings') . '">' . esc_html__('ProfilePress » Settings » Courses', 'wp-user-avatar') . '</a>'
            )
        );
    }

    public static function is_focus_mode_enabled()
    {
        return apply_filters('ppress_lms_focus_mode_enabled', ppress_settings_by_key('lms_focus_mode', 'yes', true) == 'yes');
    }

    /**
     * @return string light, dark or auto.
     */
    public static function focus_theme()
    {
        $theme = ppress_settings_by_key('lms_focus_theme', 'light', true);

        return in_array($theme, ['light', 'dark', 'auto'], true) ? $theme : 'light';
    }

    public static function accent_color()
    {
        $color = sanitize_hex_color(ppress_settings_by_key('lms_accent_color', self::DEFAULT_ACCENT_COLOR, true));

        return apply_filters('ppress_lms_accent_color', $color ?: self::DEFAULT_ACCENT_COLOR);
    }

    public static function maybe_flush_rewrite_rules()
    {
        $signature = Init::is_enabled() ? PostTypes::course_slug() . '|' . PostTypes::lesson_slug() : 'off';

        if (get_option('ppress_lms_rewrite_signature') !== $signature) {
            flush_rewrite_rules(false);
            update_option('ppress_lms_rewrite_signature', $signature);
        }
    }

    public function settings_page($args)
    {
        $args['ppress_lms_settings'] = [
            'tab_title'        => esc_html__('Courses', 'wp-user-avatar'),
            'section_title'    => esc_html__('Course Settings', 'wp-user-avatar'),
            'dashicon'         => 'dashicons-welcome-learn-more',
            'lms_general_heading' => [
                'type'  => 'subheading',
                'label' => esc_html__('General', 'wp-user-avatar'),
            ],
            'lms_focus_mode'   => [
                'type'           => 'checkbox',
                'label'          => esc_html__('Focus Mode', 'wp-user-avatar'),
                'checkbox_label' => esc_html__('Enable', 'wp-user-avatar'),
                'value'          => 'yes',
                'default_value'  => 'yes',
                'description'    => esc_html__('Display lessons in a distraction-free learning view with the course outline in a sidebar, instead of inside your theme layout.', 'wp-user-avatar'),
            ],
            'lms_focus_theme'  => [
                'type'        => 'select',
                'label'       => esc_html__('Focus Mode Theme', 'wp-user-avatar'),
                'options'     => [
                    'light' => esc_html__('Light', 'wp-user-avatar'),
                    'dark'  => esc_html__('Dark', 'wp-user-avatar'),
                    'auto'  => esc_html__('Match the student’s device', 'wp-user-avatar'),
                ],
                'value'       => 'light',
                'description' => esc_html__('Default color theme of the focus mode lesson view. Students can switch between light and dark with the moon button; their choice is remembered on their device.', 'wp-user-avatar'),
            ],
            'lms_accent_color' => [
                'type'        => 'color',
                'value'       => self::DEFAULT_ACCENT_COLOR,
                'label'       => esc_html__('Accent Color', 'wp-user-avatar'),
                'description' => esc_html__('Color of buttons, progress bars and highlights on course and lesson pages.', 'wp-user-avatar'),
            ],
            'lms_course_slug'  => [
                'type'        => 'text',
                'value'       => PostTypes::default_slugs()['course'],
                'label'       => esc_html__('Course URL Slug', 'wp-user-avatar'),
                'description' => sprintf(
                    esc_html__('Courses are available at %s and the course catalog at %s.', 'wp-user-avatar'),
                    '<code>' . esc_html(home_url(PostTypes::course_slug() . '/course-name/')) . '</code>',
                    '<code>' . esc_html(home_url(PostTypes::course_slug() . '/')) . '</code>'
                ),
            ],
            'lms_lesson_slug'  => [
                'type'        => 'text',
                'value'       => PostTypes::default_slugs()['lesson'],
                'label'       => esc_html__('Lesson URL Slug', 'wp-user-avatar'),
                'description' => sprintf(
                    esc_html__('Lessons are available at %s.', 'wp-user-avatar'),
                    '<code>' . esc_html(home_url(PostTypes::lesson_slug() . '/lesson-name/')) . '</code>'
                ),
            ],
            'lms_public_course_pages' => [
                'type'           => 'checkbox',
                'label'          => esc_html__('Public Course Pages', 'wp-user-avatar'),
                'checkbox_label' => esc_html__('Enable', 'wp-user-avatar'),
                'value'          => 'yes',
                'description'    => esc_html__('When Global Site Access is set to logged-in users only, still let visitors see course pages and the course catalog so they can enroll. Lessons stay protected.', 'wp-user-avatar'),
            ],
            'lms_disable'      => self::disable_field(),
        ];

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
