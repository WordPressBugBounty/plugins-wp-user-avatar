<?php

namespace ProfilePress\Core\Admin\SettingsPages\Membership;

use ProfilePress\Core\Membership\Models\Coupon\CouponUnit;

class SettingsFieldsParser
{
    public $config;
    public $dbData;
    public $field_class;

    public function __construct($config, $dbData = [], $field_class = 'ppress-plan-control')
    {
        $this->config      = $config;
        $this->dbData      = $dbData;
        $this->field_class = $field_class;
    }

    protected function field_output($config)
    {
        $field_id    = sanitize_text_field($config['id']);
        $placeholder = esc_attr(ppress_var($config, 'placeholder', ''));

        $field_data = $this->get_field_data($field_id, $config);

        switch ($config['type']) {
            case 'text':
                printf('<input placeholder="%4$s" class="%3$s" name="%1$s" id="%1$s" type="text" value="%2$s">', esc_attr($field_id), esc_attr($field_data), esc_attr($this->field_class), $placeholder);
                break;
            case 'number':
                printf('<input placeholder="%4$s" class="%3$s" name="%1$s" id="%1$s" type="number" value="%2$s">', esc_attr($field_id), esc_attr($field_data), esc_attr($this->field_class), $placeholder);
                break;
            case 'price':
                printf('<input class="%3$s" step="any" placeholder="0.00" name="%1$s" id="%1$s" type="number" value="%2$s">', esc_attr($field_id), esc_attr($field_data), esc_attr($this->field_class));
                break;
            case 'textarea':
                printf('<textarea class="%3$s" name="%1$s" id="%1$s">%2$s</textarea>', esc_attr($field_id), esc_attr($field_data), esc_attr($this->field_class));
                break;
            case 'discount':
                printf('<span class="ppress-amount-type-wrapper">
                            <input type="text" required="required" class="%1$s" id="amount" name="amount" value="%2$s" placeholder="0">
							<label for="ppress-discount-type" class="screen-reader-text">%3$s</label>
							<select name="unit" id="ppress-discount-type">
								<option value="percent" %4$s>&#37;</option>
								<option value="flat" %5$s>%6$s</option>
							</select>
						</span>',
                    esc_attr($this->field_class),
                    $this->get_field_data('amount', $config),
                    esc_attr($field_id),
                    selected($this->get_field_data('unit', $config), CouponUnit::PERCENTAGE, false),
                    selected($this->get_field_data('unit', $config), CouponUnit::FLAT, false),
                    ppress_get_currency_symbol()
                );
                break;
            case 'wp_editor':
                // Remove all TinyMCE plugins.
                remove_all_filters('mce_buttons', 10);
                remove_all_filters('mce_external_plugins', 10);
                remove_all_actions('media_buttons');
                // add core media button back.
                add_action('media_buttons', 'media_buttons');

                wp_editor(wp_kses_post($field_data), sanitize_text_field($field_id), [
                    "editor_height" => 100,
                    'editor_class'  => 'ppress-plan-control'
                ]);
                break;
            case 'select':
                if (is_array($config['options']) && ! empty($config['options'])) {
                    $is_multiple = ppress_var($config, 'multiple') === true;
                    $name        = $is_multiple ? $config['id'] . '[]' : $config['id'];
                    printf('<select class="%2$s" name="%1$s" id="%3$s"%4$s>', esc_attr($name), esc_attr($this->field_class), esc_attr($config['id']), $is_multiple ? ' multiple' : '');
                    foreach ($config['options'] as $option_id => $option_name) {
                        if (is_array($field_data) || ppress_var($config, 'multiple') === true) {
                            $field_data = is_array($field_data) ? $field_data : [];
                            $selected   = in_array($option_id, $field_data) ? 'selected' : '';
                        } else {
                            $selected = selected($option_id, $field_data, false);
                        }
                        printf('<option value="%1$s" %3$s>%2$s</option>', esc_attr($option_id), esc_html($option_name), $selected);
                    }
                    echo '</select>';
                }
                break;
            case 'select2':
                if (is_array($config['options']) && ! empty($config['options'])) {
                    $is_multiple = ppress_var($config, 'multiple') === true;
                    $name        = $is_multiple ? $config['id'] . '[]' : $config['id'];
                    printf('<select class="ppselect2 %2$s" name="%1$s[]" id="%3$s" multiple>', esc_attr($name), esc_attr($this->field_class), esc_attr($config['id']));
                    foreach ($config['options'] as $option_id => $option_name) {
                        if (is_array($field_data) || ppress_var($config, 'multiple') === true) {
                            $field_data = is_array($field_data) ? $field_data : [];
                            $selected   = in_array($option_id, $field_data) ? 'selected' : '';
                        } else {
                            $selected = selected($option_id, $field_data, false);
                        }
                        printf('<option value="%1$s" %3$s>%2$s</option>', esc_attr($option_id), esc_html($option_name), $selected);
                    }
                    echo '</select>';
                }
                break;
            case 'radio':
                if (is_array($config['options']) && ! empty($config['options'])) {
                    foreach ($config['options'] as $option_id => $option_name) {
                        printf('<label><input type="radio" name="%4$s" value="%1$s" %3$s>%2$s</label>', esc_attr($option_id), esc_html($option_name), checked($option_id, $field_data, false), esc_attr($field_id));
                    }
                }
                break;
            case 'checkbox':
                $checkbox_label = esc_html(ppress_var($config, 'checkbox_label', '', true));
                printf('<input type="hidden" name="%1$s" value="false">', esc_attr($field_id));
                printf('<label><input id="%4$s" type="checkbox" name="%1$s" value="true"%2$s>%3$s</label>', esc_attr($field_id), checked('true', $field_data, false), $checkbox_label, esc_attr($config['id']));
                break;
            default:
                do_action('ppress_admin_settings_fields_parser_field', $field_data, $config, $this);
        }
    }

    public function get_field_data($field_id, $config)
    {
        return apply_filters(
            'ppress_admin_settings_fields_parser_field_value',
            ppressPOST_var($field_id, $this->dbData->$field_id ?? ''),
            $field_id, $this->dbData, $config, $this
        );
    }

    public function build()
    {
        ?>
        <table class="form-table">
            <tbody>
            <?php foreach ($this->config as $config) : ?>
                <tr class="form-field" id="field-role-<?= esc_attr($config['id']) ?>">
                    <th scope="row" valign="top">
                        <label for="<?= esc_attr($config['id']) ?>"><?= esc_html($config['label']) ?></label>
                    </th>
                    <td>
                        <?php $this->field_output($config); ?>
                        <?php if ( ! empty($config['description'])) : ?>
                            <p class="description"><?php echo wp_kses_post($config['description']); ?></p>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }
}