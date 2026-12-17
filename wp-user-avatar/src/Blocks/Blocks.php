<?php

namespace ProfilePress\Core\Blocks;

use ProfilePress\Core\Classes\FormRepository as FR;
use ProfilePress\Core\Membership\CheckoutPlanGrid;
use ProfilePress\Core\RegisterScripts;
use ProfilePress\Core\Widgets\TabbedWidget;
use ProfilePress\Core\Widgets\UserPanel;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Blocks for ProfilePress forms, widgets and the pricing table, registered in PHP only (WordPress 7.0+
 * "autoRegister"). WordPress builds the editor side: a server-rendered preview and a Settings panel made from the block
 * attributes. Older WordPress versions register the blocks on the server but don't show them in the editor.
 *
 * Form blocks pick a form from a dropdown. A dropdown only shows its stored values, so each value is the form name with
 * its ID ("Default Login (#1)") and the ID is what the block uses. Renaming a form doesn't break the blocks using it.
 */
class Blocks
{
    const CATEGORY = 'profilepress';

    /** @var bool whether a block-renderer request for one of these blocks is being handled, i.e. the editor preview. */
    private static $is_editor_preview = false;

    /** The form blocks: block name => form type, shortcode and the extra settings the shortcode supports. */
    const FORM_BLOCKS = [
        'profilepress/login-form'          => ['type' => FR::LOGIN_TYPE, 'shortcode' => 'profilepress-login', 'redirect' => true, 'logged_out_only' => true],
        'profilepress/registration-form'   => ['type' => FR::REGISTRATION_TYPE, 'shortcode' => 'profilepress-registration', 'redirect' => true, 'logged_out_only' => true],
        'profilepress/password-reset-form' => ['type' => FR::PASSWORD_RESET_TYPE, 'shortcode' => 'profilepress-password-reset', 'redirect' => false, 'logged_out_only' => true],
        'profilepress/edit-profile-form'   => ['type' => FR::EDIT_PROFILE_TYPE, 'shortcode' => 'profilepress-edit-profile', 'redirect' => true, 'logged_out_only' => false],
        'profilepress/melange-form'        => ['type' => FR::MELANGE_TYPE, 'shortcode' => 'profilepress-melange', 'redirect' => true, 'logged_out_only' => true],
        'profilepress/member-directory'    => ['type' => FR::MEMBERS_DIRECTORY_TYPE, 'shortcode' => 'profilepress-member-directory', 'redirect' => false, 'logged_out_only' => false],
    ];

    /** The Pricing Table's layout choices. "default" follows the Plans Layout setting, as the shortcode does. */
    const PLANS_LAYOUTS = ['default', CheckoutPlanGrid::LAYOUT_GRID, CheckoutPlanGrid::LAYOUT_LIST];

    public static function init()
    {
        add_action('init', [__CLASS__, 'register']);
        add_filter('block_categories_all', [__CLASS__, 'category']);
        add_action('enqueue_block_assets', [__CLASS__, 'editor_styles']);

        // the editor reads block definitions on admin pages and from the block-types REST endpoint.
        add_action('admin_init', [__CLASS__, 'add_form_choices']);
        add_filter('rest_pre_dispatch', [__CLASS__, 'add_form_choices_for_block_types_endpoint'], 10, 3);
        add_filter('rest_request_before_callbacks', [__CLASS__, 'detect_editor_preview'], 10, 3);
        add_filter('rest_request_after_callbacks', [__CLASS__, 'refresh_form_choices_in_rest_response'], 10, 3);
    }

    /**
     * Styles the form previews in the editor canvas like the front end.
     */
    public static function editor_styles()
    {
        if ( ! is_admin()) return;

        $suffix = RegisterScripts::asset_suffix();

        wp_enqueue_style('ppress-frontend', PPRESS_ASSETS_URL . "/css/frontend{$suffix}.css", false, PPRESS_VERSION_NUMBER);

        // the preview's Monthly/Yearly toggle is rendered over REST, so the template never enqueues its script here.
        CheckoutPlanGrid::enqueue_toggle_script();
    }

    public static function category($categories)
    {
        array_unshift($categories, [
            'slug'  => self::CATEGORY,
            'title' => __('ProfilePress', 'wp-user-avatar'),
            'icon'  => null,
        ]);

        return $categories;
    }

