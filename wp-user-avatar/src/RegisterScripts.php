<?php

namespace ProfilePress\Core;

use ProfilePress\Core\Membership\CheckoutPlanGrid;
use ProfilePress\Core\Membership\Services\TaxService;

class RegisterScripts
{
    public function __construct()
    {
        add_action('wp_enqueue_scripts', [$this, 'public_css']);
        add_action('admin_enqueue_scripts', [$this, 'admin_css']);
        add_action('wp_enqueue_scripts', [$this, 'public_js']);
        add_action('admin_enqueue_scripts', [$this, 'admin_js'], 999999);
    }

    public static function asset_suffix()
    {
        return (defined('W3GUY_LOCAL') && W3GUY_LOCAL) || (defined('SCRIPT_DEBUG') && SCRIPT_DEBUG) ? '' : '.min';
    }

    /**
     * Whether ProfilePress's front end follows the active theme's styling: the theme.json colour and font presets,
     * and the public --ppress-* custom properties a theme or site CSS can set ("Theme colours" in frontend.css, and
     * --ppress-form-* for drag-and-drop forms).
     *
     * add_filter('ppress_follow_theme_styles', '__return_false'); turns all of it off, so checkout, My Account, the
     * paywall teaser, member directories, LMS courses and the pricing table look as they did before, on any theme.
     * Admin settings (member directory colours, the LMS accent colour) still apply.
     *
     * @return bool
     */
    public static function follow_theme_styles()
    {
        return (bool)apply_filters('ppress_follow_theme_styles', true);
    }

    /**
     * The class that gives a button the active block theme's button style (theme.json "elements.button"), for
     * buttons such as My Account's that ProfilePress leaves to the theme. Block themes only style buttons with this
     * class, so without it they show as plain browser buttons.
     *
     * Empty on classic themes, which style input[type=submit] themselves (WordPress's own .wp-element-button rules
     * would change their look, e.g. Twenty Twenty's font), and when the front end doesn't follow the theme
     * (follow_theme_styles()).
     *
     * @return string
     */
    public static function theme_button_class()
    {
        $class = self::follow_theme_styles() && function_exists('wp_is_block_theme') && wp_is_block_theme() ? 'wp-element-button' : '';

        return (string)apply_filters('ppress_theme_button_class', $class);
    }

    /**
     * When the front end doesn't follow the theme (follow_theme_styles()): resets the public --ppress-* properties on
     * ProfilePress's wrappers to their initial value, which makes every var() that reads them fall back to the colour
     * it has always used, whatever a theme sets on body. The private --_pp-t-* and --_l-t-* properties are built only
     * from these and from the --_pp-p-* presets, which aren't printed then either, so they are invalid too.
     *
     * The checkout form's own sizes and button colour are set again as they were, and the pricing table gets its
     * fixed colours back instead of the theme.json presets it reads directly.
     *
     * @return string
     */
    public static function theme_reset_css()
    {
        if (self::follow_theme_styles()) return '';

        $properties = ['accent', 'accent-contrast', 'text', 'text-muted', 'bg', 'surface', 'border', 'font'];

        $css = '.ppress-checkout__form,#profilepress-myaccount-wrapper,.profilepress-myaccount-orders-subs,.ppress-details-table,.ppress-paywall-message-wrap,.pp-member-directory,.ppress-default-profile,.ppress-lms{';
        foreach ($properties as $property) {
            $css .= sprintf('--ppress-%s:initial!important;', $property);
        }
        $css .= '}';

        // as checkout.css set them, so a theme's values on body don't reach the form.
        $css .= '.ppress-checkout__form *{--ppress-heading-fs:22px;--ppress-body-fs:16px;--ppress-btn-color:#2563eb}';

        $css .= '.ppress-plan-grid{--ppress-plans-accent:var(--ppress-btn-color,#2563eb)!important;--ppress-plans-accent-text:#fff!important;--ppress-plans-text:currentColor!important;--ppress-plans-card-bg:#fff!important;--ppress-plans-muted:#6b7280!important;--ppress-plans-selected-bg:#eff6ff!important;--ppress-plans-font:initial!important}';

        return $css;
    }

