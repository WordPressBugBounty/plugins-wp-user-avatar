<?php

namespace ProfilePress\Core\Widgets;

class TabbedWidget extends \WP_Widget
{
    public $widget_status;

    /** how many logged-out tabbed widgets this page has shown, so each one's tab panels get their own IDs. */
    private static $rendered = 0;

    /**
     * Register widget with WordPress.
     */
    function __construct()
    {
        parent::__construct(
            'pp_tabbed_widget', // Base ID
            esc_html__('ProfilePress Tabbed Widget', 'wp-user-avatar'), // Name
            array(
                'description' => esc_html__('A tabbed login, registration and lost password widget', 'wp-user-avatar'),
            ),
            array('width' => 400, 'height' => 350)// Args
        );

        add_action('wp', [$this, 'process_form']);
    }

    public function process_form()
    {
        if (isset($_POST['tabbed_login_submit'])) {
            $this->widget_status = @TabbedWidgetDependency::login(
                trim(wp_unslash($_POST['tabbed-login-name'] ?? '')), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
                $_POST['tabbed-login-password'] ?? '' // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
            );
        }

        if (isset($_POST['tabbed_reset_passkey'])) {
            $this->widget_status = @TabbedWidgetDependency::retrieve_password_process($_POST['tabbed-user-login']);
        }

        if (isset($_POST['tabbed_reg_submit'])) {
            $this->widget_status = @TabbedWidgetDependency::registration(
                wp_unslash($_POST['tabbed-reg-username']), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
                $_POST['tabbed-reg-password'], // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
                wp_unslash($_POST['tabbed-reg-email']) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            );
        }
    }