    private static function form_block_details()
    {
        return [
            'profilepress/login-form'          => [__('Login Form', 'wp-user-avatar'), __('A ProfilePress login form.', 'wp-user-avatar'), 'unlock'],
            'profilepress/registration-form'   => [__('Registration Form', 'wp-user-avatar'), __('A ProfilePress registration form.', 'wp-user-avatar'), 'id-alt'],
            'profilepress/password-reset-form' => [__('Password Reset Form', 'wp-user-avatar'), __('A ProfilePress password reset form.', 'wp-user-avatar'), 'shield'],
            'profilepress/edit-profile-form'   => [__('Edit Profile Form', 'wp-user-avatar'), __('A ProfilePress form for members to edit their profile.', 'wp-user-avatar'), 'edit'],
            'profilepress/melange-form'        => [__('Melange Form', 'wp-user-avatar'), __('A ProfilePress melange form: login, registration, password reset and edit profile in one.', 'wp-user-avatar'), 'forms'],
            'profilepress/member-directory'    => [__('Member Directory', 'wp-user-avatar'), __('A ProfilePress member directory.', 'wp-user-avatar'), 'groups'],
        ];
    }

    public static function register()
    {
        if ( ! function_exists('register_block_type')) return;

        $details = self::form_block_details();

        foreach (self::FORM_BLOCKS as $name => $config) {

            $attributes = [
                'form' => [
                    'type'    => 'string',
                    'label'   => __('Form', 'wp-user-avatar'),
                    'default' => self::no_form_choice(),
                ],
            ];

            if ($config['redirect']) {
                $attributes['redirect'] = [
                    'type'    => 'string',
                    'label'   => __('Redirect URL (optional)', 'wp-user-avatar'),
                    'default' => '',
                ];
            }

            self::register_block($name, $details[$name][0], $details[$name][1], $details[$name][2], $attributes, function ($attributes) use ($name) {
                return self::render_form_block($name, $attributes);
            });
        }

        self::register_block(
            'profilepress/my-account',
            __('My Account', 'wp-user-avatar'),
            __('The ProfilePress My Account area: profile, password, orders, subscriptions and downloads.', 'wp-user-avatar'),
            'dashboard',
            [],
            [__CLASS__, 'render_my_account']
        );

        self::register_block(
            'profilepress/tabbed-login',
            __('Tabbed Login', 'wp-user-avatar'),
            __('Login, registration and lost password forms in tabs, for logged-out visitors.', 'wp-user-avatar'),
            'index-card',
            [
                'title'            => ['type' => 'string', 'label' => __('Title', 'wp-user-avatar'), 'default' => __('Login / Sign up', 'wp-user-avatar')],
                'loginText'        => ['type' => 'string', 'label' => __('Login heading', 'wp-user-avatar'), 'default' => __('Have an account?', 'wp-user-avatar')],
                'registerText'     => ['type' => 'string', 'label' => __('Registration heading', 'wp-user-avatar'), 'default' => __('Don\'t have an account?', 'wp-user-avatar')],
                'lostPasswordText' => ['type' => 'string', 'label' => __('Lost password heading', 'wp-user-avatar'), 'default' => __('Forgot Password?', 'wp-user-avatar')],
            ],
            [__CLASS__, 'render_tabbed_login']
        );

        self::register_block(
            'profilepress/user-panel',
            __('User Panel', 'wp-user-avatar'),
            __('The logged-in member\'s avatar with edit profile and log out links.', 'wp-user-avatar'),
            'id',
            [
                'showAvatar'       => ['type' => 'boolean', 'label' => __('Show avatar', 'wp-user-avatar'), 'default' => true],
                'editProfileLabel' => ['type' => 'string', 'label' => __('Edit profile label', 'wp-user-avatar'), 'default' => __('Edit your Profile', 'wp-user-avatar')],
                'logoutLabel'      => ['type' => 'string', 'label' => __('Log out label', 'wp-user-avatar'), 'default' => __('Log Out', 'wp-user-avatar')],
            ],
            [__CLASS__, 'render_user_panel']
        );

        self::register_block(
            'profilepress/pricing-table',
            __('Pricing Table', 'wp-user-avatar'),
            __('Membership plans with their prices and a button to sign up, like the [profilepress-plans] shortcode.', 'wp-user-avatar'),
            'money-alt',
            [
                'group'      => ['type' => 'string', 'label' => __('Plan group (optional)', 'wp-user-avatar'), 'default' => self::no_group_choice()],
                'plans'      => ['type' => 'string', 'label' => __('Plan IDs, in order (optional, e.g. 8,3,1)', 'wp-user-avatar'), 'default' => ''],
                'layout'     => ['type' => 'string', 'label' => __('Layout', 'wp-user-avatar'), 'enum' => self::PLANS_LAYOUTS, 'default' => 'default'],
                'columns'    => ['type' => 'integer', 'label' => __('Cards per row (1-4, 0 fits as many as there is room for)', 'wp-user-avatar'), 'default' => 0],
                'heading'    => ['type' => 'boolean', 'label' => __('Show the "Choose a plan" heading', 'wp-user-avatar'), 'default' => false],
                'featured'   => ['type' => 'string', 'label' => __('Featured plan (optional, instead of the plans set to "Highlight this plan")', 'wp-user-avatar'), 'default' => self::default_featured_choice()],
                'buttonText' => ['type' => 'string', 'label' => __('Button text (optional, e.g. Join now)', 'wp-user-avatar'), 'default' => ''],
                'toggle'     => ['type' => 'boolean', 'label' => __('Add a Monthly/Yearly toggle when there are monthly and yearly plans', 'wp-user-avatar'), 'default' => false],
            ],
            [__CLASS__, 'render_pricing_table'],
            [
                // the cards keep their own background (--ppress-plans-card-bg); these apply around and inside them.
                'color'      => ['background' => true, 'text' => true, 'gradients' => true],
                'typography' => ['__experimentalFontFamily' => true, '__experimentalLetterSpacing' => true, '__experimentalTextTransform' => true],
            ],
            ['pricing', 'plans', 'membership', 'subscription']
        );
    }