    /**
     * Global-styles presets ProfilePress's front-end CSS takes its default colours from ("Theme colours" in
     * frontend.css), keyed by role. Slugs follow the theme.json convention of Twenty Twenty-Three and later themes.
     *
     * @return array role => preset slug
     */
    public static function theme_presets()
    {
        $presets = apply_filters('ppress_theme_presets', [
            'accent' => 'primary',    // --wp--preset--color--primary
            'text'   => 'contrast',   // --wp--preset--color--contrast
            'bg'     => 'base',       // --wp--preset--color--base
            'font'   => 'body',       // --wp--preset--font-family--body
        ]);

        return is_array($presets) ? $presets : [];
    }

    /**
     * For themes with a theme.json: points the private --_pp-p-* properties at the theme's presets, and lets form
     * fields inherit the theme's font.
     *
     * Classic themes get nothing, so they keep ProfilePress's original look even when they register an editor
     * palette whose slugs mean something else (Twenty Twenty's "primary" is its text colour).
     *
     * @return string
     */
    public static function theme_preset_css()
    {
        if ( ! apply_filters('ppress_use_theme_presets', self::follow_theme_styles() && wp_theme_has_theme_json())) return '';

        $declarations = '';

        foreach (self::theme_presets() as $role => $slug) {

            if ( ! in_array($role, ['accent', 'text', 'bg', 'font'], true)) continue;

            $slug = _wp_to_kebab_case(sanitize_key((string)$slug));

            if ('' === $slug) continue;

            $type = 'font' === $role ? 'font-family' : 'color';

            $declarations .= sprintf('--_pp-p-%s:var(--wp--preset--%s--%s);', $role, $type, $slug);

            // text on the theme's accent, worked out here so browsers without relative colours get it too.
            if ('accent' === $role) {
                $on_accent = self::accent_contrast_color(self::theme_preset_color($slug));
                if ('' !== $on_accent) $declarations .= sprintf('--_pp-p-on-accent:%s;', $on_accent);
            }
        }

        $css = '' === $declarations ? '' : 'body{' . $declarations . '}';

        // fields and buttons take the theme's font rather than the browser's, unless the theme styles them itself.
        $css .= ':where(.ppress-checkout__form,#profilepress-myaccount-wrapper,.pp-member-directory) :where(input,select,textarea,button){font-family:inherit}';

        // the member directory's Search button sets no colour of its own, so it has the theme's button colours, or the
        // browser's grey where a block theme styles only .wp-element-button. With a theme accent it takes that instead.
        // Printed here rather than in frontend.css because a var() fallback can't mean "whatever the theme says".
        if (false !== strpos($declarations, '--_pp-p-accent:')) {
            $css .= '.pp-member-directory .ppressmd-member-directory-header .ppressmd-button{background-color:var(--_pp-t-accent);color:var(--_pp-t-on-accent,#fff)}';
        }

        return $css;
    }

    /**
     * @param string $slug
     *
     * @return string the value of a global-styles colour preset, as the --wp--preset--color--{slug} WordPress prints
     *                has it: a user's (site editor) colour beats the theme's, which beats WordPress's default.
     */
    public static function theme_preset_color($slug)
    {
        $palettes = function_exists('wp_get_global_settings') ? wp_get_global_settings(['color', 'palette']) : [];

        if ( ! is_array($palettes)) return '';

        foreach (['custom', 'theme', 'default'] as $origin) {
            foreach ((array)($palettes[$origin] ?? []) as $preset) {
                // CSS custom property names use the kebab-case slug.
                if (is_array($preset) && is_string($preset['slug'] ?? null) && _wp_to_kebab_case($preset['slug']) === $slug && is_string($preset['color'] ?? null)) {
                    return trim($preset['color']);
                }
            }
        }

        return '';
    }