    /**
     * Switches tabs. Each widget's tabs switch its own panels only: a page can show several tabbed widgets. No // comments
     * in the script: ppress_minify_js() puts it on one line.
     */
    public function script()
    {
        ob_start();
        ?>
        <script>
            if (typeof jQuery !== 'undefined') {
                (function ($) {
                    $('.pp-tab-widget').on('click', 'li a', function (e) {
                        e.preventDefault();
                        var $tab = $(this),
                            $widget = $tab.closest('.pp-tab-widget-form'),
                            $panel = $widget.find('.pp-form-action').filter('#' + $tab.attr('href').replace(/^#/, ''));

                        $widget.find('.pp-tab-widget a.pp-active').removeClass('pp-active');
                        $tab.addClass('pp-active');

                        $widget.find('.pp-form-action.pp-show')
                            .removeClass('pp-show')
                            .addClass('pp-hide')
                            .hide();

                        $panel
                            .removeClass('pp-hide')
                            .addClass('pp-show')
                            .hide()
                            .fadeIn(550);
                    });
                })(jQuery);
            }
        </script>
        <?php
        echo ppress_minify_js(ob_get_clean());
    }

    public function widget($args, $instance)
    {
        add_action('wp_footer', [$this, 'script']);

        // a widget shown before its settings are saved (just added in the Customizer, say) has none: it gets the
        // defaults its settings form offers. Saved settings are kept, even empty ones.
        $instance = wp_parse_args((array)$instance, [
            'title'      => esc_html__('Login / Sign up', 'wp-user-avatar'),
            'tabbed_css' => self::default_css(),
        ]);

        $title = apply_filters('widget_title', $instance['title'], $instance, $this->id_base);

        $processing_label         = apply_filters('ppress_tab_widget_processing_label', esc_html__('Processing', 'wp-user-avatar'));
        $login_btn_label          = esc_html__('Log In', 'wp-user-avatar');
        $signup_btn_label         = esc_html__('Sign Up', 'wp-user-avatar');
        $password_reset_btn_label = esc_html__('Get New Password', 'wp-user-avatar');

        echo '<style>';
        echo $instance['tabbed_css'];

        if (ppress_var($GLOBALS, 'pp_form_processor_tab_widget_is_2fa') !== true) {
            // "html body" is important to increase specificity
            echo 'html body .pp-tab-widget-form .pp-2fa {display:none;}';
        }
        echo '</style>';

        if ( ! is_user_logged_in() && ! empty($title)) {
            echo $args['before_title'] . $title . $args['after_title'];
        }

        if ( ! is_user_logged_in()) {
            echo $args['before_widget'];

            if ( ! empty($this->widget_status) && is_string($this->widget_status)) {
                // login messages are always errors: a successful login redirects.
                $status_type = isset($_POST['tabbed_login_submit']) ? 'error' : TabbedWidgetDependency::$last_status_type;
                echo ppress_form_notice_a11y('<div class="pp-tab-status">' . wp_kses_post($this->widget_status) . '</div>', $status_type);
            }
            // the first widget keeps the IDs pp-login, pp-register and pp-reset; others on the page add -2, -3...
            $panel_suffix = ++self::$rendered > 1 ? '-' . self::$rendered : '';
            $login_panel  = 'pp-login' . $panel_suffix;
            $reg_panel    = 'pp-register' . $panel_suffix;
            $reset_panel  = 'pp-reset' . $panel_suffix;
            ?>
            <div class="pp-tab-widget-form">
                <ul class="pp-tab-widget">
                    <li>
                        <a href="#<?php echo esc_attr($login_panel); ?>" class="pp-active"><?php echo apply_filters('ppress_tab_login_text', esc_html__('Login', 'wp-user-avatar')); ?></a>
                    </li>
                    <li>
                        <a href="#<?php echo esc_attr($reg_panel); ?>"><?php echo apply_filters('ppress_tab_register_text', esc_html__('Register', 'wp-user-avatar')); ?></a>
                    </li>
                    <li>
                        <a href="#<?php echo esc_attr($reset_panel); ?>"><?php echo apply_filters('ppress_tab_password_reset_text', esc_html__('Forgot?', 'wp-user-avatar')); ?></a>
                    </li>
                </ul>
                <div id="<?php echo esc_attr($login_panel); ?>" class="pp-form-action pp-show">
                    <div class="heading"><?php echo isset($instance['login_text']) ? $instance['login_text'] : 'Have an account?'; ?></div>
                    <form data-pp-form-submit="login" method="post" action="<?php echo self::form_action_url(); ?>">
                        <ul class="tab-widget" style="list-style: none">
                            <li>
                                <?php
                                $login_username_email_restrict_settings = ppress_get_setting('login_username_email_restrict');

                                $login_placeholder = esc_html__('Username', 'wp-user-avatar');

                                if ( ! empty($login_username_email_restrict_settings) && $login_username_email_restrict_settings == 'both') {
                                    $login_placeholder = esc_html__('Username or Email', 'wp-user-avatar');
                                }

                                if ( ! empty($login_username_email_restrict_settings) && $login_username_email_restrict_settings == 'email') {
                                    $login_placeholder = esc_html__('Email Address', 'wp-user-avatar');
                                }
                                ?>
                                <input type="hidden" name="is-pp-tab-widget" value="true">
                                <?php echo ppress_form_signature_field(0, 'tabbed'); ?>
                                <input type="text" name="tabbed-login-name" value="<?php echo self::request_value('tabbed-login-name'); ?>" placeholder="<?php echo $login_placeholder; ?>" required/>
                            </li>
                            <li>
                                <?php // the password isn't sent back to the page that asks for the 2FA code. ?>
                                <input name="tabbed-login-password" value="<?php echo \ProfilePress\Core\ShortcodeParser\FormProcessor::login_2fa_step_for_page() ? '' : self::request_value('tabbed-login-password'); ?>" type="password" placeholder="<?php echo esc_html__('Password', 'wp-user-avatar'); ?>" required/>
                            </li>

                            <li class="pp-2fa">
                                <?php echo do_shortcode('[pp-2fa class=""]'); ?>
                            </li>

                            <li>
                                <input data-pp-submit-label="<?= $login_btn_label ?>" data-pp-processing-label="<?= $processing_label ?>" name="tabbed_login_submit" type="submit" value="<?= $login_btn_label ?>" class="tb-button"/>
                            </li>
                        </ul>
                    </form>
                    <?php
                    /**
                     * After the Tabbed Widget's login form, inside its Login tab: add-ons add other ways to sign in
                     * here, such as the Passkeys add-on's "Sign in with a passkey" button.
                     *
                     * @param array $instance the widget's settings.
                     */
                    do_action('ppress_tab_widget_login_form_after', $instance);
                    ?>
                </div>
                <!--/#login.pp-form-action-->
                <div id="<?php echo esc_attr($reg_panel); ?>" class="pp-form-action pp-hide">
                    <div class="heading"><?php echo isset($instance['reg_text']) ? $instance['reg_text'] : 'Don\'t have an account?'; ?></div>

                    <div class="tab-widget">
                        <form data-pp-form-submit="signup" method="post" action="<?php echo self::form_action_url(); ?>">
                            <ul class="tab-widget" style="list-style: none">
                                <li>
                                    <input type="hidden" name="is-pp-tab-widget" value="true">
                                <?php echo ppress_form_signature_field(0, 'tabbed'); ?>
                                    <input type="text" name="tabbed-reg-username" placeholder="<?php echo esc_html__('Username', 'wp-user-avatar'); ?>" value="<?php echo self::request_value('tabbed-reg-username'); ?>" required/>
                                </li>
                                <li>
                                    <input type="email" name="tabbed-reg-email" placeholder="<?php echo esc_html__('Email', 'wp-user-avatar'); ?>" value="<?php echo self::request_value('tabbed-reg-email'); ?>" required/>
                                </li>
                                <li>
                                    <input type="password" name="tabbed-reg-password" placeholder="<?php echo esc_html__('Password', 'wp-user-avatar'); ?>" value="<?php echo self::request_value('tabbed-reg-password'); ?>" required/>
                                </li>
                                <li>
                                    <input data-pp-submit-label="<?= $signup_btn_label ?>" data-pp-processing-label="<?= $processing_label ?>" name="tabbed_reg_submit" type="submit" value="<?= $signup_btn_label ?>" class="tb-button"/>
                                </li>
                            </ul>
                        </form>
                    </div>
                </div>

                <div id="<?php echo esc_attr($reset_panel); ?>" class="pp-form-action pp-hide">
                    <div class="heading">
                        <?php echo isset($instance['lostp_text']) ? $instance['lostp_text'] : 'Forgot Password?'; ?>
                    </div>

                    <div class="tab-widget">
                        <form data-pp-form-submit="passwordreset" method="post" action="<?php echo self::form_action_url(); ?>">
                            <ul class="tab-widget" style="list-style: none">
                                <li>
                                    <input name="tabbed-user-login" value="<?php echo self::request_value('tabbed-user-login'); ?>" type="text" placeholder="<?php echo esc_html__('Username or E-mail:', 'wp-user-avatar'); ?>" required/>
                                    <input type="hidden" name="is-pp-tab-widget" value="true">
                                <?php echo ppress_form_signature_field(0, 'tabbed'); ?>
                                </li>
                                <li>
                                    <input data-pp-submit-label="<?= $password_reset_btn_label ?>" data-pp-processing-label="<?= $processing_label ?>" name="tabbed_reset_passkey" type="submit" value="<?= $password_reset_btn_label ?>" class="tb-button"/>
                                </li>
                            </ul>
                        </form>
                    </div>
                </div>
            </div>
            <?php
            echo $args['after_widget'];

            return;
        }

        $user_data = wp_get_current_user();
        echo $args['before_widget'];
        ?>

        <div class="pp-tabbed-user-panel">
            <?php
            echo '<a href="' . ppress_profile_url() . '"><div class="pp-tab-widget-avatar">';
            echo get_avatar($user_data->ID, 500);
            echo '</div></a>';
            ?>
            <h3 class="pp-tabbed-user-panel-title"><?php printf(__('Welcome %s', 'wp-user-avatar'), ucfirst($user_data->display_name)); ?></h3>
            <br/>
            <p>
                <a class="pp-tabbed-btn pp-tabbed-btn-inverse" href="<?php echo ppress_edit_profile_url(); ?>"><?php _e('Edit your profile', 'wp-user-avatar'); ?></a>
            </p>
            <p>
                <a class="pp-tabbed-btn pp-tabbed-btn-inverse" href="<?php echo wp_logout_url(); ?>"><?php _e('Log out', 'wp-user-avatar'); ?></a>
            </p>
        </div>
        <?php

        echo $args['after_widget'];
    }


    /**
     * The widget's default styles, also used by the Tabbed Login block.
     *
     * @return string
     */
    public static function default_css()
    {
        return <<<CSS
.pp-tab-status {
    background: rgba(247, 245, 231, 0.7);
    padding: 10px 8px;
    margin: 0;
    color: #141412;
    border-radius: 5px;
    max-width: 350px;
}

.pp-tab-status a {
    color: #bc360a !important;
}

.pp-tab-widget-form {
    background: #edeff1;
    padding-bottom: 20px;
    margin: 10px auto;
    width: 100%;
    max-width: 350px;
    position: relative;
    font-family: Helvetica, Arial, sans-serif;
}

.pp-tab-widget-form li.remember-login {
    margin-bottom: 10px;
}

.pp-tab-widget-form .pp-tab-widget {
    color: #fff !important;
    background: #2f4154;
    height: 40px;
    margin: 0;
    padding: 0;
    list-style-type: none;
    width: 100%;
    position: relative;
    display: block;
    margin-bottom: 20px;
}

.pp-tab-widget-form .pp-tab-widget li {
    color: #fff !important;
    width: 30%;
    display: block;
    float: left;
    margin: 0;
    padding: 0;
}

.pp-tab-widget-form ul li:before {
    content: none  !important;
}

.pp-tab-widget-form .pp-tab-widget a {
    color: #fff !important;
    background: #2f4154;
    display: block;
    float: left;
    text-decoration: none;
    font-size: 16px;
    padding: 5px 6px;

}

.pp-tab-widget-form .pp-tab-widget li:last-child a {
    border-right: none;
    width: 90%;
    padding-left: 0;
    padding-right: 0;
    text-align: center;
}

.pp-tab-widget-form ul.pp-tab-widget {
    margin-left: 0 !important;
}


.pp-tab-widget-form .pp-tab-widget a.pp-active {
    border-top: 4px solid #1abc9c;
    padding: 3px 6px;
    border-right: none;
    -webkit-transition: all 0.5s linear;
    -moz-transition: all 0.5s linear;
    transition: all 0.5s linear;
}

.pp-tab-widget-form .pp-tab-widget a.focus {
    color: #2f4154 !important;
    outline: none !important;
}

.pp-tab-widget-form .pp-form-action {
    padding: 0 20px;
    position: relative;
}

.pp-tab-widget-form .pp-form-action h1 {
    font-size: 22px;
    font-weight: 500;
    margin: 0;
    padding-bottom: 10px;
}

.pp-tab-widget-form .pp-form-action .heading {
    font-size: 22px;
    font-weight: 500;
    margin: 0;
    padding-bottom: 10px;
}

.pp-tab-widget-form .pp-form-action p {
    font-size: 12px;
    padding-bottom: 10px;
    line-height: 25px;
}

.pp-tab-widget-form .tab-widget input[type=text],
.pp-tab-widget-form .tab-widget input[type=email],
.pp-tab-widget-form .tab-widget input[type=password] {
    -webkit-box-sizing: border-box;
    -moz-box-sizing: border-box;
    box-sizing: border-box;
    width: 100%;
    height: 40px;
    margin-bottom: 10px;
    padding-left: 15px;
    background: #fff;
    border: none;
    color: #6d7680;
    outline: none;
}

.pp-tab-widget-form .pp-show {
    display: block;
}

.pp-tab-widget-form .pp-hide {
    display: none;
}

.pp-tab-widget-form input.tb-button {
    border: none;
    display: block;
    background: #136899;
    height: 40px;
    width: 100%;
    color: #ffffff;
    text-align: center;
    border-radius: 5px;
    -webkit-transition: all 0.15s linear;
    -moz-transition: all 0.15s linear;
    transition: all 0.15s linear;
}

.pp-tab-widget-form input.tb-button:hover {
    background: #1e75aa;
}

.pp-tab-widget-form input.tb-button:active {
    background: #136899;
}

.pp-tab-widget-avatar img {
    display: block;
    border-radius: 50%;
    height: 190px;
    margin: 0 auto 10px !important;
    padding: 2px;
    text-align: center;
    width: 190px;
    float: none !important;
}

.pp-tabbed-user-panel {
    border-radius: 6px;
    text-align: center;
}

.pp-tabbed-user-panel-title {
    font-size: 20px;
    margin: 0;
}

.pp-tabbed-user-panel p {
    font-size: 15px;
    margin-bottom: 23px;
}

.pp-tabbed-btn {
    border: none;
    font-size: 15px;
    font-weight: 400;
    line-height: 1.4;
    border-radius: 4px;
    padding: 10px 15px;
    -webkit-font-smoothing: subpixel-antialiased;
    -webkit-transition: border .25s linear,color .25s linear,background-color .25s linear;
    transition: border .25s linear,color .25s linear,background-color .25s linear;
}

.pp-tabbed-btn-inverse {
    color: #fff!important;
    background-color: #34495e;
}
CSS;
    }

    public function form($instance)
    {
        if (isset($instance['title'])) {
            $title = $instance['title'];
        } else {
            $title = esc_html__('Login / Sign up', 'wp-user-avatar');
        }

        if (isset($instance['login_text'])) {
            $login_text = $instance['login_text'];
        } else {
            $login_text = esc_html__('Have an account?', 'wp-user-avatar');
        }

        if (isset($instance['reg_text'])) {
            $reg_text = $instance['reg_text'];
        } else {
            $reg_text = esc_html__('Don\'t have an account?', 'wp-user-avatar');
        }

        if (isset($instance['lostp_text'])) {
            $lostp_text = $instance['lostp_text'];
        } else {
            $lostp_text = esc_html__('Forgot Password?', 'wp-user-avatar');
        }

        $auto_login_after_reg = ppress_get_setting('set_auto_login_after_reg', 'off');

        if (isset($instance['auto_login_after_reg'])) {
            $auto_login_after_reg = $instance['auto_login_after_reg'];
        }

        $tabbed_css = isset($instance['tabbed_css']) ? $instance['tabbed_css'] : self::default_css();
        ?>
        <p>
            <label for="<?php echo $this->get_field_id('title'); ?>"><?php _e('Title:'); ?></label>
            <input class="widefat" id="<?php echo $this->get_field_id('title'); ?>" name="<?php echo $this->get_field_name('title'); ?>" type="text" value="<?php echo esc_attr($title); ?>">
        </p>


        <p>
            <label for="<?php echo $this->get_field_id('login_text'); ?>"><?php _e('Login text:'); ?></label>
            <input class="widefat" id="<?php echo $this->get_field_id('login_text'); ?>" name="<?php echo $this->get_field_name('login_text'); ?>" type="text" value="<?php echo esc_attr($login_text); ?>">
        </p>

        <p>
            <label for="<?php echo $this->get_field_id('reg_text'); ?>"><?php _e('Registration text:'); ?></label>
            <input class="widefat" id="<?php echo $this->get_field_id('reg_text'); ?>" name="<?php echo $this->get_field_name('reg_text'); ?>" type="text" value="<?php echo esc_attr($reg_text); ?>">
        </p>

        <p>
            <label for="<?php echo $this->get_field_id('lostp_text'); ?>"><?php _e('Lost-password text:'); ?></label>
            <input class="widefat" id="<?php echo $this->get_field_id('lostp_text'); ?>" name="<?php echo $this->get_field_name('lostp_text'); ?>" type="text" value="<?php echo esc_attr($lostp_text); ?>">
        </p>

        <p>
            <input class="widefat" id="<?php echo $this->get_field_id('auto_login_after_reg'); ?>" name="<?php echo $this->get_field_name('auto_login_after_reg'); ?>" type="checkbox" value="on" <?php checked($auto_login_after_reg, 'on'); ?>>
            <label for="<?php echo $this->get_field_id('auto_login_after_reg'); ?>"><?php _e('Automatically login user after successful registration'); ?></label>

        </p>

        <p>
            <label
                    for="<?php echo $this->get_field_id('tabbed_css'); ?>"><?php _e('Widget CSS:'); ?></label>
            <textarea name="<?php echo $this->get_field_name('tabbed_css'); ?>" id="<?php echo $this->get_field_id('tabbed_css'); ?>" cols="20" rows="16" class="widefat"><?php echo esc_textarea($tabbed_css); ?></textarea>
        </p>
        <?php
    }

    public function update($new_instance, $old_instance)
    {
        $instance                         = array();
        $instance['title']                = ( ! empty($new_instance['title'])) ? strip_tags($new_instance['title']) : '';
        $instance['login_text']           = ( ! empty($new_instance['login_text'])) ? strip_tags($new_instance['login_text']) : '';
        $instance['reg_text']             = ( ! empty($new_instance['reg_text'])) ? strip_tags($new_instance['reg_text']) : '';
        $instance['lostp_text']           = ( ! empty($new_instance['lostp_text'])) ? strip_tags($new_instance['lostp_text']) : '';
        $instance['auto_login_after_reg'] = ( ! empty($new_instance['auto_login_after_reg'])) ? strip_tags($new_instance['auto_login_after_reg']) : '';
        $instance['tabbed_css']           = ( ! empty($new_instance['tabbed_css'])) ? strip_tags($new_instance['tabbed_css']) : '';

        return $instance;
    }


    /**
     * A posted value refilled into a field. The block render path runs the widget's HTML through do_shortcode(), so
     * brackets in request values must not form shortcodes (see 6842f47d).
     *
     * @param string $key
     *
     * @return string escaped for an attribute.
     */
    protected static function request_value($key)
    {
        $value = ppress_var($_POST, $key, '');

        return is_scalar($value) ? esc_attr(ppress_neutralize_shortcodes(wp_unslash((string)$value))) : '';
    }

    /**
     * @return string the current URL for the forms' action attribute, escaped, with shortcode brackets neutralized.
     */
    protected static function form_action_url()
    {
        return ppress_neutralize_shortcodes(esc_url(wp_unslash($_SERVER['REQUEST_URI'] ?? '')));
    }
}