    /**
     * @param array $supports block supports added to the ones every block has.
     * @param string[] $keywords inserter search terms besides "profilepress".
     */
    private static function register_block($name, $title, $description, $icon, $attributes, $render_callback, $supports = [], $keywords = [])
    {
        if (\WP_Block_Type_Registry::get_instance()->is_registered($name)) return;

        register_block_type($name, [
            'api_version'     => 3,
            'title'           => $title,
            'description'     => $description,
            'category'        => self::CATEGORY,
            'icon'            => $icon,
            'keywords'        => array_merge(['profilepress'], $keywords),
            'attributes'      => $attributes,
            'supports'        => array_merge([
                'autoRegister' => true,
                'html'         => false,
                'align'        => ['wide', 'full'],
                'spacing'      => ['margin' => true, 'padding' => true],
            ], $supports),
            'render_callback' => $render_callback,
        ]);
    }

    /**
     * The dropdown choice for a form, e.g. "Default Login (#1)".
     *
     * @param int $form_id
     * @param string $name
     *
     * @return string
     */
    public static function form_choice($form_id, $name)
    {
        return sprintf('%s (#%d)', $name, $form_id);
    }

    /**
     * The form ID in a dropdown choice, or 0.
     *
     * @param string $choice
     *
     * @return int
     */
    public static function form_id_from_choice($choice)
    {
        if (is_numeric($choice)) return absint($choice);

        return is_string($choice) && preg_match('/\(#(\d+)\)\s*$/', $choice, $matches) ? absint($matches[1]) : 0;
    }

    /**
     * The dropdown's first choice, for no form. Picking it stores no form ID, so it works in any language.
     *
     * @return string
     */
    public static function no_form_choice()
    {
        return __('— Select a form —', 'wp-user-avatar');
    }

    /**
     * The dropdown's first choice for the Pricing Table's plan group, for no group.
     *
     * @return string
     */
    public static function no_group_choice()
    {
        return __('— None —', 'wp-user-avatar');
    }

    /**
     * The dropdown's first choice for the Pricing Table's featured plan: keeps the plans' own "Highlight this plan" setting.
     *
     * @return string
     */
    public static function default_featured_choice()
    {
        return __('— Plans set to "Highlight this plan" —', 'wp-user-avatar');
    }

    /**
     * The dropdown choice for the Pricing Table's featured plan that turns the highlight off.
     *
     * @return string
     */
    public static function no_featured_choice()
    {
        return __('— No plan highlighted —', 'wp-user-avatar');
    }