    /**
     * Text colour for a background: black or white, whichever contrasts more with it (WCAG 2), so at least 4.58:1.
     * The pricing table's rule, CheckoutPlanGrid::text_color_on(), shared so the two always agree; the relative-colour
     * fallbacks in frontend.css and lms.css use the same cut-off.
     *
     * @param string $color
     *
     * @return string #000, #fff, or an empty string when $color isn't a hex colour (CSS then works it out where it can).
     */
    public static function accent_contrast_color($color)
    {
        return CheckoutPlanGrid::text_color_on($color);
    }

    function admin_css()
    {
        wp_enqueue_style('ppress-select2', PPRESS_ASSETS_URL . '/select2/select2.min.css', [], PPRESS_VERSION_NUMBER);
        wp_enqueue_style('ppress-flatpickr', PPRESS_ASSETS_URL . '/flatpickr/flatpickr.min.css', false, PPRESS_VERSION_NUMBER);

        wp_enqueue_style('wp-color-picker');

        wp_enqueue_style('ppress-admin', PPRESS_ASSETS_URL . '/css/admin.min.css', [], PPRESS_VERSION_NUMBER);

        // only load in profilepress settings pages.
        if ( ! ppress_is_admin_page()) return;

        wp_enqueue_style('ppress-hint-tooltip', PPRESS_ASSETS_URL . "/css/hint.min.css", false, PPRESS_VERSION_NUMBER);

        wp_enqueue_style('ppress-form-builder-styles', PPRESS_ASSETS_URL . '/css/form-builder.css', [], PPRESS_VERSION_NUMBER);

        wp_enqueue_style('ppress-jbox', PPRESS_ASSETS_URL . '/jbox/jBox.all.min.css', [], PPRESS_VERSION_NUMBER);
    }

    function public_css()
    {
        $suffix = self::asset_suffix();
        wp_enqueue_style('ppress-frontend', PPRESS_ASSETS_URL . "/css/frontend{$suffix}.css", false, PPRESS_VERSION_NUMBER);
        $theme_preset_css = self::theme_preset_css();
        if ('' !== $theme_preset_css) wp_add_inline_style('ppress-frontend', $theme_preset_css);
        $theme_reset_css = self::theme_reset_css();
        if ('' !== $theme_reset_css) wp_add_inline_style('ppress-frontend', $theme_reset_css);
        wp_enqueue_style('ppress-flatpickr', PPRESS_ASSETS_URL . '/flatpickr/flatpickr.min.css', false, PPRESS_VERSION_NUMBER);
        wp_enqueue_style('ppress-select2', PPRESS_ASSETS_URL . '/select2/select2.min.css');
    }

    private function is_tax_enabled_in_checkout()
    {
        if (TaxService::init()->is_tax_enabled()) {
            if (
                TaxService::init()->is_eu_vat_enabled() ||
                ! empty(TaxService::init()->get_tax_rates()) ||
                ! empty(TaxService::init()->get_fallback_tax_rate())
            ) {
                return true;
            }
        }

        return false;
    }

