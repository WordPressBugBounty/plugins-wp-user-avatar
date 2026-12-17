<?php

use ProfilePress\Core\Membership\CheckoutFields;

/** @var ProfilePress\Core\Membership\Models\Plan\PlanEntity $plan */

echo '<div class="ppress-checkout_account_info-wrap">';

foreach (CheckoutFields::account_info_fields() as $field_key => $field) {

    $skip_fields = CheckoutFields::logged_in_hidden_fields();

    if (is_user_logged_in() && (in_array($field_key, $skip_fields) || ppress_var($field, 'logged_in_hide') == 'true')) continue;

    if (apply_filters('ppress_checkout_field_disable_' . $field_key, false)) continue;

    $field_type  = ppress_var($field, 'field_type', '');
    $is_required = ppress_var($field, 'required') == 'true';
    $width_class = $field['width'] == 'full' ? '' : $field['width'];
    if ($width_class == 'half') $width_class = 'ppress-co-half';
    if ($width_class == 'one-third') $width_class = 'ppress-one-third';
    $label = wp_kses_post($field['label']);

    printf('<div class="ppress-main-checkout-form__block__item ppmb-%s %s">', $field_type, $width_class);

    if ($field_type != 'agreeable') {
        printf(
                '<label for="%s">%s%s</label>',
                esc_attr($field_key),
                $label,
                ppress_var($field, 'required') == 'true' ? '<span class="ppress-required">*</span>' : ''
        );
    }
    // tell password managers these make a new account, so they offer a new password here and fill a saved one only in
    // the "Already have an account?" sign-in fields (form-login.php), which share this form.
    $extra_attr = [];

    switch ($field_key) {
        case CheckoutFields::ACCOUNT_EMAIL_ADDRESS:
            $extra_attr['autocomplete'] = 'email';
            break;
        case CheckoutFields::ACCOUNT_USERNAME:
            $extra_attr['autocomplete'] = 'username';
            break;
        case CheckoutFields::ACCOUNT_PASSWORD:
        case CheckoutFields::ACCOUNT_CONFIRM_PASSWORD:
            $extra_attr['autocomplete'] = 'new-password';
            break;
    }

    echo CheckoutFields::render_field($field_key, $is_required, $extra_attr);
    echo '</div>';
}

do_action('ppress_checkout_after_core_account_info_fields', $plan);

echo '</div>';


if (is_user_logged_in()) {
    printf('<input name="ppmb_email" type="hidden" id="ppmb_email" value="%s">', wp_get_current_user()->user_email);
}