    /**
     * The Pricing Table's plan group choices: a "none" choice, then each group.
     *
     * @return string[]
     */
    public static function group_choices()
    {
        $choices = [self::no_group_choice()];

        foreach ((array)\ProfilePress\Core\Membership\Repositories\GroupRepository::init()->retrieveAll() as $group) {
            $choices[] = self::form_choice($group->get_id(), wp_strip_all_tags($group->get_name()));
        }

        return $choices;
    }

    /**
     * The Pricing Table's featured plan choices: the default, a "none" choice, then each active plan.
     *
     * @return string[]
     */
    public static function featured_choices()
    {
        $choices = [self::default_featured_choice(), self::no_featured_choice()];

        foreach ((array)CheckoutPlanGrid::plans(CheckoutPlanGrid::SHOW_ALL) as $plan) {
            $choices[] = self::form_choice($plan->get_id(), wp_strip_all_tags($plan->get_name()));
        }

        return $choices;
    }

    /**
     * The dropdown choices for a form type: a "select a form" choice, then each form.
     *
     * @param string $form_type
     *
     * @return string[]
     */
    public static function form_choices($form_type)
    {
        // one query for every type, as a page of posts can have many form blocks.
        $forms_by_type = ppress_cache_transform('ppress_blocks_forms_by_type', function () {
            $forms_by_type = [];

            foreach ((array)FR::get_forms() as $form) {
                $forms_by_type[$form['form_type']][] = $form;
            }

            return $forms_by_type;
        });

        $choices = [self::no_form_choice()];

        foreach ($forms_by_type[$form_type] ?? [] as $form) {
            $choices[] = self::form_choice($form['form_id'], wp_strip_all_tags($form['name']));
        }

        return $choices;
    }

    /**
     * Turns the form attribute into a dropdown of the site's forms.
     *
     * This is only done for the editor. Values are checked against a dropdown's choices when blocks render, so with the
     * choices on the front end a renamed form would no longer match and its blocks would render empty.
     */
    public static function add_form_choices()
    {
        // admin-ajax.php runs admin_init too, and themes use it to load content for visitors.
        if (wp_doing_ajax()) return;

        $registry = \WP_Block_Type_Registry::get_instance();

        foreach (self::FORM_BLOCKS as $name => $config) {

            $block = $registry->get_registered($name);

            if ( ! $block || ! isset($block->attributes['form'])) continue;

            $block->attributes['form']['enum'] = self::form_choices($config['type']);
        }

        $pricing_table = $registry->get_registered('profilepress/pricing-table');

        if ($pricing_table) {
            $pricing_table->attributes['group']['enum']    = self::group_choices();
            $pricing_table->attributes['featured']['enum'] = self::featured_choices();
        }
    }

    /**
     * @param mixed $result
     * @param \WP_REST_Server $server
     * @param \WP_REST_Request $request
     *
     * @return mixed
     */
    public static function add_form_choices_for_block_types_endpoint($result, $server, $request)
    {
        if (strpos($request->get_route(), '/wp/v2/block-types') === 0) {
            self::add_form_choices();
        }

        return $result;
    }

    /**
     * Updates form blocks whose form was renamed so they show the form's current name, e.g. "Old Name (#3)" becomes
     * "New Name (#3)".
     *
     * The editor drops a value that isn't one of the dropdown's choices, so without this, saving a post after renaming
     * a form would clear the form from its blocks.
     *
     * @param string $content
     *
     * @return string
     */
    public static function refresh_form_choices($content)
    {
        if ( ! is_string($content) || strpos($content, '<!-- wp:profilepress/') === false) return $content;

        $content = self::refresh_pricing_table_choices($content);

        $blocks = implode('|', array_map(function ($name) {
            return preg_quote(substr($name, strlen('profilepress/')), '/');
        }, array_keys(self::FORM_BLOCKS)));

        $choices = [];

        return preg_replace_callback(
            '/<!-- wp:profilepress\/(' . $blocks . ') (\{.*?\}) (\/)?-->/s',
            function ($match) use (&$choices) {

                $attributes = json_decode($match[2], true);

                if ( ! is_array($attributes) || empty($attributes['form']) || ! is_string($attributes['form'])) return $match[0];

                $form_id = self::form_id_from_choice($attributes['form']);

                if ( ! $form_id) return $match[0];

                $type = self::FORM_BLOCKS['profilepress/' . $match[1]]['type'];

                if ( ! isset($choices[$type])) $choices[$type] = self::form_choices($type);

                foreach ($choices[$type] as $choice) {

                    if (self::form_id_from_choice($choice) !== $form_id) continue;

                    if ($choice === $attributes['form']) return $match[0];

                    $attributes['form'] = $choice;

                    return sprintf('<!-- wp:profilepress/%s %s %s-->', $match[1], serialize_block_attributes($attributes), $match[3] ?? '');
                }

                return $match[0];
            },
            $content
        );
    }