    function public_js()
    {
        $suffix = self::asset_suffix();

        $is_ajax_mode_disabled = ppress_get_setting('disable_ajax_mode') == 'yes' ? 'true' : 'false';

        wp_enqueue_script('jquery');

        // Form previews are an admin-only feature (see FormPreviewHandler), so the query arg alone must not
        // be able to pull scripts onto arbitrary front-end pages.
        $is_form_preview = isset($_GET['pp_preview_form'], $_GET['type']) && current_user_can('manage_options');

        if ($is_form_preview ||
            ppress_post_content_has_shortcode('profilepress-registration') ||
            ppress_post_content_has_shortcode('profilepress-password-reset') ||
            ppress_post_content_has_shortcode('profilepress-edit-profile') ||
            ppress_post_content_has_shortcode('profilepress-my-account')
        ) {
            wp_enqueue_script('password-strength-meter');

            // wp automatically localize pwsL10n object on the frontend for usage if password strength meter is enqueued.
            wp_localize_script('password-strength-meter', 'myacPwsL10n', [
                'disable_enforcement' => apply_filters('ppress_myac_password_meter_enforce_disable', 'false')
            ]);
        }

        wp_enqueue_script('ppress-flatpickr', PPRESS_ASSETS_URL . '/flatpickr/flatpickr.min.js', array('jquery'), PPRESS_VERSION_NUMBER);

        wp_enqueue_script('ppress-select2', PPRESS_ASSETS_URL . '/select2/select2.min.js', array('jquery'), PPRESS_VERSION_NUMBER);

        $frontend_dependencies = ['jquery', 'ppress-flatpickr', 'ppress-select2'];
        if (ppress_is_my_account_page()) {
            $frontend_dependencies[] = 'wp-util';
        }

        $frontend_dependencies = apply_filters('ppress_public_js_dependencies', $frontend_dependencies);

        wp_enqueue_script('ppress-frontend-script', PPRESS_ASSETS_URL . "/js/frontend.min.js", $frontend_dependencies, PPRESS_VERSION_NUMBER, true);

        wp_localize_script('ppress-frontend-script', 'pp_ajax_form', [
            'ajaxurl'                        => admin_url('admin-ajax.php'),
            'confirm_delete'                 => esc_html__('Are you sure?', 'wp-user-avatar'),
            'deleting_text'                  => esc_html__('Deleting...', 'wp-user-avatar'),
            'deleting_error'                 => esc_html__('An error occurred. Please try again.', 'wp-user-avatar'),
            'nonce'                          => wp_create_nonce('ppress-frontend-nonce'),
            'disable_ajax_form'              => apply_filters('ppress_disable_ajax_form', (string)$is_ajax_mode_disabled),
            'is_checkout'                    => ppress_is_checkout() ? '1' : '0',
            'is_checkout_tax_enabled'        => $this->is_tax_enabled_in_checkout() ? '1' : '0',
            'is_checkout_autoscroll_enabled' => apply_filters('ppress_is_checkout_autoscroll_enabled', 'true'),
            'is_user_logged_in'              => is_user_logged_in() ? '1' : '0',
            // a non-AJAX sign-in on this page that now asks for the member's 2FA code.
            'twofa_step'                     => \ProfilePress\Core\ShortcodeParser\FormProcessor::login_2fa_step_for_page()
        ]);

        $is_member_directory_preview = $is_form_preview && \ProfilePress\Core\Classes\FormRepository::MEMBERS_DIRECTORY_TYPE === strtolower(sanitize_text_field(wp_unslash($_GET['type'])));

        if ($is_member_directory_preview || ppress_post_content_has_shortcode('profilepress-member-directory')) {

            wp_enqueue_script(
                'ppress-member-directory',
                PPRESS_ASSETS_URL . "/js/member-directory{$suffix}.js",
                [
                    'jquery',
                    'jquery-masonry',
                    'ppress-select2',
                    'ppress-flatpickr'
                ],
                PPRESS_VERSION_NUMBER,
                true
            );
        }

        do_action('ppress_enqueue_public_js');
    }

