<?php

namespace ProfilePress\Core\Themes\DragDrop;

use ProfilePress\Core\Classes\ExtensionManager as EM;
use ProfilePress\Core\Classes\FormRepository as FR;
use ProfilePress\Core\Classes\UserAvatar;
use ProfilePress\Libsodium\Recaptcha\Recaptcha;

class FieldListing
{
    private $form_id;
    private $form_type;
    private $is_buildscratch;

    private $field_settings = [];

    private $defaults;

    private $shortcode_field_wrap_start = '';

    private $shortcode_field_wrap_end = '';

    public function __construct($form_id, $form_type, $is_buildscratch = false)
    {
        $this->form_id         = $form_id;
        $this->form_type       = $form_type;
        $this->is_buildscratch = $is_buildscratch;

        $field_settings = FR::get_form_meta($form_id, $form_type, FR::FORM_BUILDER_FIELDS_SETTINGS);
        if ( ! empty($field_settings)) {
            $this->field_settings = json_decode($field_settings, true);
        }
    }

    public function shortcode_field_wrap_start($wrapper = '')
    {
        $this->shortcode_field_wrap_start = $wrapper;

        return $this;
    }

    public function shortcode_field_wrap_end($wrapper = '')
    {
        $this->shortcode_field_wrap_end = $wrapper;

        return $this;
    }

    public function defaults($defaults)
    {
        $this->defaults = $defaults;

        return $this;
    }

    protected function is_field_required($field_setting)
    {
        $field_type = $field_setting['fieldType'];

        // the str_replace sorcery checks if field type contains any of the strings https://stackoverflow.com/a/42311760/2648410
        // we are using edit-profile-password and reg-password because we have other password custom fields that ends with -password
        if (str_replace(['-username', 'reg-password', 'login-password', 'edit-profile-password', '-email'], '', $field_type) != $field_type) return true;

        return isset($field_setting['required']) && ($field_setting['required'] === true || $field_setting['required'] == 'true' || $field_setting['required'] == '1');
    }

    /**
     * Fields that render a group of radio buttons or checkboxes. Their label names the group, not a single input.
     *
     * @param array $field_setting
     *
     * @return bool
     */
    protected function is_choice_group($field_setting)
    {
        $field_type = $field_setting['fieldType'];

        if (str_replace(['-radio-buttons', '-checkbox-list'], '', $field_type) != $field_type) return true;

        return strpos($field_type, '-cpf') !== false && in_array($field_setting['definedFieldType'] ?? '', ['radio', 'checkbox'], true);
    }

    /**
     * Fields that have no single input to label, or that print their own label next to the input.
     *
     * @param array $field_setting
     *
     * @return bool
     */
    protected function has_own_label_or_no_input($field_setting)
    {
        $field_type = $field_setting['fieldType'];

        if (in_array($field_type, ['login-remember', 'pp-custom-html', 'pp-recaptcha', 'pp-turnstile', 'pp-user-avatar', 'pp-user-cover-image'], true)) return true;

        if (str_replace(['agreeable', '-single-checkbox', '-password-meter'], '', $field_type) != $field_type) return true;

        return strpos($field_type, '-cpf') !== false && in_array($field_setting['definedFieldType'] ?? '', ['agreeable', 'file'], true);
    }

    /**
     * Text for the visually hidden label of a field that has no visible label, e.g. in placeholder-only designs.
     *
     * @param array $field_setting
     *
     * @return string plain text, not escaped.
     */
    protected function hidden_label_text($field_setting)
    {
        foreach (['placeholder', 'fieldBarTitle', 'fieldTitle', 'title'] as $key) {
            if ( ! empty($field_setting[$key]) && is_string($field_setting[$key])) {
                $text = trim(wp_strip_all_tags(html_entity_decode($field_setting[$key], ENT_QUOTES, 'UTF-8')));
                if ('' !== $text) return $text;
            }
        }

        return '';
    }

    protected function label_structure($field_setting, $field_id)
    {
        $field_type = $field_setting['fieldType'];

        $is_choice_group = $this->is_choice_group($field_setting);

        // a group label can't point at one input with "for"; the group points back at it with aria-labelledby.
        $for_or_id = $is_choice_group ? sprintf('id="%s"', esc_attr($field_id . '-label')) : sprintf('for="%s"', esc_attr($field_id));

        if (empty($field_setting['label']) || ! is_string($field_setting['label'])) {

            if ($this->has_own_label_or_no_input($field_setting)) return '';

            $text = $this->hidden_label_text($field_setting);

            if ('' === $text) return '';

            // no visible label in this design: keep the look, but give screen readers a real label.
            return sprintf(
                '<label %s class="pp-form-label-sr screen-reader-text ppress-sr-only">%s</label>',
                $for_or_id,
                esc_html($text)
            );
        }

        if ( ! in_array($field_type, ['login-remember']) && strpos($field_type, 'agreeable') === false) {
            $output = sprintf('<div class="pp-form-label-wrap"><label %s class="pp-form-label">', $for_or_id);
            $output .= wp_kses_post($field_setting['label']);

            if ($this->is_field_required($field_setting)) {
                $output .= ' <span class="pp-form-required-label">*</span>';
            }

            if (isset($field_setting['description_appearance']) && $field_setting['description_appearance'] == 'tooltip' && ! empty($field_setting['description'])) {
                $output .= sprintf(
                    ' <span class="ppress-hint-tooltip ppress-hint-wrap hint--top hint--medium hint--bounce" aria-label="%s"><i class="pp-form-material-icons">help</i></span>',
                    esc_attr(sanitize_text_field($field_setting['description']))
                );
            }

            $output .= sprintf('</label></div>');

            return $output;
        }

        return '';
    }