    /**
     * The Pricing Table's group and featured plan, refreshed like the form blocks: a renamed group or plan shows its
     * current name.
     *
     * @param string $content
     *
     * @return string
     */
    private static function refresh_pricing_table_choices($content)
    {
        if (strpos($content, '<!-- wp:profilepress/pricing-table ') === false) return $content;

        $choices = [
            'group'    => self::group_choices(),
            'featured' => self::featured_choices(),
        ];

        return preg_replace_callback(
            '/<!-- wp:profilepress\/pricing-table (\{.*?\}) (\/)?-->/s',
            function ($match) use ($choices) {

                $attributes = json_decode($match[1], true);

                if ( ! is_array($attributes)) return $match[0];

                $changed = false;

                foreach ($choices as $name => $name_choices) {
                    if ( ! isset($attributes[$name])) continue;

                    $refreshed = self::refreshed_choice($attributes[$name], $name_choices);

                    if ($refreshed === $attributes[$name]) continue;

                    $attributes[$name] = $refreshed;
                    $changed           = true;
                }

                if ( ! $changed) return $match[0];

                return sprintf('<!-- wp:profilepress/pricing-table %s %s-->', serialize_block_attributes($attributes), $match[2] ?? '');
            },
            $content
        );
    }

    /**
     * The choice a saved value now matches: itself if it's a choice, else the choice with the same ID. Other values are
     * left as they are.
     *
     * @param mixed $value
     * @param string[] $choices
     *
     * @return mixed
     */
    private static function refreshed_choice($value, $choices)
    {
        if ( ! is_string($value) || in_array($value, $choices, true)) return $value;

        $id = self::form_id_from_choice($value);

        if ( ! $id) return $value;

        foreach ($choices as $choice) {
            if (self::form_id_from_choice($choice) === $id) return $choice;
        }

        return $value;
    }

    /**
     * The shortcode's featured attribute for the Pricing Table's featured value: the "no plan highlighted" choice turns
     * the highlight off, a plan's choice or ID highlights that plan, and anything else keeps the plans' own setting.
     *
     * @param mixed $featured
     *
     * @return string
     */
    private static function featured_plan_att($featured)
    {
        if ($featured === self::no_featured_choice()) return 'none';

        $id = self::form_id_from_choice($featured);

        return $id ? (string)$id : '';
    }

    /**
     * Applies refresh_form_choices() to content the editor loads: posts, pages, templates, patterns and block widgets.
     *
     * @param \WP_REST_Response|mixed $response
     * @param array $handler
     * @param \WP_REST_Request $request
     *
     * @return mixed
     */
    public static function refresh_form_choices_in_rest_response($response, $handler, $request)
    {
        self::$is_editor_preview = false;

        if ( ! $response instanceof \WP_REST_Response) return $response;

        $data = $response->get_data();

        if ( ! is_array($data)) return $response;

        $refresh = function ($item) {
            if ( ! is_array($item)) return $item;

            // posts, pages, templates and patterns. The raw content is only returned in the edit context.
            // Each level is checked to be an array: other endpoints can return objects here, which can't be read as arrays.
            if (isset($item['content']) && is_array($item['content']) && isset($item['content']['raw']) && is_string($item['content']['raw'])) {
                $item['content']['raw'] = self::refresh_form_choices($item['content']['raw']);
            }

            // block widgets, in the widgets editor and the customizer. A widget with an empty instance has a stdClass
            // as its raw instance.
            if (
                isset($item['instance']) && is_array($item['instance']) &&
                isset($item['instance']['raw']) && is_array($item['instance']['raw']) &&
                isset($item['instance']['raw']['content']) && is_string($item['instance']['raw']['content'])
            ) {
                $item['instance']['raw']['content'] = self::refresh_form_choices($item['instance']['raw']['content']);
            }

            return $item;
        };

        // a single item, or a collection of them.
        $data = isset($data['content']) || isset($data['instance']) ? $refresh($data) : (wp_is_numeric_array($data) ? array_map($refresh, $data) : $data);

        $response->set_data($data);

        return $response;
    }