    function admin_js($hook)
    {
        global $pagenow, $ppress_customer_page;

        wp_enqueue_script('jquery');
        wp_enqueue_script('backbone');
        wp_enqueue_script('underscore');
        wp_enqueue_script('jquery-ui-core');
        wp_enqueue_script('jquery-ui-sortable');
        wp_enqueue_script('jquery-ui-draggable');
        wp_enqueue_script('wp-util');

        wp_enqueue_script('ppress-flatpickr', PPRESS_ASSETS_URL . '/flatpickr/flatpickr.min.js', array('jquery'), PPRESS_VERSION_NUMBER);

        if (in_array($pagenow, ['user-edit.php', 'profile.php']) || ppress_is_admin_page()) {
            wp_enqueue_script('ppress-select2', PPRESS_ASSETS_URL . '/select2/select2.min.js', array('jquery'), PPRESS_VERSION_NUMBER);
        }

        if ( ! ppress_is_admin_page()) return;

        wp_enqueue_script('postbox');

        if ($ppress_customer_page == $hook) {
            // Load the password show/hide feature and strength meter.
            wp_enqueue_script('user-profile');
        }

        wp_enqueue_script('ppress-chartjs', PPRESS_ASSETS_URL . '/js/admin/chart.min.js', array('jquery'), PPRESS_VERSION_NUMBER);
        wp_enqueue_script('ppress-reports', PPRESS_ASSETS_URL . '/js/admin/reports.js', ['jquery', 'ppress-chartjs'], PPRESS_VERSION_NUMBER);

        wp_enqueue_media();

        wp_enqueue_script('ppress-jbox', PPRESS_ASSETS_URL . '/jbox/jBox.all.min.js', array('jquery'), PPRESS_VERSION_NUMBER);
        wp_enqueue_script('ppress-jbox-init', PPRESS_ASSETS_URL . '/jbox/init.js', array('ppress-jbox'), PPRESS_VERSION_NUMBER);

        wp_enqueue_script('ppress-clipboardjs', PPRESS_ASSETS_URL . '/js/clipboard.min.js', [], PPRESS_VERSION_NUMBER);

        wp_enqueue_script('ppress-admin-scripts', PPRESS_ASSETS_URL . '/js/admin.js', ['jquery', 'jquery-ui-sortable'], PPRESS_VERSION_NUMBER);

        wp_localize_script('ppress-admin-scripts', 'ppress_admin_globals', [
            'nonce' => wp_create_nonce('ppress-admin-nonce')
        ]);

        if (ppressGET_var('section') == 'checkout-fields') {
            wp_enqueue_script('ppress-checkout-field-manager', PPRESS_ASSETS_URL . '/js/checkout-fields-manager.js', [], PPRESS_VERSION_NUMBER);
        }

        if (ppressGET_var('page') == PPRESS_MEMBERSHIP_PLANS_SETTINGS_SLUG) {
            wp_enqueue_script(
                'ppress-digital-files-chooser',
                PPRESS_ASSETS_URL . '/js/admin/digital-files-chooser.js',
                ['wp-util', 'jquery-ui-sortable'],
                PPRESS_VERSION_NUMBER
            );
        }

        wp_enqueue_script('ppress-create-form', PPRESS_ASSETS_URL . '/js/create-form.js', array('jquery'), PPRESS_VERSION_NUMBER);
        wp_enqueue_script('ppress-content-control', PPRESS_ASSETS_URL . '/js/content-control.js', array('jquery'), PPRESS_VERSION_NUMBER);
        wp_enqueue_script(
            'ppress-form-builder',
            PPRESS_ASSETS_URL . '/js/builder/app.min.js',
            [
                'jquery',
                'backbone',
                'wp-util',
                'jquery-ui-draggable',
                'jquery-ui-core',
                'jquery-ui-sortable',
                'wp-color-picker'
            ],
            PPRESS_VERSION_NUMBER
        );

        wp_localize_script('ppress-form-builder', 'pp_form_builder', [
            'confirm_delete' => apply_filters('ppress_confirm_delete_message', esc_html__('Are you sure?', 'wp-user-avatar'))
        ]);

        wp_enqueue_script('ppress-jquery-blockui', PPRESS_ASSETS_URL . '/js/jquery.blockUI.js', array('jquery'), PPRESS_VERSION_NUMBER);

        /** @see https://make.wordpress.org/core/2017/10/22/code-editing-improvements-in-wordpress-4-9/ */
        // ensures even if user disable syntax highlight, it still works.
        add_filter('get_user_metadata', function ($val, $object_id, $meta_key) {
            if ($meta_key == 'syntax_highlighting') return true;

            return $val;

        }, 10, 3);

        $settings = wp_enqueue_code_editor([
            'type'       => 'text/html',
            'codemirror' => ['lint' => false]
        ]);

        wp_localize_script('code-editor', 'ppressCodeEditor', ['settings' => $settings]);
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