    public function is_avatar($field_type)
    {
        return $field_type == 'pp-user-avatar';
    }

    public function is_cover_image($field_type)
    {
        return $field_type == 'pp-user-cover-image';
    }

    public function is_recaptcha($field_type)
    {
        return $field_type == 'pp-recaptcha';
    }

    public function is_cloudflare_turnstile($field_type)
    {
        return $field_type == 'pp-turnstile';
    }

    public function is_recaptcha_v3($field_type)
    {
        return $this->is_recaptcha($field_type) && class_exists('ProfilePress\Libsodium\Recaptcha\Recaptcha') && Recaptcha::$type == 'v3';
    }

    public function forge()
    {
        $output = '';

        foreach ($this->field_settings as $field_setting) {

            $field_type = $field_setting['fieldType'] ?? '';

            // the field type becomes the shortcode's name below: only shortcode-name characters.
            if ( ! is_string($field_type) || ! preg_match('/^[a-z0-9_-]+$/i', $field_type)) continue;

            if ($this->is_recaptcha($field_type) && ! EM::is_enabled(EM::RECAPTCHA)) continue;

            if ($this->is_cloudflare_turnstile($field_type) && ! EM::is_enabled(EM::TURNSTILE)) continue;

            if (isset($this->defaults, $this->defaults[$field_type])) {
                $field_setting = wp_parse_args($field_setting, $this->defaults[$field_type]);
            }

            $raw_field_setting = $field_setting;

            $pp_form_field_wrap_classes = '';

            $field_with_class = 'full';
            if ( ! empty($field_setting['field_width'])) {
                $field_with_class = $field_setting['field_width'];
                unset($field_setting['field_width']);
            }

            $pp_form_field_wrap_classes .= ' fw-' . esc_attr($field_with_class);

            if ( ! empty($field_setting['icon'])) {
                $pp_form_field_wrap_classes .= ' field-has-icon';
                unset($field_setting['icon']);
            }

            if (isset($field_setting['password_visibility_icon']) && $field_setting['password_visibility_icon'] === true) {
                $pp_form_field_wrap_classes .= ' has-password-visibility-icon';
                unset($field_setting['password_visibility_icon']);
            }

            $description_appearance = 'standard';
            if ( ! empty($field_setting['description_appearance'])) {
                $description_appearance = $field_setting['description_appearance'];
                unset($field_setting['description_appearance']);
            }
            $pp_form_field_wrap_classes .= ' fda-' . esc_attr($description_appearance);

            $label_display = 'above';
            if ( ! empty($field_setting['label_display'])) {
                $label_display = $field_setting['label_display'];
                unset($field_setting['label_display']);
            }

            $pp_form_field_wrap_classes .= ' fld-' . esc_attr($label_display);

            if ( ! $this->is_buildscratch) {
                $pp_form_field_wrap_classes = '';
            }

            if ( ! $this->is_recaptcha_v3($field_type)) {
                $output .= sprintf('<div class="pp-form-field-wrap %s%s">', esc_attr(str_replace('_', '-', $field_type)), $pp_form_field_wrap_classes);
            }

            $field_setting = apply_filters("ppress_form_field_listing_setting_{$field_type}", $field_setting);

            if (strpos($field_type, 'reg-cpf') !== false) {
                $field_type = sprintf('reg-cpf key="%s"', ppress_neutralize_shortcodes(esc_attr((string)($field_setting['definedFieldKey'] ?? ''))));
                unset($field_setting['definedFieldKey']);
                unset($field_setting['definedFieldType']);
            }

            if (strpos($field_type, 'edit-profile-cpf') !== false) {
                $field_type = sprintf('edit-profile-cpf key="%s"', ppress_neutralize_shortcodes(esc_attr((string)($field_setting['definedFieldKey'] ?? ''))));
                unset($field_setting['definedFieldKey']);
                unset($field_setting['definedFieldType']);
            }

            $field_id = $field_type;
            if (isset($field_setting['key'])) {
                $field_id .= '_' . $field_setting['key'];
            }

            // unique per page, so a label can't point at the same field of another copy of the form.
            $field_id = ppress_unique_html_id(ppress_md5($field_id));

            $label_html = $this->label_structure($raw_field_setting, $field_id);

            $output .= $label_html;

            $field_description = $field_setting['description'] ?? '';

            $description_id = '';
            if ( ! empty($field_description)) {
                $description_id = $field_id . '-description';
                $field_setting['aria-describedby'] = $description_id;
            }

            if ($label_html !== '' && $this->is_choice_group($raw_field_setting)) {
                // read by the radio/checkbox shortcodes, which put role="group" and aria-labelledby on the options' container.
                $field_setting['group_label_id'] = $field_id . '-label';
            }

            unset($field_setting['label']);
            unset($field_setting['description']);
            unset($field_setting['fieldBarTitle']);
            unset($field_setting['fieldTitle']);
            unset($field_setting['fieldType']);
            unset($field_setting['fieldIcon']);
            unset($field_setting['sortID']);

            // add field class
            $field_type_class = strpos($field_type, 'reg-cpf') !== false ? 'reg-cpf' : $field_type;
            $field_type_class = strpos($field_type_class, 'edit-profile-cpf') !== false ? 'edit-profile-cpf' : $field_type_class;
            $saved_classes    = ' ' . $field_type_class;
            if ( ! empty($field_setting['class'])) {
                $saved_classes .= ' ' . $field_setting['class'];
            }

            $field_setting['class'] = "pp-form-field{$saved_classes}";

            if ($this->is_recaptcha($field_type) || $this->is_cloudflare_turnstile($field_type) || $this->is_avatar($field_type) || $this->is_cover_image($field_type)) {
                $field_setting['class'] = $saved_classes;
            }

            $attributes = sprintf('id="%s" ', $field_id);

            foreach ($field_setting as $key => $value) {

                // setting names become shortcode attribute names.
                if ( ! is_string($key) || ! preg_match('/^[a-z0-9_-]+$/i', $key)) continue;

                // the str_replace sorcery/ritual checks if field type contains any of the strings https://stackoverflow.com/a/42311760/2648410
                if ($key == 'options' && str_replace(['-select-dropdown', '-checkbox-list', '-radio-buttons'], '', $field_type) != $field_type) {
                    /** @source https://stackoverflow.com/a/3997367/2648410 */
                    $value = array_map('trim', preg_split('/\r\n|\r|\n/', $value, -1, PREG_SPLIT_NO_EMPTY));
                    $value = implode(',', $value);
                }

                // a "]" would end the shortcode, even inside quotes.
                $val = ppress_neutralize_shortcodes(esc_attr(is_scalar($value) ? (string)$value : ''));
                //do not escape custom HTML
                if ($key == 'custom_html') {
                    $val = base64_encode($value);
                }

                $attributes .= $key . "='" . $val . "' ";
            }

            $output .= $this->shortcode_field_wrap_start;

            if ($this->is_avatar($field_type)) {
                $output .= sprintf('<div class="pp-field-user-avatar-picture-wrap" style="width:%s">', esc_attr($field_setting['size']) . 'px');
            }

            if ($this->is_cover_image($field_type)) {
                $output .= '<div class="pp-field-user-cover-image-wrap">';
            }

            $output .= apply_filters("ppress_form_field_listing_$field_type", '[' . $field_type . ' ' . $attributes . ']', $raw_field_setting, $this->form_id, $this->form_type);

            if ($this->is_avatar($field_type) && UserAvatar::user_has_pp_avatar(get_current_user_id())) {
                $output .= '<span class="pp-profile-avatar-overlay-wrap"><span class="pp-profile-avatar-overlay"><ins><i class="pp-form-material-icons pp-del-profile-avatar">delete</i></ins></span></span>';
            }

            if ($this->is_cover_image($field_type) && ppress_user_has_cover_image()) {
                $output .= '<span class="pp-cover-image-overlay-wrap"><span class="pp-cover-image-overlay"><ins><i class="pp-form-material-icons pp-del-cover-image">delete</i></ins></span></span>';
            }

            if ($this->is_avatar($field_type) || $this->is_cover_image($field_type)) {
                $output .= '</div>';
            }

            $output .= apply_filters('ppress_form_after_field_listing', '', $raw_field_setting, $this->form_id, $this->form_type);
            if ( ! empty($field_description)) {
                $output .= sprintf('<div class="pp-form-field-description" id="%s">', esc_attr($description_id));
                $output .= wp_kses_post($field_description);
                $output .= '</div>';
            }

            $output .= $this->shortcode_field_wrap_end;

            if ( ! $this->is_recaptcha_v3($field_type)) {
                $output .= '</div>';
            }
        }

        return $output;
    }
}