    /**
     * @param mixed $response
     * @param array $handler
     * @param \WP_REST_Request $request
     *
     * @return mixed
     */
    public static function detect_editor_preview($response, $handler, $request)
    {
        self::$is_editor_preview = strpos($request->get_route(), '/wp/v2/block-renderer/profilepress/') === 0;

        return $response;
    }

    /**
     * Whether the block is being rendered for the editor preview.
     */
    private static function is_editor_preview()
    {
        return self::$is_editor_preview;
    }

    /**
     * A note shown in the editor preview only.
     *
     * @param string $message
     *
     * @return string
     */
    private static function editor_notice($message)
    {
        if ( ! self::is_editor_preview()) return '';

        return self::wrap(self::note($message));
    }

    /**
     * @param string $message
     *
     * @return string
     */
    private static function note($message)
    {
        return sprintf('<p style="padding:12px 16px;border:1px dashed currentColor;margin:0 0 16px">%s</p>', esc_html($message));
    }

    private static function wrap($html)
    {
        if ( ! is_string($html) || trim($html) === '') return '';

        return sprintf('<div %s>%s</div>', get_block_wrapper_attributes(), self::neutralize_shortcodes($html));
    }

    /**
     * Block output is fully rendered, but do_blocks runs at the_content priority 9 and core's do_shortcode at 11
     * then parses it again, so a request value echoed into a field (e.g. a refilled input) would run as a shortcode.
     * Encodes the opening bracket of every registered shortcode left in the HTML. Only registered tags are touched,
     * so CSS selectors like input[type="text"] in inline styles are left alone.
     *
     * @param string $html
     *
     * @return string
     */
    private static function neutralize_shortcodes($html)
    {
        if (strpos($html, '[') === false) return $html;

        $pattern = '/' . get_shortcode_regex() . '/';

        // loop: encoding an enclosing shortcode leaves the ones nested in its content to match on the next pass.
        // each pass removes at least one "[", so this ends.
        while (preg_match($pattern, $html)) {
            $html = preg_replace_callback($pattern, function ($m) {
                return '&#x5B;' . substr($m[0], 1);
            }, $html);
        }

        return $html;
    }

    /**
     * Runs a shortcode's handler with the given attributes. Calling it directly, rather than building a shortcode
     * string, keeps values like the redirect URL from being read as shortcode syntax.
     *
     * @param string $tag
     * @param array $atts
     *
     * @return string
     */
    private static function run_shortcode($tag, $atts)
    {
        global $shortcode_tags;

        if (empty($shortcode_tags[$tag]) || ! is_callable($shortcode_tags[$tag])) return '';

        return (string)call_user_func($shortcode_tags[$tag], $atts, '', $tag);
    }

    /**
     * @param string $name
     * @param array $attributes
     *
     * @return string
     */
    public static function render_form_block($name, $attributes)
    {
        $config = self::FORM_BLOCKS[$name] ?? null;

        if ( ! $config) return '';

        $form_id = self::form_id_from_choice($attributes['form'] ?? '');

        if ( ! $form_id || ! FR::get_name($form_id, $config['type'])) {
            return self::editor_notice(__('Select a form in the block settings.', 'wp-user-avatar'));
        }

        $is_preview = self::is_editor_preview();

        $atts = ['id' => $form_id];

        if ( ! empty($attributes['redirect'])) {
            $atts['redirect'] = esc_url_raw($attributes['redirect']);
        }

        // forms for logged-out visitors show a "you are logged in" message to the editor; preview what visitors see.
        $html = $is_preview && $config['logged_out_only'] ?
            self::as_logged_out_visitor(function () use ($config, $atts) {
                return self::run_shortcode($config['shortcode'], $atts);
            }) :
            self::run_shortcode($config['shortcode'], $atts);

        return self::wrap($html);
    }

    /**
     * Runs the callback as a logged-out visitor, for editor previews.
     *
     * @param callable $callback
     *
     * @return string
     */
    private static function as_logged_out_visitor($callback)
    {
        $user_id = get_current_user_id();

        wp_set_current_user(0);

        try {
            return (string)$callback();
        } finally {
            wp_set_current_user($user_id);
        }
    }

    public static function render_my_account()
    {
        if (self::is_editor_preview()) {
            return self::editor_notice(__('The My Account area shows here.', 'wp-user-avatar'));
        }

        return self::wrap(self::run_shortcode('profilepress-my-account', []));
    }

    private static function widget_args()
    {
        return [
            'before_widget' => '',
            'after_widget'  => '',
            'before_title'  => '<h2 class="widget-title">',
            'after_title'   => '</h2>',
        ];
    }

    /**
     * @param string $widget_class
     * @param array $instance
     *
     * @return string
     */
    private static function render_widget($widget_class, $instance)
    {
        global $wp_widget_factory;

        // the registered widget handles the form submissions, so the_widget() must use it rather than a new one.
        if ( ! $wp_widget_factory || ! isset($wp_widget_factory->widgets[$widget_class])) return '';

        ob_start();
        the_widget($widget_class, $instance, self::widget_args());

        return ob_get_clean();
    }

    /**
     * @param array $attributes
     *
     * @return string
     */
    public static function render_tabbed_login($attributes)
    {
        $render = function () use ($attributes) {
            return self::render_widget(TabbedWidget::class, [
                'title'      => sanitize_text_field($attributes['title'] ?? ''),
                'login_text' => sanitize_text_field($attributes['loginText'] ?? ''),
                'reg_text'   => sanitize_text_field($attributes['registerText'] ?? ''),
                'lostp_text' => sanitize_text_field($attributes['lostPasswordText'] ?? ''),
                'tabbed_css' => TabbedWidget::default_css(),
            ]);
        };

        if (self::is_editor_preview()) {
            return self::wrap(self::note(__('Only logged-out visitors see this block.', 'wp-user-avatar')) . self::as_logged_out_visitor($render));
        }

        if (is_user_logged_in()) return '';

        return self::wrap($render());
    }

    /**
     * @param array $attributes
     *
     * @return string
     */
    public static function render_user_panel($attributes)
    {
        if ( ! is_user_logged_in()) return '';

        return self::wrap(self::render_widget(UserPanel::class, [
            'remove_avatar'      => empty($attributes['showAvatar']) ? 'on' : '',
            'edit_profile_label' => sanitize_text_field($attributes['editProfileLabel'] ?? ''),
            'logout_label'       => sanitize_text_field($attributes['logoutLabel'] ?? ''),
        ]));
    }

    /**
     * The shortcode attributes for the Pricing Table's block attributes, sanitized.
     *
     * @param array $attributes
     *
     * @return array
     */
    public static function plans_shortcode_atts($attributes)
    {
        $plans  = is_string($attributes['plans'] ?? null) ? explode(',', $attributes['plans']) : [];
        $layout = $attributes['layout'] ?? '';

        return [
            'group'   => (string)self::form_id_from_choice($attributes['group'] ?? ''),
            // IDs only, so the value can't carry anything else.
            'plans'   => implode(',', array_filter(array_map('absint', $plans))),
            'layout'  => in_array($layout, [CheckoutPlanGrid::LAYOUT_GRID, CheckoutPlanGrid::LAYOUT_LIST], true) ? $layout : '',
            'columns' => (string)min(4, absint($attributes['columns'] ?? 0)),
            'heading' => ! empty($attributes['heading']) ? 'yes' : 'no',
            'featured'    => self::featured_plan_att($attributes['featured'] ?? ''),
            'button_text' => is_string($attributes['buttonText'] ?? null) ? CheckoutPlanGrid::clean_line($attributes['buttonText']) : '',
            'toggle'      => ! empty($attributes['toggle']) ? 'yes' : 'no',
        ];
    }

    /**
     * The [profilepress-plans] shortcode's output, in the block wrapper.
     *
     * The editor preview shows the cards as a visitor sees them, not with the editor's own plans marked, and says so
     * when there are no plans to show (the shortcode shows nothing to visitors then).
     *
     * @param array $attributes
     *
     * @return string
     */
    public static function render_pricing_table($attributes)
    {
        $atts = self::plans_shortcode_atts($attributes);

        if ( ! self::is_editor_preview()) return self::wrap(self::run_shortcode('profilepress-plans', $atts));

        $html = self::as_logged_out_visitor(function () use ($atts) {
            return self::run_shortcode('profilepress-plans', $atts);
        });

        if (trim($html) === '') {
            return self::editor_notice(__('There are no active plans to show. Check the plan group ID and plan IDs in the block settings.', 'wp-user-avatar'));
        }

        return self::wrap($html);
    }
}
